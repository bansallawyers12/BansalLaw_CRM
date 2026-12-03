<?php

namespace App\Http\Controllers\CRM;

use App\Http\Controllers\Controller;
use App\Models\ActivitiesLog;
use App\Models\Document;
use App\Models\Admin;
use App\Models\Staff;
use App\Models\Lead;
use App\Services\SignatureService;
use App\Services\SignatureAnalyticsService;
use App\Support\DocumentLabel;
use App\Support\StaffClientVisibility;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

use App\Http\Controllers\Concerns\EnsuresCrmRecordAccess;

class SignatureDashboardController extends Controller
{
    use EnsuresCrmRecordAccess;
    protected $signatureService;
    protected $analyticsService;

    public function __construct(SignatureService $signatureService, SignatureAnalyticsService $analyticsService)
    {
        $this->signatureService = $signatureService;
        $this->analyticsService = $analyticsService;
    }

    public function index(Request $request)
    {
        $staff = Auth::guard('admin')->user();
        
        // Get all documents (global access - everyone can see everything)
        $query = Document::with(['creator', 'signers', 'client', 'lead'])
            ->forSignatureWorkflow()
            ->visible($staff)
            ->notArchived()
            ->notFiledAsLegalForm()
            ->orderBy('created_at', 'desc');

        // Apply filters based on scope
        $query->when($request->has('scope'), function ($q) use ($request, $staff) {
            return match($request->scope) {
                'my_documents' => $q->forUser($staff->id),
                'team' => $q, // All documents (global access)
                'organization' => $q, // All documents (global access)
                default => $q
            };
        })
        // Apply status filters
        ->when($request->has('tab'), function ($q) use ($request) {
            return match($request->tab) {
                'pending' => $q->byStatus('sent'),
                'signed' => $q->byStatus('signed'),
                'sent_by_me' => $q->where('created_by', auth('admin')->id()),
                default => $q
            };
        });

        // Additional filters using modern Laravel syntax
        $query->when($request->filled('status'), fn($q) => $q->byStatus($request->status))
              ->when($request->filled('association'), function ($q) use ($request) {
                  return $request->association === 'associated' 
                      ? $q->associated() 
                      : $q->adhoc();
              })
              ->when($request->filled('search'), function ($q) use ($request) {
                  $search = $request->search;
                  return $q->where(function($subQ) use ($search) {
                      $subQ->where('file_name', 'like', "%{$search}%")
                           ->orWhereHas('signers', fn($sq) => $sq->where('email', 'like', "%{$search}%"));
                  });
              });

        $documents = $query->paginate(20);

        // Get counts for dashboard cards — all scoped to records the viewer may access.
        // Under strict allocation, exempt staff see all rows; restricted staff see only
        // their allocated + grant-covered documents (via Document::scopeVisible).
        $counts = [
            'sent_by_me' => Document::forSignatureWorkflow()->forUser($staff->id)->notArchived()->notFiledAsLegalForm()->count(),
            'visible_to_me' => Document::forSignatureWorkflow()->visible($staff)->notArchived()->notFiledAsLegalForm()->count(),
            'pending' => Document::forSignatureWorkflow()->visible($staff)->byStatus('sent')->notArchived()->notFiledAsLegalForm()->count(),
            'signed' => Document::forSignatureWorkflow()->visible($staff)->byStatus('signed')->notArchived()->notFiledAsLegalForm()->count(),
            'overdue' => 0, // due_at column removed
        ];

        // Aggregates also respect visibility so restricted staff cannot infer
        // the existence of documents they have no access to.
        $counts['all'] = Document::forSignatureWorkflow()->visible($staff)->notArchived()->notFiledAsLegalForm()->count();
        $counts['all_pending'] = Document::forSignatureWorkflow()->visible($staff)->byStatus('sent')->notArchived()->notFiledAsLegalForm()->count();

        // Provide errors variable for the layout
        $errors = $request->session()->get('errors') ?? new \Illuminate\Support\MessageBag();

        // Load staff and leads for attach modal. The JS keys are `clients` (staff
        // rows used by the attach modal) and `leads`; keep those names.
        $clients = $this->staffListForAttachModal($staff);
        $leadQuery = Lead::select('id', 'first_name', 'last_name', 'email');
        StaffClientVisibility::restrictLeadListQuery($leadQuery);
        $leads = $leadQuery->get();

        return view('crm.signatures.dashboard', compact('documents', 'counts', 'staff', 'errors', 'clients', 'leads'));
    }

