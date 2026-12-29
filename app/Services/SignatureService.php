<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Signer;
use App\Models\Admin;
use App\Models\Staff;
use App\Models\ActivitiesLog;
use Illuminate\Support\Str;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;

class SignatureService
{
    protected EmailConfigService $emailConfigService;
    protected MailRoutingService $mailRouting;
    protected SignatureAuditService $auditService;

    /**
     * Constructor with dependency injection
     */
    public function __construct(
        EmailConfigService $emailConfigService,
        MailRoutingService $mailRouting,
        ?SignatureAuditService $auditService = null
    ) {
        $this->emailConfigService = $emailConfigService;
        $this->mailRouting = $mailRouting;
        $this->auditService = $auditService ?? app(SignatureAuditService::class);
    }

    /**
     * Resolve staff id for signature_activities.created_by (FK to staff.id).
     */
    protected function activityCreatorId(): ?int
    {
        $id = Auth::guard('admin')->id();

        if ($id === null) {
            return null;
        }

        return Staff::whereKey($id)->exists() ? (int) $id : null;
    }

    /**
     * Send a document for signature
     *
     * @param Document $document
     * @param array $signers Array of ['email' => '', 'name' => '']
     * @param array $options Additional options (subject, message, from_email, template, attachments)
     * @return bool
     */
    public function send(Document $document, array $signers, array $options = []): bool
    {
        try {
            $createdSigners = [];

            foreach ($signers as $signerData) {
                $signer = $document->signers()->create([
                    'email' => $signerData['email'],
                    'name' => $signerData['name'],
                    'token' => Str::random(64),
                    'status' => 'pending',
                ]);

                $createdSigners[] = $signer;
            }

            // Update document status and tracking
            $document->update([
                'status' => 'sent',
            ]);

            $this->auditService->log(
                $document,
                'sent',
                'Document sent for signature to ' . count($createdSigners) . ' signer(s)',
                [
                    'signer_ids' => collect($createdSigners)->pluck('id')->all(),
                    'signer_emails' => collect($createdSigners)->pluck('email')->all(),
                ],
                null,
                SignatureAuditService::ACTOR_STAFF
            );

            // Send emails to all signers
            foreach ($createdSigners as $signer) {
                $this->sendSigningEmail($document, $signer, $options);
            }

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to send document for signature', [
                'document_id' => $document->id,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Resolve sender details from selected sender or defaults.
     */
    protected function resolveFrom(?string $preferredFrom = null): array
    {
        $fromAddress = $preferredFrom ?: config('mail.from.address');
        $fromName = config('mail.from.name', config('app.name'));
        $signature = '';

        if (!empty($fromAddress)) {
            $emailAccount = \App\Models\Email::where('status', true)
                ->where('email', $fromAddress)
                ->first();
            if ($emailAccount) {
                $fromName = $emailAccount->display_name ?: $fromName;
                $signature = $emailAccount->email_signature ?: '';
            }
        }

        if (empty($signature)) {
            $default = $this->emailConfigService->getDefaultAccount();
            $signature = $default['email_signature'] ?? '';
            $fromAddress = $fromAddress ?: ($default['from_address'] ?? config('mail.from.address'));
            $fromName = $fromName ?: ($default['from_name'] ?? config('mail.from.name', config('app.name')));
        }

        return [
            'from_address' => $fromAddress,
            'from_name' => $fromName,
            'email_signature' => $signature,
        ];
    }

    /**
     * Send signing email to a signer using AWS SES mailer.
     */
    protected function sendSigningEmail(Document $document, Signer $signer, array $options = []): void
    {
        try {
            $signingUrl = url("/sign/{$document->id}/{$signer->token}");
            
            // Determine template based on document type or options
            $template = $options['template'] ?? 'emails.signature.send';
            if (($options['document_type'] ?? null) === 'agreement') {
                $template = 'emails.signature.send_agreement';
            }
            
            $subject = $options['subject'] ?? ('Document Signature Request from ' . config('app.name'));
            $message = $options['message'] ?? "Please review and sign the attached document.";
            $from = $this->resolveFrom($options['from_email'] ?? null);
            
            // Prepare template data
            $templateData = [
                'signerName' => $signer->name,
                'documentTitle' => $document->display_title,
                'signingUrl' => $signingUrl,
                'emailMessage' => $message,
                'documentType' => $options['document_type'] ?? 'document',
                'dueDate' => ($options['due_at'] ?? null)?->format('F j, Y'),
                'emailSignature' => $from['email_signature'] ?? '',
            ];

            // Prepare attachments
            $attachments = [];
            if (isset($options['attachments']) && is_array($options['attachments'])) {
                $attachments = $options['attachments'];
            }

            $mailerName = $this->mailRouting->resolveMailerName($from['from_address'] ?? null);

            $this->mailRouting->sendClosure($template, $templateData, function (Message $mail) use ($signer, $subject, $from, $attachments) {
                $mail->to($signer->email, $signer->name)
                    ->subject($subject)
                    ->from($from['from_address'], $from['from_name']);

                foreach ($attachments as $attachment) {
                    if (is_string($attachment) && file_exists($attachment)) {
                        $mail->attach($attachment);
                        continue;
                    }

                    if (is_array($attachment)) {
                        $path = $attachment['path'] ?? null;
                        if ($path && file_exists($path)) {
                            $attachOptions = [];
                            if (!empty($attachment['name'])) {
                                $attachOptions['as'] = $attachment['name'];
                            }
                            if (!empty($attachment['mime'])) {
                                $attachOptions['mime'] = $attachment['mime'];
                            }
                            $mail->attach($path, $attachOptions);
                        }
                    }
                }
            }, $from['from_address'] ?? null);

            $this->auditService->log(
                $document,
                'email_sent',
                "Email sent successfully to {$signer->name} ({$signer->email})",
                [
                    'signer_id' => $signer->id,
                    'signer_email' => $signer->email,
                    'signer_name' => $signer->name,
                    'subject' => $subject,
                    'mailer' => $mailerName,
                    'status' => 'sent_via_'.$mailerName,
                    'email_account' => $from['from_address'],
                ],
                $signer,
                SignatureAuditService::ACTOR_STAFF
            );

            Log::info('Signing email sent', [
                'document_id' => $document->id,
                'signer_email' => $signer->email,
                'template' => $template,
                'mailer' => $mailerName,
                'email_account' => $from['from_address'],
            ]);
        } catch (\Exception $e) {
            try {
                $this->auditService->log(
                    $document,
                    'email_failed',
                    "Failed to send email to {$signer->name} ({$signer->email}): {$e->getMessage()}",
                    [
                        'signer_id' => $signer->id,
                        'signer_email' => $signer->email,
                        'signer_name' => $signer->name,
                        'error' => $e->getMessage(),
                        'error_trace' => substr($e->getTraceAsString(), 0, 500),
                    ],
                    $signer,
                    SignatureAuditService::ACTOR_STAFF
                );
            } catch (\Exception $noteException) {
                Log::warning('Failed to create email failure note', [
                    'document_id' => $document->id,
                    'error' => $noteException->getMessage()
                ]);
            }

            Log::error('Failed to send signing email', [
                'document_id' => $document->id,
                'signer_id' => $signer->id,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }

    /**
     * First N reminders use a short cooldown; further reminders use a long cooldown.
     */
    public const FAST_REMINDER_LIMIT = 3;

    public const FAST_REMINDER_COOLDOWN_MINUTES = 10;

    public const SLOW_REMINDER_COOLDOWN_MINUTES = 24 * 60;

    /**
     * Minutes to wait before the next reminder for this signer.
     * First 3 reminders: 10 minutes; after that: 24 hours.
     */
    public function reminderCooldownMinutes(Signer $signer): int
    {
        return (int) $signer->reminder_count >= self::FAST_REMINDER_LIMIT
            ? self::SLOW_REMINDER_COOLDOWN_MINUTES
            : self::FAST_REMINDER_COOLDOWN_MINUTES;
    }

    public function isReminderCooldownActive(Signer $signer): bool
    {
        if (! $signer->last_reminder_sent_at) {
            return false;
        }

        return $signer->last_reminder_sent_at->isAfter(
            now()->subMinutes($this->reminderCooldownMinutes($signer))
        );
    }

    public function reminderCooldownMessage(Signer $signer): string
    {
        $minutes = $this->reminderCooldownMinutes($signer);

        if ($minutes >= 60 && $minutes % 60 === 0) {
            $hours = (int) ($minutes / 60);

            return 'Reminder cooldown active. Please wait '.$hours.' '
                .($hours === 1 ? 'hour' : 'hours').' between reminders.';
        }

        return 'Reminder cooldown active. Please wait '.$minutes.' minutes between reminders.';
    }

    /**
     * Send reminder to a signer using AWS SES mailer.
     */
    public function remind(Signer $signer, array $options = []): bool
    {
        $document = $signer->document;

        try {
            // Check if signature is cancelled - cannot send reminders to cancelled signers
            if ($signer->status === 'cancelled') {
                throw new \Exception('Cannot send reminder. Signature has been cancelled.');
            }
            
            // Check if already signed - no need to send reminders
            if ($signer->status === 'signed') {
                throw new \Exception('Cannot send reminder. Document has already been signed.');
            }

            if ($this->isReminderCooldownActive($signer)) {
                throw new \Exception($this->reminderCooldownMessage($signer));
            }

            $signingUrl = url("/sign/{$document->id}/{$signer->token}");
            $from = $this->resolveFrom($options['from_email'] ?? null);

            $templateData = [
                'signerName' => $signer->name,
                'documentTitle' => $document->display_title,
                'signingUrl' => $signingUrl,
                'reminderNumber' => $signer->reminder_count + 1,
                'dueDate' => null,
                'emailSignature' => $from['email_signature'] ?? '',
            ];

            $mailerName = $this->mailRouting->resolveMailerName($from['from_address'] ?? null);

            $this->mailRouting->sendClosure('emails.signature.reminder', $templateData, function (Message $mail) use ($signer, $from) {
                $mail->to($signer->email, $signer->name)
                    ->subject('Reminder: Please Sign Your Document - ' . config('app.name'))
                    ->from($from['from_address'], $from['from_name']);
            }, $from['from_address'] ?? null);

            // Update reminder tracking
            $signer->update([
                'last_reminder_sent_at' => now(),
                'reminder_count' => $signer->reminder_count + 1
            ]);

            $this->auditService->log(
                $document,
                'reminder_sent',
                "Reminder #{$signer->reminder_count} sent to {$signer->name} ({$signer->email})",
                [
                    'signer_id' => $signer->id,
                    'signer_email' => $signer->email,
                    'signer_name' => $signer->name,
                    'reminder_number' => $signer->reminder_count,
                    'mailer' => $mailerName,
                    'status' => 'sent_via_'.$mailerName,
                ],
                $signer,
                SignatureAuditService::ACTOR_STAFF
            );

            Log::info('Reminder sent', [
                'signer_id' => $signer->id,
                'reminder_count' => $signer->reminder_count,
                'mailer' => $mailerName,
                'email_account' => $from['from_address']
            ]);

            return true;
        } catch (\Exception $e) {
            try {
                $this->auditService->log(
                    $document,
                    'email_failed',
                    "Failed to send reminder to {$signer->name} ({$signer->email}): {$e->getMessage()}",
                    [
                        'signer_id' => $signer->id,
                        'signer_email' => $signer->email,
                        'signer_name' => $signer->name,
                        'reminder_number' => $signer->reminder_count + 1,
                        'error' => $e->getMessage(),
                    ],
                    $signer,
                    SignatureAuditService::ACTOR_STAFF
                );
            } catch (\Exception $noteException) {
                Log::warning('Failed to create reminder failure note', [
                    'document_id' => $document->id,
                    'error' => $noteException->getMessage()
                ]);
            }

            Log::error('Failed to send reminder', [
                'signer_id' => $signer->id,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Void a document
     */
    public function void(Document $document, ?string $reason = null): bool
    {
        try {
            $document->update([
                'status' => 'voided',
            ]);

            $this->auditService->log(
                $document,
                'voided',
                $reason ? "Document voided: {$reason}" : 'Document voided',
                ['reason' => $reason],
                null,
                SignatureAuditService::ACTOR_STAFF
            );

            if ($reason) {
                Log::info('Document voided', [
                    'document_id' => $document->id,
                    'reason' => $reason
                ]);
            }

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to void document', [
                'document_id' => $document->id,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Associate a document with an entity (Client or Lead)
     */
    public function associate(Document $document, string $entityType, int $entityId, ?string $note = null): bool
    {
        try {
            $updates = match($entityType) {
                'client' => ['client_id' => $entityId, 'lead_id' => null],
                'lead' => ['lead_id' => $entityId, 'client_id' => null],
                default => throw new \InvalidArgumentException("Invalid entity type: {$entityType}")
            };

            $document->update($updates);

            $this->auditService->log(
                $document,
                'associated',
                $note ?? "Document associated with {$entityType}",
                [
                    'entity_type' => $entityType,
                    'entity_id' => $entityId,
                ],
                null,
                SignatureAuditService::ACTOR_STAFF
            );

            // Create activity log on Client/Lead timeline
            if ($entityType === 'client') {
                ActivitiesLog::create([
                    'client_id' => $entityId,
                    'created_by' => $this->activityCreatorId(),
                    'activity_type' => 'document',
                    'subject' => "Document #{$document->id} attached",
                    'description' => $note ?? "Document '{$document->display_title}' was attached to this client",
                    'task_status' => 0,
                    'pin' => 0,
                ]);
            }

            // Log the association
            Log::info('Document associated', [
                'document_id' => $document->id,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'note' => $note
            ]);

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to associate document', [
                'document_id' => $document->id,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Associate a document with category-specific storage and matter
     */
    public function associateWithCategory(Document $document, string $entityType, int $entityId, ?int $matterId, string $docCategory, ?string $note = null): bool
    {
        try {
            if (! in_array($entityType, ['client', 'lead'], true)) {
                throw new \InvalidArgumentException("Invalid entity type: {$entityType}");
            }

            // Determine document type based on category
            $docType = match($docCategory) {
                'visa', 'matter' => 'matter',
                'personal' => 'personal',
                default => 'general'
            };

            if ($matterId) {
                $belongs = \App\Models\ClientMatter::where('id', $matterId)->where('client_id', $entityId)->exists();
                if (!$belongs) {
                    return false;
                }
            }

            $updates = [
                'client_matter_id' => $matterId,
                'doc_type' => $docType,
            ];
            if ($entityType === 'client') {
                $updates['client_id'] = $entityId;
                $updates['lead_id'] = null;
            } else {
                $updates['lead_id'] = $entityId;
                $updates['client_id'] = null;
            }
            $document->update($updates);

            $this->auditService->log(
                $document,
                'associated',
                $note ?? "Document associated with {$entityType} ({$docCategory})",
                [
                    'entity_type' => $entityType,
                    'entity_id' => $entityId,
                    'matter_id' => $matterId,
                    'doc_category' => $docCategory,
                    'doc_type' => $docType,
                ],
                null,
                SignatureAuditService::ACTOR_STAFF
            );

            // Create activity log on Client/Lead timeline
            if ($entityType === 'client') {
                $matterText = $matterId ? " (Matter: #{$matterId})" : '';
                ActivitiesLog::create([
                    'client_id' => $entityId,
                    'created_by' => $this->activityCreatorId(),
                    'activity_type' => 'document',
                    'subject' => "Document #{$document->id} attached to {$docCategory} documents{$matterText}",
                    'description' => $note ?? "Document '{$document->display_title}' was attached to this client's {$docCategory} documents",
                    'task_status' => 0,
                    'pin' => 0,
                ]);
            }

            // Log the association
            Log::info('Document associated with category', [
                'document_id' => $document->id,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'matter_id' => $matterId,
                'doc_category' => $docCategory,
                'doc_type' => $docType,
                'note' => $note
            ]);

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to associate document with category', [
                'document_id' => $document->id,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Detach a document from its association
     */
    public function detach(Document $document, ?string $reason = null): bool
    {
        try {
            $oldClientId = $document->client_id;
            $oldLeadId = $document->lead_id;
            $entityType = $oldClientId ? 'client' : 'lead';
            $oldEntityId = $oldClientId ?? $oldLeadId;

            $document->update([
                'client_id' => null,
                'lead_id' => null,
            ]);

            $this->auditService->log(
                $document,
                'detached',
                $reason ?? "Document detached from {$entityType}",
                [
                    'old_entity_type' => $entityType,
                    'old_entity_id' => $oldEntityId,
                ],
                null,
                SignatureAuditService::ACTOR_STAFF
            );

            // Create activity log on Client/Lead timeline
            if ($oldClientId) {
                ActivitiesLog::create([
                    'client_id' => $oldClientId,
                    'created_by' => $this->activityCreatorId(),
                    'activity_type' => 'document',
                    'subject' => "Document #{$document->id} detached",
                    'description' => $reason ?? "Document '{$document->display_title}' was detached from this client",
                    'task_status' => 0,
                    'pin' => 0,
                ]);
            }

            // Log the detachment
            if ($reason) {
                Log::info('Document detached', [
                    'document_id' => $document->id,
                    'reason' => $reason
                ]);
            }

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to detach document', [
                'document_id' => $document->id,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Auto-suggest association based on signer email
     */
    public function suggestAssociation(string $email): ?array
    {
        // Try to find matching client or lead (both are in admins table with type = 'client' or 'lead')
        $query = Admin::where('email', $email)
            ->whereIn('type', ['client', 'lead'])
            ->whereNull('is_deleted');
        \App\Support\StaffClientVisibility::restrictAdminEloquentQuery($query);
        $entity = $query->first();

        if ($entity) {
            // Determine if it's a client or lead based on type field
            $entityType = ($entity->type === 'lead') ? 'lead' : 'client';
            
            if ($entityType === 'client') {
                // Get client's matters
                $matters = \DB::table('client_matters')
                    ->where('client_id', $entity->id)
                    ->join('matters', 'client_matters.sel_matter_id', '=', 'matters.id')
                    ->select(
                        'client_matters.id',
                        'client_matters.client_unique_matter_no',
                        'matters.title as matter_title',
                        'client_matters.matter_status'
                    )
                    ->orderBy('client_matters.created_at', 'desc');
                \App\Support\MatterScopedAccess::constrainMatterRows($matters, 'client_matters');
                $matters = $matters
                    ->get()
                    ->map(function($matter) {
                        return [
                            'id' => $matter->id,
                            'label' => $matter->client_unique_matter_no . ' - ' . $matter->matter_title,
                            'status' => $matter->matter_status
                        ];
                    })
                    ->toArray();
            } else {
                // Leads don't have matters
                $matters = [];
            }

            return [
                'type' => $entityType,
                'id' => $entity->id,
                'name' => trim("{$entity->first_name} {$entity->last_name}"),
                'email' => $entity->email,
                'matters' => $matters,
                'has_matters' => count($matters) > 0
            ];
        }

        return null;
    }

    /**
     * Archive old drafts
     */
    public function archiveOldDrafts(int $daysOld = 30): int
    {
        $count = Document::where('status', 'draft')
            ->where('created_at', '<', now()->subDays($daysOld))
            ->notArchived()
            ->update(['status' => 'archived']);

        Log::info("Archived {$count} old draft documents");

        return $count;
    }

    /**
     * Get pending count for a user
     */
    public function getPendingCount(int $userId): int
    {
        return Document::forUser($userId)
            ->byStatus('sent')
            ->notArchived()
            ->count();
    }
}