    public function create(Request $request)
    {
        $staff = Auth::guard('admin')->user();
        
        // Check authorization
        $this->authorize('create', Document::class);
        
        // Get clients and leads for association dropdown
        $clientQuery = Admin::whereIn('type', ['client', 'lead'])->whereNull('is_deleted');
        StaffClientVisibility::restrictAdminEloquentQuery($clientQuery);
        $clients = $clientQuery->get(['id', 'first_name', 'last_name', 'email']);
        $leadQuery = Lead::query();
        StaffClientVisibility::restrictLeadListQuery($leadQuery);
        $leads = $leadQuery->get(['id', 'first_name', 'last_name', 'email']);

        // Get active email accounts for template picker
        $emailAccounts = \App\Models\Email::where('status', true)
            ->select('id', 'email', 'display_name')
            ->orderBy('email')
            ->get();

        // Check if we're sending an existing document for signing
        $document = null;
        if ($request->has('document_id')) {
            $document = Document::with('signatureFields')->findOrFail($request->document_id);
            // For existing documents, we'll allow adding signers even if status is not signature_placed
            // Staff can still add signers and the system will handle the workflow
        }

        // Provide errors variable for the layout
        $errors = request()->session()->get('errors') ?? new \Illuminate\Support\MessageBag();

        return view('crm.signatures.create', compact('clients', 'leads', 'emailAccounts', 'staff', 'errors', 'document'));
    }

    public function store(Request $request)
    {
        // Check authorization
        $this->authorize('create', Document::class);
        
        // Check if we're using an existing document
        if ($request->has('document_id')) {
            $request->validate([
                'document_id' => 'required|integer|exists:documents,id',
                'signer_email' => 'required|email',
                'signer_name' => 'required|string|min:2|max:100',
                'email_template' => 'nullable|string',
                'email_subject' => 'nullable|string|max:255',
                'email_message' => 'nullable|string|max:1000',
                'from_email' => 'nullable|email',
                'client_matter_id' => 'nullable|integer|exists:client_matters,id',
                'selected_client_id' => 'nullable|integer|exists:admins,id',
            ]);
            
            $document = Document::findOrFail($request->document_id);
            
            // Check for duplicate signer
            $existingSigner = $document->signers()->where('email', $request->signer_email)->first();
            if ($existingSigner && $existingSigner->status === 'pending') {
                return redirect()->back()->withErrors(['signer_email' => 'A signing link has already been sent to this email address.']);
            }

            // Create new signer
            $signer = $document->signers()->create([
                'email' => $request->signer_email,
                'name' => $request->signer_name,
                'token' => Str::random(64),
                'status' => 'pending',
                'reminder_count' => 0, // PostgreSQL NOT NULL constraint - must set this field
                'email_template' => $request->email_template ?? 'emails.signature.send',
                'email_subject' => $request->email_subject,
                'email_message' => $request->email_message,
                'from_email' => $request->from_email,
            ]);
            
            // Associate document with matter if specified, or with lead/client if no matter
            if ($request->has('client_matter_id') && $request->client_matter_id) {
                // Get the matter details
                $matter = \DB::table('client_matters')
                    ->where('id', $request->client_matter_id)
                    ->first();
                    
                if ($matter) {
                    $targetClientId = (int) ($request->selected_client_id ?? $document->client_id ?? 0);
                    if ($targetClientId > 0 && (int)$matter->client_id !== $targetClientId) {
                        return back()->with('error', 'Selected matter does not belong to this client.');
                    }

                    // Associate document with the client
                    $client = Admin::find($matter->client_id);
                    if ($client) {
                        $document->update([
                            'client_id' => $client->id,
                            'client_matter_id' => $matter->id,
                            'lead_id' => null,
                        ]);
                        
                        // Create a note about the matter association
                        app(\App\Services\SignatureAuditService::class)->log(
                            $document,
                            'associated',
                            "Document associated with matter: {$matter->client_unique_matter_no}",
                            [
                                'matter_id' => $matter->id,
                                'matter_number' => $matter->client_unique_matter_no,
                                'client_id' => $client->id
                            ]
                        );
                    }
                }
            } elseif ($request->has('selected_client_id') && $request->selected_client_id) {
                // Associate document with selected client/lead (no specific matter)
                $entity = Admin::find($request->selected_client_id);
                if ($entity) {
                    $entityType = ($entity->type === 'lead') ? 'lead' : 'client';
                    
                    $document->update(
                        $entityType === 'client'
                            ? ['client_id' => $entity->id, 'lead_id' => null]
                            : ['lead_id' => $entity->id, 'client_id' => null]
                    );
                    
                    // Create a note about the association
                    $folderName = ($entityType === 'lead') ? 'personal documents' : 'general documents';
                    app(\App\Services\SignatureAuditService::class)->log(
                        $document,
                        'associated',
                        "Document associated with {$entityType}: {$entity->first_name} {$entity->last_name} (folder: {$folderName})",
                        [
                            'entity_id' => $entity->id,
                            'entity_type' => $entityType,
                            'folder' => $folderName
                        ]
                    );
                }
            }

            // Do NOT automatically send email or update status
            // Staff must manually click "Send for Signature" when ready
            
            // Build success message
            $successMessage = "Signer added successfully: {$signer->email}. Click 'Send for Signature' when ready to send the signing link.";
            if ($request->has('client_matter_id') && $request->client_matter_id) {
                $matter = \DB::table('client_matters')->where('id', $request->client_matter_id)->first();
                if ($matter) {
                    $successMessage .= " Document associated with matter: {$matter->client_unique_matter_no}";
                }
            } elseif ($request->has('selected_client_id') && $request->selected_client_id) {
                $entity = Admin::find($request->selected_client_id);
                if ($entity) {
                    $entityType = ($entity->type === 'lead') ? 'lead' : 'client';
                    $folderName = ($entityType === 'lead') ? 'personal documents' : 'general documents';
                    $successMessage .= " Document associated with {$entityType}: {$entity->first_name} {$entity->last_name} (folder: {$folderName})";
                }
            }
            
            return redirect()->route('signatures.show', $document->id)
                ->with('success', $successMessage);
        } else {
            $request->validate([
                'file' => 'required|file|mimes:pdf,doc,docx|max:10240',
                'signer_email' => 'required|email',
                'signer_name' => 'required|string|min:2|max:100',
                'association_type' => 'nullable|string|in:client,lead',
                'association_id' => 'nullable|integer',
                'client_matter_id' => 'nullable|integer',
            ]);
            
            // Handle file upload for new documents
            $file = $request->file('file');
            $clientReference = '';
            if ($request->filled('association_id')) {
                $linked = Admin::find((int) $request->association_id);
                if ($linked && trim((string) $linked->client_id) !== '') {
                    $clientReference = (string) $linked->client_id;
                }
            }
            $storedExtension = strtolower((string) ($file->getClientOriginalExtension() ?: $file->extension() ?: 'pdf'));
            $storedNames = DocumentLabel::clientFileNames(
                $clientReference,
                $file->getClientOriginalName()
            );
            $baseName = $storedNames['file_name'];
            $suffix = 2;
            while (Storage::disk('public')->exists('documents/' . $storedNames['storage_key']) && $suffix <= 30) {
                $storedNames = DocumentLabel::plainStoredName($baseName . '_' . $suffix, $storedExtension);
                $suffix++;
            }
            $filePath = $file->storeAs('documents', $storedNames['storage_key'], 'public');

            // Create document
            $document = Document::create([
                'file_name' => $storedNames['file_name'],
                'filetype' => $storedExtension,
                'myfile' => $filePath,
                'myfile_key' => $storedNames['storage_key'],
                'status' => 'draft',
                'client_id' => Auth::guard('admin')->id(),
            ]);
        }

        $staff = Auth::guard('admin')->user();

        // Set association if provided
        if ($request->association_type && $request->association_id) {
            $this->signatureService->associate(
                $document, 
                $request->association_type, 
                $request->association_id
            );
        }

        // Store signer information in session for later use
        session([
            'pending_document_signer' => [
                'email' => $request->signer_email,
                'name' => $request->signer_name,
                'email_subject' => $request->email_subject,
                'email_message' => $request->email_message,
                'email_template' => $request->email_template,
                'from_email' => $request->from_email,
            ]
        ]);

        // Redirect to signature placement page
        return redirect()->route('documents.edit', $document->id)
            ->with('success', 'Document uploaded! Now place signature fields on the document.');
    }

    public function show($id)
    {
        $document = Document::with(['creator', 'signers', 'lead', 'signatureFields', 'signatureActivities.creator'])
            ->findOrFail($id);

        // Check authorization using policy
        $this->authorize('view', $document);

        // Get active email accounts for template picker
        $emailAccounts = \App\Models\Email::where('status', true)
            ->select('id', 'email', 'display_name')
            ->orderBy('email')
            ->get();

        // Load staff and leads for attach functionality. The JS keys are
        // `clients` (staff rows used by the attach modal) and `leads`.
        $staffViewer = Auth::guard('admin')->user();
        $clients = $this->staffListForAttachModal($staffViewer);
        $leadQuery = Lead::select('id', 'first_name', 'last_name', 'email')
            ->orderBy('first_name');
        StaffClientVisibility::restrictLeadListQuery($leadQuery);
        $leads = $leadQuery->get();

        // Provide errors variable for the layout
        $errors = request()->session()->get('errors') ?? new \Illuminate\Support\MessageBag();

        $auditTimeline = $this->buildAuditTimeline($document);

        return view('crm.signatures.show', compact('document', 'errors', 'emailAccounts', 'clients', 'leads', 'auditTimeline'));
    }

    /**
     * Download Certificate of Completion for a signed document.
     */
    public function downloadCertificate($id)
    {
        $document = Document::findOrFail($id);
        $this->authorize('view', $document);

        if (empty($document->certificate_path)) {
            return back()->with('error', 'No completion certificate is available for this document yet.');
        }

        try {
            app(\App\Services\SignatureAuditService::class)->log(
                $document,
                'downloaded_certificate',
                'Certificate of Completion downloaded',
                ['certificate_path' => $document->certificate_path],
                null,
                \App\Services\SignatureAuditService::ACTOR_STAFF
            );
        } catch (\Throwable $e) {
            // non-blocking
        }

        $path = $document->certificate_path;
        $filename = 'certificate_of_completion_' . $document->id . '.pdf';

        try {
            if (Storage::disk('s3')->exists($path)) {
                return redirect(Storage::disk('s3')->temporaryUrl($path, now()->addMinutes(5), [
                    'ResponseContentDisposition' => 'attachment; filename="' . $filename . '"',
                ]));
            }
        } catch (\Throwable $e) {
            // fall through to local
        }

        if (Storage::disk('public')->exists($path)) {
            return response()->download(storage_path('app/public/' . $path), $filename);
        }

        return back()->with('error', 'Certificate file could not be found.');
    }

    /**
     * Staff rows embedded for the attach modal (exposed to JS as `clients`).
     * Broad-visibility users keep the full list; everyone else only receives
     * their own row so other staff emails are not in the page source.
     */
    protected function staffListForAttachModal($viewer)
    {
        $query = \App\Models\Staff::query()
            ->select('id', 'first_name', 'last_name', 'email')
            ->orderBy('first_name');

        if ($viewer && StaffClientVisibility::seesAllClientMatters($viewer instanceof \Illuminate\Contracts\Auth\Authenticatable ? $viewer : null)) {
            return $query->get();
        }

        return $query->where('id', (int) ($viewer->id ?? 0))->get();
    }

    /**
     * Build a chronological audit timeline for the document detail page.
     */
    protected function buildAuditTimeline(Document $document): \Illuminate\Support\Collection
    {
        $activities = collect();

        $activities->push([
            'date' => $document->created_at,
            'text' => 'Document created',
            'icon' => 'fa-solid fa-file-plus',
            'type' => 'created',
            'meta' => [],
        ]);

        foreach ($document->signatureActivities as $note) {
            $metadata = is_array($note->metadata) ? $note->metadata : [];
            $error = $metadata['error'] ?? null;
            $evidence = is_array($metadata['evidence'] ?? null) ? $metadata['evidence'] : [];
            $activities->push([
                'date' => $note->created_at,
                'text' => $note->note ?: $note->action_text,
                'icon' => $this->auditIconFor($note->action_type),
                'type' => $note->action_type,
                'note' => $note,
                'error' => $error,
                'meta' => [
                    'ip' => $note->ip_address,
                    'actor' => $note->actor_type,
                    'hash' => $evidence['signed_sha256']
                        ?? $evidence['original_sha256']
                        ?? null,
                ],
            ]);
        }

        // Fallback synthetic rows for older records that only have signer timestamps
        foreach ($document->signers as $signer) {
            $hasOpen = $document->signatureActivities->contains(function ($a) use ($signer) {
                return in_array($a->action_type, ['link_opened', 'link_viewed'], true)
                    && (($a->signer_id === $signer->id) || (($a->metadata['signer_id'] ?? null) == $signer->id));
            });
            if ($signer->opened_at && !$hasOpen) {
                $activities->push([
                    'date' => $signer->opened_at,
                    'text' => "Opened by {$signer->name}",
                    'icon' => 'fa-solid fa-eye',
                    'type' => 'opened',
                    'meta' => [],
                ]);
            }

            $hasSigned = $document->signatureActivities->contains(function ($a) use ($signer) {
                return $a->action_type === 'signed'
                    && (($a->signer_id === $signer->id) || (($a->metadata['signer_id'] ?? null) == $signer->id));
            });
            if ($signer->signed_at && !$hasSigned) {
                $activities->push([
                    'date' => $signer->signed_at,
                    'text' => "Signed by {$signer->name}",
                    'icon' => 'fa-solid fa-circle-check',
                    'type' => 'signed',
                    'meta' => [],
                ]);
            }

            $hasCancelled = $document->signatureActivities->contains(function ($a) use ($signer) {
                return $a->action_type === 'signature_cancelled'
                    && (($a->signer_id === $signer->id) || (($a->metadata['signer_id'] ?? null) == $signer->id));
            });
            if ($signer->cancelled_at && !$hasCancelled) {
                $activities->push([
                    'date' => $signer->cancelled_at,
                    'text' => "Signature cancelled for {$signer->name}",
                    'icon' => 'fa-solid fa-circle-xmark',
                    'type' => 'signature_cancelled',
                    'meta' => [],
                ]);
            }
        }

        return $activities->sortByDesc('date')->values();
    }

    protected function auditIconFor(string $actionType): string
    {
        return match ($actionType) {
            'fields_placed' => 'fa-solid fa-pen-to-square',
            'sent' => 'fa-solid fa-paper-plane',
            'email_sent', 'reminder_sent' => 'fa-solid fa-envelope',
            'email_failed', 'stamp_failed' => 'fa-solid fa-triangle-exclamation',
            'link_opened', 'link_viewed' => 'fa-solid fa-eye',
            'signed' => 'fa-solid fa-circle-check',
            'signature_cancelled', 'voided' => 'fa-solid fa-circle-xmark',
            'associated' => 'fa-solid fa-link',
            'detached' => 'fa-solid fa-unlink',
            'downloaded_signed', 'downloaded_certificate' => 'fa-solid fa-download',
            default => 'fa-solid fa-circle-info',
        };
    }

    public function sendReminder(Request $request, $id)
    {
        $document = Document::findOrFail($id);
        
        // Check authorization
        $this->authorize('sendReminder', $document);
        
        $signerId = $request->signer_id;
        $signer = $document->signers()->findOrFail($signerId);
        $wantsJson = $request->expectsJson() || $request->ajax();

        // Use service to send reminder
        $success = $this->signatureService->remind($signer);

        if ($success && $document->client_id) {
            ActivitiesLog::create([
                'client_id' => $document->client_id,
                'created_by' => Auth::guard('admin')->id(),
                'subject' => 'sent reminder for document signature',
                'description' => '<ul><li><strong>Document:</strong> ' . htmlspecialchars($document->checklist ?? $document->file_name ?? 'Document') . '</li><li><strong>Reminded:</strong> ' . htmlspecialchars($signer->name . ' (' . $signer->email . ')') . '</li></ul>',
                'activity_type' => 'signature',
                'task_status' => 0,
                'pin' => 0,
            ]);
        }

        if ($success) {
            if ($wantsJson) {
                return response()->json([
                    'success' => true,
                    'message' => 'Reminder sent successfully!',
                    'reminder_count' => (int) $signer->fresh()->reminder_count,
                ]);
            }

            return back()->with('success', 'Reminder sent successfully!');
        }

        // Map known guardrails to the same messages SignatureService logs/throws.
        $signer->refresh();
        $message = 'Failed to send reminder. Please check limits and try again.';
        if ($signer->status === 'cancelled') {
            $message = 'Cannot send reminder. Signature has been cancelled.';
        } elseif ($signer->status === 'signed') {
            $message = 'Cannot send reminder. Document has already been signed.';
        } elseif ($this->signatureService->isReminderCooldownActive($signer)) {
            $message = $this->signatureService->reminderCooldownMessage($signer);
        }

        if ($wantsJson) {
            return response()->json([
                'success' => false,
                'message' => $message,
            ], 422);
        }

        return back()->with('error', $message);
    }

    public function cancelSignature(Request $request, $id)
    {
        $document = Document::findOrFail($id);
        
        // Check authorization
        $this->authorize('sendReminder', $document);
        
        // Validate request
        $request->validate([
            'signer_id' => 'required|integer|exists:signers,id'
        ]);
        
        $signerId = $request->signer_id;
        $signer = $document->signers()->findOrFail($signerId);
        
        // Verify signer belongs to this document
        if ($signer->document_id !== $document->id) {
            return back()->with('error', 'Invalid signer for this document.');
        }
        
        // Check if already signed - cannot cancel signed documents
        if ($signer->status === 'signed') {
            return back()->with('error', 'Cannot cancel signature. Document has already been signed.');
        }
        
        // Check if already cancelled
        if ($signer->status === 'cancelled') {
            return back()->with('info', 'Signature has already been cancelled.');
        }
        
        // Only allow cancellation of pending signatures
        if ($signer->status !== 'pending') {
            return back()->with('error', 'Can only cancel pending signatures.');
        }
        
        try {
            // Update signer status to cancelled
            $signer->update([
                'status' => 'cancelled',
                'cancelled_at' => now()
            ]);
            
            // If no more pending signers, reset document status (so action bar hides for visa docs)
            $pendingCount = $document->signers()->where('status', 'pending')->count();
            if ($pendingCount === 0) {
                $document->update([
                    'status' => null,
                    'signature_doc_link' => null,
                ]);
            }
            
            if ($document->client_id) {
                ActivitiesLog::create([
                    'client_id' => $document->client_id,
                    'created_by' => Auth::guard('admin')->id(),
                    'subject' => 'cancelled signature request',
                    'description' => '<ul><li><strong>Document:</strong> ' . htmlspecialchars($document->checklist ?? $document->file_name ?? 'Document') . '</li><li><strong>Cancelled for:</strong> ' . htmlspecialchars($signer->name . ' (' . $signer->email . ')') . '</li></ul>',
                    'activity_type' => 'signature',
                    'task_status' => 0,
                    'pin' => 0,
                ]);
            }
            
            // Create activity log entry
            app(\App\Services\SignatureAuditService::class)->log(
                $document,
                'signature_cancelled',
                "Signature cancelled for {$signer->name} ({$signer->email})",
                [
                    'signer_id' => $signer->id,
                    'signer_name' => $signer->name,
                    'signer_email' => $signer->email,
                    'cancelled_at' => now()->toIso8601String(),
                ],
                $signer,
                \App\Services\SignatureAuditService::ACTOR_STAFF
            );
            
            return back()->with('success', 'Signature cancelled successfully. The signer will no longer be able to sign this document.');
        } catch (\Exception $e) {
            \Log::error('Error cancelling signature', [
                'document_id' => $document->id,
                'signer_id' => $signerId,
                'error' => $e->getMessage()
            ]);
            return back()->with('error', 'An error occurred while cancelling the signature. Please try again.');
        }
    }

    public function sendForSignature(Request $request, $id)
    {
        $document = Document::findOrFail($id);
        if ($document->lead_id) {
            $this->ensureCrmRecordAccessStrict((int) $document->lead_id);
        } elseif ($document->client_id) {
            $this->ensureCrmRecordAccess((int) $document->client_id);
        }
        
        // Check authorization
        $this->authorize('sendReminder', $document);
        
        // Check if document has signers
        $pendingSigners = $document->signers()->where('status', 'pending')->get();
        
        if ($pendingSigners->isEmpty()) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'No pending signer found. Place signature fields first, then try again.',
                ], 422);
            }
            return back()->with('error', 'No pending signer found. Place signature fields first, then try again.');
        }
        
        // Allow sending for any status except 'signed', 'void', or 'archived'
        $blockedStatuses = ['signed', 'void', 'archived'];
        if (in_array($document->status, $blockedStatuses)) {
            $message = "Document cannot be sent for signature because it is {$document->status}.";
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => $message,
                ], 422);
            }
            return back()->with('error', $message);
        }
        
        $emailsSent = 0;
        $errors = [];
        
        foreach ($pendingSigners as $signer) {
            try {
                // Generate signing URL
                $signingUrl = url("/sign/{$document->id}/{$signer->token}");
                
                // Use the signer's stored email template
                $template = $signer->email_template ?? 'emails.signature.send';
                
                // Use the signer's stored email settings, or fallback to defaults
                $subject = $signer->email_subject ?? ('Document Signature Request from ' . config('app.name'));
                $message = $signer->email_message ?? "Please review and sign the attached document.";
                
                // Prepare template data
                $templateData = [
                    'signerName' => $signer->name,
                    'documentTitle' => $document->display_title,
                    'signingUrl' => $signingUrl,
                    'emailMessage' => $message,
                    'documentType' => 'document',
                    'dueDate' => null,
                ];

                $fromAddress = $signer->from_email ?: config('mail.from.address');
                $fromName = config('mail.from.name', config('app.name'));
                $emailSignature = '';
                if (!empty($fromAddress)) {
                    $emailAccount = \App\Models\Email::where('status', true)->where('email', $fromAddress)->first();
                    if ($emailAccount) {
                        $fromName = $emailAccount->display_name ?: $fromName;
                        $emailSignature = $emailAccount->email_signature ?: '';
                    }
                }
                $templateData['emailSignature'] = $emailSignature;

                try {
                    app(\App\Services\MailRoutingService::class)->sendClosure($template, $templateData, function ($mail) use ($signer, $subject, $fromAddress, $fromName) {
                        $mail->to($signer->email, $signer->name)
                            ->subject($subject)
                            ->from($fromAddress, $fromName);
                    }, $fromAddress);

                    // Create activity note for successful email
                    app(\App\Services\SignatureAuditService::class)->log(
                        $document,
                        'email_sent',
                        "Email sent successfully to {$signer->name} ({$signer->email})",
                        [
                            'signer_email' => $signer->email,
                            'signer_name' => $signer->name,
                            'subject' => $subject,
                            'status' => 'sent_via_ses',
                        ],
                        $signer
                    );
                } catch (\Exception $emailException) {
                    // Create activity note for failed email
                    app(\App\Services\SignatureAuditService::class)->log(
                        $document,
                        'email_failed',
                        "Failed to send email to {$signer->name} ({$signer->email}): {$emailException->getMessage()}",
                        [
                            'signer_email' => $signer->email,
                            'signer_name' => $signer->name,
                            'error' => $emailException->getMessage(),
                        ],
                        $signer
                    );
                    throw $emailException;
                }
                
                $emailsSent++;
                
            } catch (\Exception $e) {
                $errors[] = "Failed to send email to {$signer->email}: " . $e->getMessage();
            }
        }
        
        if ($emailsSent > 0) {
            $document->update(['status' => 'sent']);
        }
        
        if ($emailsSent > 0 && $document->client_id) {
            $recipients = $pendingSigners->map(fn($s) => $s->name . ' (' . $s->email . ')')->implode(', ');
            ActivitiesLog::create([
                'client_id' => $document->client_id,
                'created_by' => Auth::guard('admin')->id(),
                'subject' => 'sent document for signature',
                'description' => '<ul><li><strong>Document:</strong> ' . htmlspecialchars($document->checklist ?? $document->file_name ?? 'Document') . '</li><li><strong>Sent to:</strong> ' . htmlspecialchars($recipients) . '</li></ul>',
                'activity_type' => 'signature',
                'task_status' => 0,
                'pin' => 0,
            ]);
        }
        
        if ($emailsSent > 0) {
            $message = "Document sent for signature! {$emailsSent} signing link(s) sent successfully.";
            if (!empty($errors)) {
                $message .= " However, some emails failed: " . implode(', ', $errors);
            }
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => $message,
                    'status' => 'sent',
                ]);
            }
            return back()->with('success', $message);
        } else {
            $message = 'Failed to send any emails. Errors: ' . implode(', ', $errors);
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => $message,
                ], 422);
            }
            return back()->with('error', $message);
        }
    }

    public function copyLink($id)
    {
        $document = Document::findOrFail($id);
        
        // Check authorization
        $this->authorize('view', $document);
        
        $signer = $document->signers()->first();
        
        if (!$signer) {
            return back()->with('error', 'No signer found for this document.');
        }

        $signingUrl = url("/sign/{$document->id}/{$signer->token}");
        
        return back()->with('success', "Signing link copied to clipboard: {$signingUrl}");
    }

    public function suggestAssociation(Request $request)
    {
        $request->validate([
            'email' => 'required|email'
        ]);

        $matches = [];
        
        // Find all clients and leads with this email (both are in admins table with type = 'client' or 'lead')
        $entities = Admin::where('email', $request->email)
            ->whereIn('type', ['client', 'lead'])
            ->whereNull('is_deleted')
            ->tap(function ($q) {
                \App\Support\StaffClientVisibility::restrictAdminEloquentQuery($q);
            })
            ->get();

        foreach ($entities as $entity) {
            // Determine if it's a client or lead based on type field
            $entityType = ($entity->type === 'lead') ? 'lead' : 'client';
            
            if ($entityType === 'client') {
                // Get client's matters
                $matters = \DB::table('client_matters')
                    ->where('client_id', $entity->id)
                    ->leftJoin('matters', 'client_matters.sel_matter_id', '=', 'matters.id')
                    ->select(
                        'client_matters.id',
                        'client_matters.client_unique_matter_no',
                        'matters.title as matter_title',
                        'client_matters.matter_status'
                    )
                    ->orderBy('client_matters.created_at', 'desc');
                \App\Support\MatterScopedAccess::constrainMatterRows($matters, 'client_matters');
                $matters = $matters->get()
                    ->map(function($matter) {
                        return [
                            'id' => $matter->id,
                            'label' => $matter->client_unique_matter_no . ' - ' . ($matter->matter_title ?? 'Matter'),
                            'status' => $matter->matter_status
                        ];
                    })
                    ->toArray();
            } else {
                // Leads don't have matters
                $matters = [];
            }

            $matches[] = [
                'type' => $entityType,
                'id' => $entity->id,
                'name' => trim("{$entity->first_name} {$entity->last_name}"),
                'email' => $entity->email,
                'matters' => $matters,
                'has_matters' => count($matters) > 0
            ];
        }

        return response()->json([
            'success' => true,
            'matches' => $matches,
            'match' => count($matches) === 1 ? $matches[0] : null // For backward compatibility
        ]);
    }

    public function getClientMatters($id)
    {
        try {
            if (!\App\Support\StaffClientVisibility::canAccessClientOrLead((int) $id, Auth::user())) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
            }

            $matters = \DB::table('client_matters')
                ->where('client_id', $id)
                ->leftJoin('matters', 'client_matters.sel_matter_id', '=', 'matters.id')
                ->select(
                    'client_matters.id',
                    'client_matters.client_unique_matter_no',
                    'matters.title as matter_title',
                    'client_matters.matter_status'
                )
                ->orderBy('client_matters.created_at', 'desc');
            \App\Support\MatterScopedAccess::constrainMatterRows($matters, 'client_matters');
            $matters = $matters->get()
                ->map(function($matter) {
                    return [
                        'id' => $matter->id,
                        'client_unique_matter_no' => $matter->client_unique_matter_no,
                        'matter_title' => $matter->matter_title,
                        'matter_status' => $matter->matter_status
                    ];
                });

            return response()->json([
                'success' => true,
                'matters' => $matters
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error loading matters'
            ], 500);
        }
    }

    /**
     * Associate a document with a client or lead (post-signing)
     */
    public function associate(Request $request, $id)
    {
        $document = Document::findOrFail($id);
        
        // Check authorization
        $this->authorize('update', $document);

        $request->validate([
            'entity_type' => 'required|string|in:client,lead',
            'entity_id' => 'required|integer',
            'matter_id' => 'nullable|integer|exists:client_matters,id',
            'doc_category' => 'required|string|in:visa,personal',
            'note' => 'nullable|string|max:500'
        ]);

        if ($request->matter_id) {
            $belongs = \App\Models\ClientMatter::where('id', $request->matter_id)
                ->where('client_id', $request->entity_id)
                ->exists();
            if (!$belongs) {
                return back()->with('error', 'Selected matter does not belong to this client.');
            }
        }

        $success = $this->signatureService->associateWithCategory(
            $document,
            $request->entity_type,
            $request->entity_id,
            $request->matter_id,
            $request->doc_category,
            $request->note
        );

        if ($success) {
            $message = 'Document successfully attached to ' . $request->entity_type . '!';
            if ($request->matter_id) {
                $matter = \App\Models\ClientMatter::find($request->matter_id);
                $message .= ' (Matter: ' . ($matter->client_unique_matter_no ?? '#' . $matter->id) . ')';
            }
            return back()->with('success', $message);
        } else {
            return back()->with('error', 'Failed to attach document. Please try again.');
        }
    }


    /**
     * Detach a document from its current association
     */
    public function detach(Request $request, $id)
    {
        $document = Document::findOrFail($id);
        
        // Check authorization (admin only)
        $this->authorize('update', $document);

        $staff = Auth::guard('admin')->user();
        if (! ($staff instanceof Staff && $staff->hasEffectiveSuperAdminPrivileges())) {
            return back()->with('error', 'Only administrators can detach documents.');
        }

        $request->validate([
            'reason' => 'nullable|string|max:500'
        ]);

        $success = $this->signatureService->detach(
            $document,
            $request->reason
        );

        if ($success) {
            return back()->with('success', 'Document successfully detached!');
        } else {
            return back()->with('error', 'Failed to detach document. Please try again.');
        }
    }


    /**
     * Bulk archive documents
     */
    public function bulkArchive(Request $request)
    {
        // Decode JSON if necessary
        $ids = is_string($request->ids) ? json_decode($request->ids, true) : $request->ids;
        
        $request->merge(['ids' => $ids]);
        $request->validate(['ids' => 'required|array|min:1']);
        
        try {
            $documents = Document::whereIn('id', $ids)->notArchived()->get();
            $archivedCount = 0;
            $skipped = 0;
            foreach ($documents as $doc) {
                if (!empty($doc->client_id)) {
                    $this->ensureCrmRecordAccess((int) $doc->client_id);
                }
                if (Auth::guard('admin')->user()->can('archive', $doc)) {
                    $doc->update(['status' => 'archived']);
                    $archivedCount++;
                } else {
                    $skipped++;
                }
            }
            
            $message = "Successfully archived {$archivedCount} document(s)";
            if ($skipped > 0) {
                $message .= " ({$skipped} skipped due to permissions)";
            }
            return back()->with('success', $message);
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to archive documents: ' . $e->getMessage());
        }
    }

    /**
     * Bulk void documents
     */
    public function bulkVoid(Request $request)
    {
        // Decode JSON if necessary
        $ids = is_string($request->ids) ? json_decode($request->ids, true) : $request->ids;
        
        $request->merge(['ids' => $ids]);
        $request->validate([
            'ids' => 'required|array|min:1',
            'reason' => 'nullable|string|max:500'
        ]);
        
        try {
            $staff = Auth::guard('admin')->user();
            $documents = Document::whereIn('id', $ids)->get();
            $count = 0;
            $skipped = 0;
            
            foreach ($documents as $doc) {
                if (!empty($doc->client_id)) {
                    $this->ensureCrmRecordAccess((int) $doc->client_id);
                }
                // Check authorization using Gate instead of policy directly
                if ($staff->can('void', $doc)) {
                    if ($this->signatureService->void($doc, $request->reason)) {
                        $count++;
                    }
                } else {
                    $skipped++;
                }
            }
            
            $message = "Successfully voided {$count} document(s)";
            if ($skipped > 0) {
                $message .= " ({$skipped} skipped due to permissions)";
            }
            
            return back()->with('success', $message);
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to void documents: ' . $e->getMessage());
        }
    }

    /**
     * Bulk resend reminders
     */
    public function bulkResend(Request $request)
    {
        // Decode JSON if necessary
        $ids = is_string($request->ids) ? json_decode($request->ids, true) : $request->ids;
        
        $request->merge(['ids' => $ids]);
        $request->validate(['ids' => 'required|array|min:1']);
        
        try {
            $staff = Auth::guard('admin')->user();
            $documents = Document::with('signers')->whereIn('id', $ids)->get();
            $sent = 0;
            $skipped = 0;
            
            foreach ($documents as $doc) {
                if (!empty($doc->client_id)) {
                    $this->ensureCrmRecordAccess((int) $doc->client_id);
                }
                if ($staff->can('sendReminder', $doc)) {
                    foreach ($doc->signers as $signer) {
                        if ($signer->status === 'pending') {
                            if ($this->signatureService->remind($signer)) {
                                $sent++;
                            } else {
                                $skipped++;
                            }
                        }
                    }
                } else {
                    $skipped++;
                }
            }
            
            $message = "Sent {$sent} reminder(s)";
            if ($skipped > 0) {
                $message .= " ({$skipped} skipped due to limits)";
            }
            
            return back()->with('success', $message);
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to send reminders: ' . $e->getMessage());
        }
    }


    /**
     * Preview email template before sending
     */
    public function previewEmail(Request $request)
    {
        $request->validate([
            'template' => 'required|string',
            'signer_name' => 'required|string',
            'document_title' => 'nullable|string',
            'message' => 'nullable|string',
        ]);

        $template = $request->template;
        $documentTitle = $request->document_title ?: 'Your Document';
        
        // Mock data for preview
        $templateData = [
            'signerName' => $request->signer_name,
            'documentTitle' => $documentTitle,
            'signingUrl' => url('/sign/preview/token-preview'),
            'message' => $request->message ?: 'Please review and sign the attached document.',
            'documentType' => 'document',
            'dueDate' => now()->addDays(7)->format('F j, Y'),
            'reminderNumber' => 1, // For reminder template
        ];

        try {
            $html = view($template, $templateData)->render();
            
            return response()->json([
                'success' => true,
                'html' => $html
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to render template: ' . $e->getMessage()
            ], 500);
        }
    }
}