<?php
namespace App\Http\Controllers\CRM;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Services\CrmDurableStorage;

use App\Models\Admin;
use App\Models\Staff;
use App\Models\Company;
use App\Models\Lead;
use App\Models\ActivitiesLog;
// use App\Models\OnlineForm; // REMOVED: OnlineForm model has been deleted
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Barryvdh\DomPDF\Facade as PDF;
use App\Models\CheckinLog;
use App\Models\Notification;
use App\Models\Note;
use App\Models\BookingAppointment;
// clientServiceTaken model removed - table client_service_takens does not exist
use App\Models\AccountClientReceipt;

use App\Models\Matter;
use App\Models\ClientMatter;
use App\Models\Branch;
use App\Support\CrmListingTextSearch;
use App\Support\MatterStreamHelper;
use App\Support\ClientTagStorage;
use App\Support\ClientActivity;
use App\Support\ReleaseSessionLock;
use App\Support\EmailTimelineActivity;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Mail;
use App\Services\TaskTimelineService;
use App\Services\ClientMatterTaskSyncService;
use App\Services\ClientReferenceService;
use App\Services\ClientAccountTabService;
use App\Services\ClientDetailService;
use App\Services\ClientDetailTabHtmlService;
use App\Services\MatterAssigneeDefaults;
use App\Support\ActivityFeedAccountingSource;
use App\Support\ActivityFeedQuery;
use App\Support\GlobalSearchPhoneMatcher;
use App\Support\NoteDescriptionHtml;
use App\Support\StaffClientVisibility;
use App\Support\WorkflowStageCatalog;

use DateTime;
use DateTimeZone;

use App\Models\ClientAddress; // Import the ClientAddress model
use App\Models\ClientContact; // Import the ClientAddress model
use App\Models\ClientEmail; // Import the ClientAddress model
use App\Models\AppointmentConsultant; // Import the AppointmentConsultant model

use App\Models\EmailRecord;
use Carbon\Carbon;
use Illuminate\Validation\Rule;

use Illuminate\Support\Facades\Validator;
use GuzzleHttp\Client;

use App\Models\EmailTemplate;
use App\Models\SmsTemplate;

use Illuminate\Support\Facades\Http;

use App\Models\PersonalDocumentType;
use App\Mail\HubdocInvoiceMail;
use App\Services\Sms\UnifiedSmsManager;
use App\Services\BansalAppointmentSync\BansalApiClient;
use App\Services\ClientExportService;
use App\Services\ClientImportService;
use App\Services\ClientMergeService;
use App\Services\LeadSpreadsheetImportService;
use App\Traits\ClientAuthorization;
use App\Traits\ClientHelpers;
use App\Traits\ClientQueries;
use App\Traits\LogsClientActivity;
use App\Http\Controllers\Concerns\EnsuresCrmRecordAccess;

class ClientsController extends Controller
{
    use ClientAuthorization, ClientHelpers, ClientQueries, LogsClientActivity, EnsuresCrmRecordAccess;
    
    protected $openAiClient;
    protected $smsManager;

    /** @var bool|null Cached for the current request only */
    protected $googleReviewCrmTemplateExistsCache = null;

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct(UnifiedSmsManager $smsManager)
    {
        $this->middleware('auth:admin');
        $this->smsManager = $smsManager;

        $this->openAiClient = new Client([
            'base_uri' => 'https://api.openai.com/v1/',
            'headers' => [
                'Authorization' => 'Bearer ' . config('services.openai.api_key'),
                'Content-Type' => 'application/json',
            ],
        ]);
    }

    /**
     * Default "not picked call" SMS body from sms_templates (alias not_picked_call), with client name filled in.
     */
    protected function notPickedCallSmsDefaultForClient(Admin $client): string
    {
        $rawFirst = trim((string) ($client->first_name ?? ''));
        $first = $rawFirst !== ''
            ? mb_convert_case(mb_strtolower($rawFirst), MB_CASE_TITLE, 'UTF-8')
            : 'Client';

        $rendered = $this->smsManager->renderTemplateByAlias('not_picked_call', [
            'first_name' => $first,
            'office_phone' => (string) config('app.brand.phone'),
        ]);

        if ($rendered !== null) {
            return $rendered;
        }

        $phone = (string) config('app.brand.phone');

        return "Hi {$first},\n\nWe tried reaching you but couldn't connect. Please call us at {$phone} or let us know a suitable time.\n\nPlease do not reply via SMS.\n\n" . config('app.name');
    }

	/**
     * All Vendors.
     *
     * @return \Illuminate\Http\Response
    */
    public function index(Request $request)
	{
        $listScope = strtolower(trim((string) $request->get('list', 'clients')));
        if (! in_array($listScope, ['master', 'clients'], true)) {
            $listScope = 'clients';
        }

		// Check authorization using trait
		if ($this->hasClientListModuleAccess()) {
            $allowedPerPage = [10, 20, 50, 100, 200];
            $perPage = (int) $request->get('per_page', 20);
            if (! in_array($perPage, $allowedPerPage, true)) {
                $perPage = 20;
            }
            $perPage = 20;

            if ($listScope === 'clients') {
                $baseMatterQuery = $this->getClientsTabMatterListingQuery();
                $totalData = $baseMatterQuery->count();
                $query = $this->applyClientMatterListingFilters($baseMatterQuery, $request);
                $lists = $query->orderByDesc('cm.id')
                    ->paginate($perPage)
                    ->appends($request->except('page'));
                $this->attachMatterListingOpposingPartyNames($lists);
                $activeMatterRefsByClientId = [];
                $primaryOpposingPartyByClientId = [];
            } else {
                $query = $this->getBaseMasterListQuery();
                $totalData = $query->count();
                $query = $this->applyClientFilters($query, $request);
                $lists = $query->sortable(['id' => 'desc'])
                    ->paginate($perPage)
                    ->appends($request->except('page'));
                $pageClientIds = $lists->pluck('id')->filter()->map(fn ($id) => (int) $id)->values()->all();
                $activeMatterRefsByClientId = $this->getActiveMatterRefsByClientIds($pageClientIds);
                $primaryOpposingPartyByClientId = $this->getPrimaryOpposingPartyNamesByClientIds($pageClientIds);
            }

            $pageClientIds = $lists->pluck('id')->filter()->map(fn ($id) => (int) $id)->values()->all();
            $unreadEmailCounts = $this->getUnreadEmailCountsByClientIds($pageClientIds);
            $unreadEmailMatterRefs = $this->getUnreadEmailMatterRefsByClientIds($pageClientIds);
		} else {
		    $query = $this->getEmptyClientQuery();
            $allowedPerPage = [10, 20, 50, 100, 200];
            $perPage = (int) $request->get('per_page', 20);
            if (!in_array($perPage, $allowedPerPage, true)) {
                $perPage = 20;
            }
            $perPage = 20;
		    $lists = $query->sortable(['id' => 'desc'])->paginate($perPage);
		    $totalData = 0;
            $unreadEmailCounts = [];
            $unreadEmailMatterRefs = [];
            $activeMatterRefsByClientId = [];
            $primaryOpposingPartyByClientId = [];
		}
		
		return view('crm.clients.index', compact([
            'lists',
            'totalData',
            'perPage',
            'unreadEmailCounts',
            'unreadEmailMatterRefs',
            'activeMatterRefsByClientId',
            'primaryOpposingPartyByClientId',
            'listScope',
        ]));
    }

    /**
     * Active matter numbers keyed by client id (newest first).
     *
     * @param  list<int>  $clientIds
     * @return array<int, list<string>>
     */
    private function getActiveMatterRefsByClientIds(array $clientIds): array
    {
        $clientIds = array_values(array_unique(array_filter(array_map('intval', $clientIds))));
        if ($clientIds === []) {
            return [];
        }

        $closedStages = ['file closed', 'withdrawn', 'refund', 'discontinued'];

        $rows = DB::table('client_matters as cm')
            ->leftJoin('workflow_stages as ws', 'cm.workflow_stage_id', '=', 'ws.id')
            ->whereIn('cm.client_id', $clientIds)
            ->where('cm.matter_status', 1)
            ->whereNotNull('cm.sel_matter_id')
            ->whereNotNull('cm.client_unique_matter_no')
            ->where('cm.client_unique_matter_no', '!=', '')
            ->where(function ($q) use ($closedStages) {
                $q->whereNull('ws.name')
                    ->orWhereRaw(
                        'LOWER(TRIM(ws.name)) NOT IN (' . implode(',', array_fill(0, count($closedStages), '?')) . ')',
                        $closedStages
                    );
            })
            ->orderByDesc('cm.id');
        \App\Support\MatterScopedAccess::constrainMatterRows($rows, 'cm');
        $rows = $rows->get(['cm.client_id', 'cm.client_unique_matter_no']);

        $grouped = [];
        foreach ($rows as $row) {
            $cid = (int) $row->client_id;
            $ref = trim((string) $row->client_unique_matter_no);
            if ($ref === '') {
                continue;
            }
            $grouped[$cid] ??= [];
            if (! in_array($ref, $grouped[$cid], true)) {
                $grouped[$cid][] = $ref;
            }
        }

        return $grouped;
    }

    /**
     * Primary other-party name for each client's newest active matter.
     *
     * @param  list<int>  $clientIds
     * @return array<int, string>
     */
    private function getPrimaryOpposingPartyNamesByClientIds(array $clientIds): array
    {
        $clientIds = array_values(array_unique(array_filter(array_map('intval', $clientIds))));
        if ($clientIds === [] || ! Schema::hasTable('client_matter_opposing_parties')) {
            return [];
        }

        $matters = DB::table('client_matters')
            ->whereIn('client_id', $clientIds)
            ->where('matter_status', 1)
            ->orderByDesc('id');
        \App\Support\MatterScopedAccess::constrainMatterRows($matters, 'client_matters');
        $matters = $matters->get(['id', 'client_id']);

        $matterIdByClient = [];
        foreach ($matters as $matter) {
            $cid = (int) $matter->client_id;
            if (! isset($matterIdByClient[$cid])) {
                $matterIdByClient[$cid] = (int) $matter->id;
            }
        }

        if ($matterIdByClient === []) {
            return [];
        }

        $partyNamesByMatterId = $this->getPrimaryOpposingPartyNamesByMatterIds(array_values($matterIdByClient));
        $result = [];
        foreach ($matterIdByClient as $clientId => $matterId) {
            $name = $partyNamesByMatterId[$matterId] ?? '';
            if ($name !== '') {
                $result[$clientId] = $name;
            }
        }

        return $result;
    }

    /**
     * First other-party name keyed by client_matter id (sort_order, then id).
     *
     * @param  list<int>  $matterIds
     * @return array<int, string>
     */
    private function getPrimaryOpposingPartyNamesByMatterIds(array $matterIds): array
    {
        $matterIds = array_values(array_unique(array_filter(array_map('intval', $matterIds))));
        if ($matterIds === [] || ! Schema::hasTable('client_matter_opposing_parties')) {
            return [];
        }

        $partyColumns = ['client_matter_id', 'name'];
        if (Schema::hasColumn('client_matter_opposing_parties', 'party_role')) {
            $partyColumns[] = 'party_role';
        }

        $parties = DB::table('client_matter_opposing_parties')
            ->whereIn('client_matter_id', $matterIds)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get($partyColumns);

        $result = [];
        $defendantLocked = [];
        foreach ($parties as $party) {
            $matterId = (int) $party->client_matter_id;
            $name = trim((string) ($party->name ?? ''));
            if ($name === '') {
                continue;
            }

            $role = strtolower(trim((string) ($party->party_role ?? '')));
            if ($role === 'defendant') {
                $result[$matterId] = $name;
                $defendantLocked[$matterId] = true;
                continue;
            }

            if (! isset($result[$matterId]) && empty($defendantLocked[$matterId])) {
                $result[$matterId] = $name;
            }
        }

        return $result;
    }

    /**
     * Opposing-party display name on Clients-tab matter rows (keyed by client_matter id).
     */
    private function attachMatterListingOpposingPartyNames($lists): void
    {
        $items = collect(method_exists($lists, 'items') ? $lists->items() : $lists);
        if ($items->isEmpty()) {
            return;
        }

        $matterIds = $items->pluck('listing_client_matter_id')->filter()->map(fn ($id) => (int) $id)->values()->all();
        $namesByMatterId = $this->getPrimaryOpposingPartyNamesByMatterIds($matterIds);

        foreach ($items as $row) {
            $matterId = (int) ($row->listing_client_matter_id ?? 0);
            $row->listing_opposing_party_name = $namesByMatterId[$matterId] ?? '';
        }
    }

    public function clientsmatterslist(Request $request)
    {
        return $this->renderMattersListTab($request, 'active');
    }

    /**
     * Display closed matters (matter_status=0 or workflow stages: File Closed, Withdrawn, Refund, Discontinued).
     * Mirrors clientsmatterslist but filters for archived/closed matters.
     */
    public function closedmatterslist(Request $request)
    {
        return $this->renderMattersListTab($request, 'closed');
    }

    /**
     * Shared Active/Closed matters listing for SPA tab switching.
     *
     * @return \Illuminate\View\View|\Illuminate\Http\JsonResponse
     */
    private function renderMattersListTab(Request $request, string $listTab)
    {
        $listTab = $listTab === 'closed' ? 'closed' : 'active';
        $closedStages = ['file closed', 'withdrawn', 'refund', 'discontinued'];
        $isClosed = $listTab === 'closed';
        $teamMembers = collect();
        $perPage = 20;
        $sortField = $request->get('sort', 'cm.id');
        $sortDirection = $request->get('direction', 'desc');

        $staffUser = auth('admin')->user();
        // Closed Matters browse tab stays with people who can see client files broadly.
        // Super Admin, the Calling Team, and Ajay, Khushi, and Kabir see every row.
        // Everyone else only sees closed matters they are listed on.
        $canSeeClosedMattersTab = $staffUser instanceof \Illuminate\Contracts\Auth\Authenticatable
            && StaffClientVisibility::seesAllClientMatters($staffUser);
        if ($isClosed && ! $canSeeClosedMattersTab) {
            if ($request->ajax() || $request->wantsJson() || $request->boolean('spa')) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have access to the closed matters list.',
                ], 403);
            }

            return redirect()
                ->route('dashboard')
                ->with('error', 'You do not have access to the closed matters list.');
        }

        if ($this->hasClientListModuleAccess()) {
            $query = DB::table('client_matters as cm')
                ->join('admins as ad', 'cm.client_id', '=', 'ad.id')
                ->leftJoin('matters as ma', 'ma.id', '=', 'cm.sel_matter_id')
                ->leftJoin('workflow_stages as ws', 'cm.workflow_stage_id', '=', 'ws.id')
                ->select(
                    'cm.*',
                    'ad.client_id as client_unique_id',
                    'ad.first_name',
                    'ad.last_name',
                    'ad.email',
                    'ma.title',
                    'ma.nick_name',
                    'ad.dob',
                    'ws.name as workflow_stage_name'
                )
                ->where('ad.is_archived', '=', '0')
                ->where('ad.type', '=', 'client')
                ->whereNull('ad.is_deleted');

            if ($isClosed) {
                $query->where(function ($q) use ($closedStages) {
                    $q->where('cm.matter_status', '=', '0')
                        ->orWhereRaw(
                            'LOWER(TRIM(ws.name)) IN (' . implode(',', array_fill(0, count($closedStages), '?')) . ')',
                            $closedStages
                        );
                });
            } else {
                $query->where('cm.matter_status', '=', '1')
                    ->whereNotNull('cm.client_unique_matter_no')
                    ->where('cm.client_unique_matter_no', '!=', '')
                    ->where(function ($q) use ($closedStages) {
                        $q->whereNull('ws.name')
                            ->orWhereRaw(
                                'LOWER(TRIM(ws.name)) NOT IN (' . implode(',', array_fill(0, count($closedStages), '?')) . ')',
                                $closedStages
                            );
                    });
            }

            StaffClientVisibility::applyExcludeSuperAdminOnlyLockedClientsOnAdminJoin($query, 'ad');
            StaffClientVisibility::restrictMatterListToAllocatedClients($query, 'cm', 'ad');

            if ($request->has('sel_matter_id') && trim((string) $request->input('sel_matter_id')) !== '') {
                $query->where('cm.sel_matter_id', '=', $request->input('sel_matter_id'));
            }

            if ($request->has('client_id') && trim((string) $request->input('client_id')) !== '') {
                $query->where('ad.client_id', '=', $request->input('client_id'));
            }

            if ($request->has('name') && trim((string) $request->input('name')) !== '') {
                CrmListingTextSearch::applyToClientMattersJoinQuery($query, trim((string) $request->input('name')));
            }

            if ($request->filled('sel_legal_practitioner')) {
                $query->where('cm.sel_legal_practitioner', '=', $request->input('sel_legal_practitioner'));
            }

            if ($request->filled('sel_person_responsible')) {
                $query->where('cm.sel_person_responsible', '=', $request->input('sel_person_responsible'));
            }

            if ($request->filled('sel_person_assisting')) {
                $query->where('cm.sel_person_assisting', '=', $request->input('sel_person_assisting'));
            }

            if ($request->filled('closure_status')) {
                $closureStatus = $request->input('closure_status');
                if ($closureStatus === 'complete') {
                    $query->where('cm.matter_status', '=', '0')
                        ->whereIn('cm.discontinue_reason', \App\Support\MatterCompletionChecklist::completeReasonValues());
                } elseif ($closureStatus === 'discontinued') {
                    $query->where('cm.matter_status', '=', '0')
                        ->where(function ($q) {
                            $q->whereNull('cm.discontinue_reason')
                                ->orWhereNotIn('cm.discontinue_reason', \App\Support\MatterCompletionChecklist::completeReasonValues());
                        });
                }
            }

            if (
                $request->filled('quick_date_range') ||
                $request->filled('from_date') ||
                $request->filled('to_date')
            ) {
                [$startDate, $endDate] = $this->resolveClientDateRange($request);
                $dateField = $request->input('date_filter_field', 'created_at') === 'updated_at'
                    ? 'cm.updated_at'
                    : 'cm.created_at';

                if ($startDate && $endDate) {
                    $query->whereBetween($dateField, [$startDate, $endDate]);
                }
            }

            $totalData = $query->count();
            $query->orderBy($sortField, $sortDirection);

            $teamMembers = \App\Models\Staff::query()
                ->orderBy('first_name', 'asc')
                ->select('id', 'first_name', 'last_name')
                ->get();

            $lists = $query->paginate($perPage)->appends($request->except('page'));
            $this->attachMatterListLastActivity($lists);
            $this->attachMatterListOpposingPartyNames($lists);
        } else {
            $query = DB::table('client_matters as cm')
                ->join('admins as ad', 'cm.client_id', '=', 'ad.id')
                ->leftJoin('matters as ma', 'ma.id', '=', 'cm.sel_matter_id')
                ->leftJoin('workflow_stages as ws', 'cm.workflow_stage_id', '=', 'ws.id')
                ->select(
                    'cm.*',
                    'ad.client_id as client_unique_id',
                    'ad.first_name',
                    'ad.last_name',
                    'ad.email',
                    'ma.title',
                    'ma.nick_name',
                    'ad.dob',
                    'ws.name as workflow_stage_name'
                )
                ->where('ad.is_archived', '=', '0')
                ->where('ad.type', '=', 'client')
                ->whereNull('ad.is_deleted');

            if ($isClosed) {
                $query->where(function ($q) use ($closedStages) {
                    $q->where('cm.matter_status', '=', '0')
                        ->orWhereRaw(
                            'LOWER(TRIM(ws.name)) IN (' . implode(',', array_fill(0, count($closedStages), '?')) . ')',
                            $closedStages
                        );
                });
            } else {
                $query->where('cm.matter_status', '=', '1')
                    ->whereNotNull('cm.client_unique_matter_no')
                    ->where('cm.client_unique_matter_no', '!=', '')
                    ->where(function ($q) use ($closedStages) {
                        $q->whereNull('ws.name')
                            ->orWhereRaw(
                                'LOWER(TRIM(ws.name)) NOT IN (' . implode(',', array_fill(0, count($closedStages), '?')) . ')',
                                $closedStages
                            );
                    });
            }

            StaffClientVisibility::applyExcludeSuperAdminOnlyLockedClientsOnAdminJoin($query, 'ad');
            $query->orderBy($sortField, $sortDirection);
            $totalData = 0;
            $lists = $query->paginate($perPage);
            $this->attachMatterListLastActivity($lists);
            $this->attachMatterListOpposingPartyNames($lists);
        }

        $viewData = [
            'lists' => $lists,
            'totalData' => $totalData,
            'teamMembers' => $teamMembers,
            'perPage' => $perPage,
            'listTab' => $listTab,
            'activeUrl' => route('clients.clientsmatterslist'),
            'closedUrl' => route('clients.closedmatterslist'),
            'canSeeClosedMattersTab' => $canSeeClosedMattersTab,
        ];

        if ($request->boolean('spa')) {
            $totalForJson = method_exists($lists, 'total') ? $lists->total() : (int) $totalData;
            return response()->json([
                'html' => view('crm.clients.partials.matters-list-spa-body', $viewData)->render(),
                'listTab' => $listTab,
                'totalData' => $totalForJson,
                'currentPage' => method_exists($lists, 'currentPage') ? $lists->currentPage() : 1,
                'lastPage' => method_exists($lists, 'lastPage') ? $lists->lastPage() : 1,
                'url' => $isClosed ? $viewData['closedUrl'] : $viewData['activeUrl'],
                'title' => $isClosed ? 'Closed Matters' : 'Client Matters',
                'subtitle' => $isClosed
                    ? (number_format($totalForJson) . ' closed ' . \Illuminate\Support\Str::plural('matter', $totalForJson) . ' · Review history and reopen when needed')
                    : (number_format($totalForJson) . ' active ' . \Illuminate\Support\Str::plural('matter', $totalForJson) . ' · Search, filter and open matter files'),
            ]);
        }

        // Infinite scroll: return fragment only (no layout/scripts) so the page does not re-execute JS.
        if ($request->ajax()) {
            return response()
                ->view('crm.clients.partials.matters-list-ajax-fragment', $viewData)
                ->header('Content-Type', 'text/html; charset=UTF-8');
        }

        return view('crm.clients.matters-list-spa', $viewData);
    }

    /**
     * Attach matter-scoped last activity text/date onto the current page of matter list rows.
     *
     * Prefers an activities_log subject that mentions the matter number; falls back to
     * client_matters.updated_at_type + updated_at.
     *
     * @param  \Illuminate\Contracts\Pagination\Paginator|\Illuminate\Support\Collection|iterable  $lists
     */
    private function attachMatterListLastActivity($lists): void
    {
        $items = collect(method_exists($lists, 'items') ? $lists->items() : $lists);
        if ($items->isEmpty()) {
            return;
        }

        $clientIds = $items->pluck('client_id')->filter()->unique()->values()->all();
        $logsByClient = collect();
        if ($clientIds !== [] && Schema::hasTable('activities_logs')) {
            $recentLogs = ActivitiesLog::query()
                ->whereIn('client_id', $clientIds)
                ->where('created_at', '>=', Carbon::now()->subDays(180))
                ->orderByDesc('id')
                ->limit(max(200, count($clientIds) * 25))
                ->get(['id', 'client_id', 'subject', 'activity_type', 'created_at']);

            $logsByClient = $recentLogs->groupBy('client_id');
        }

        foreach ($items as $row) {
            $matterNo = strtolower(trim((string) ($row->client_unique_matter_no ?? '')));
            $matchedLog = null;
            $clientLogs = $logsByClient->get((int) ($row->client_id ?? 0));
            if ($clientLogs && $matterNo !== '') {
                $matchedLog = $clientLogs->first(function ($log) use ($matterNo) {
                    $subject = strtolower((string) ($log->subject ?? ''));

                    return $subject !== '' && str_contains($subject, $matterNo);
                });
            }

            if ($matchedLog) {
                $text = trim(preg_replace('/\s+/', ' ', strip_tags((string) ($matchedLog->subject ?? ''))) ?? '');
                if ($text === '') {
                    $text = $this->formatMatterActivityTypeLabel((string) ($matchedLog->activity_type ?? ''));
                }
                $at = $matchedLog->created_at;
            } else {
                $text = $this->formatMatterActivityTypeLabel($row->updated_at_type ?? null);
                $at = $row->updated_at ?? $row->created_at ?? null;
            }

            $row->last_activity_text = $text !== '' ? $text : '—';
            $row->last_activity_at = $at;
            try {
                $row->last_activity_display = $at
                    ? Carbon::parse($at)->timezone(config('app.timezone', 'Australia/Melbourne'))->format('d/m/Y H:i')
                    : '—';
            } catch (\Throwable $e) {
                $row->last_activity_display = '—';
            }
        }
    }

    /**
     * Attach primary other-party display name onto each matter list row.
     */
    private function attachMatterListOpposingPartyNames($lists): void
    {
        $items = collect(method_exists($lists, 'items') ? $lists->items() : $lists);
        if ($items->isEmpty()) {
            return;
        }

        $matterIds = $items->pluck('id')->filter()->map(fn ($id) => (int) $id)->values()->all();
        $namesByMatterId = $this->getPrimaryOpposingPartyNamesByMatterIds($matterIds);

        foreach ($items as $row) {
            $row->opposing_party_name = $namesByMatterId[(int) ($row->id ?? 0)] ?? '';
        }
    }

    private function formatMatterActivityTypeLabel(?string $type): string
    {
        $type = strtolower(trim((string) $type));
        if ($type === '') {
            return 'Updated';
        }

        return match (true) {
            str_contains($type, 'email') => 'Email',
            str_contains($type, 'sms') => 'SMS',
            str_contains($type, 'note') => 'Note',
            str_contains($type, 'sign') => 'Signed document',
            str_contains($type, 'document') || str_contains($type, 'upload') => 'Document uploaded',
            str_contains($type, 'stage') || str_contains($type, 'workflow') => 'Stage updated',
            str_contains($type, 'status') => 'Status changed',
            str_contains($type, 'payment') || str_contains($type, 'invoice') => 'Payment / invoice',
            str_contains($type, 'appointment') || str_contains($type, 'meeting') => 'Appointment',
            default => ucfirst(str_replace(['_', '-'], ' ', $type)),
        };
    }

    public function insights(Request $request)
    {
        $insightsUser = Auth::user();
        $insightsOk = ($insightsUser instanceof Staff && $insightsUser->hasEffectiveSuperAdminPrivileges())
            || in_array((int) ($insightsUser->role ?? 0), [12], true);
        if (! $insightsOk) {
            return redirect()->back()->with('error', 'Only admin and super admin can view insights.');
        }

        $section = $request->input('section', 'clients');
        $now = Carbon::now();

        // Client metrics
        $clientBaseQuery = $this->getBaseClientQuery();
        $clientStats = [
            'total' => (clone $clientBaseQuery)->count(),
            'new30' => (clone $clientBaseQuery)->where('created_at', '>=', $now->copy()->subDays(30))->count(),
            'inactive' => (clone $clientBaseQuery)->where('status', 0)->count(),
            'archived' => Admin::where('is_archived', 1)
                ->where('type', 'client')
                ->whereNull('is_deleted')
                ->count(),
        ];

        $clientStatusBreakdown = (clone $clientBaseQuery)
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->get()
            ->map(function ($row) {
                $row->label = ((int) $row->status === 1) ? 'Active' : 'Inactive';
                return $row;
            });

        $clientMonthlyGrowth = (clone $clientBaseQuery)
            ->select(
                DB::raw("TO_CHAR(created_at, 'YYYY-MM') as sort_key"),
                DB::raw("TO_CHAR(created_at, 'Mon YYYY') as label"),
                DB::raw('COUNT(*) as total')
            )
            ->where('created_at', '>=', $now->copy()->subMonths(5)->startOfMonth())
            ->groupBy('sort_key', 'label')
            ->orderBy('sort_key')
            ->get();

        $recentClients = (clone $clientBaseQuery)
            ->orderByDesc('created_at')
            ->limit(5)
            ->get(['id', 'first_name', 'last_name', 'client_id', 'created_at', 'status']);

        // Matter metrics
        $matterBase = DB::table('client_matters as cm')->where('cm.matter_status', 1);
        $matterStats = [
            'total' => (clone $matterBase)->count(),
            'new30' => (clone $matterBase)->where('cm.created_at', '>=', $now->copy()->subDays(30))->count(),
            'assigned' => (clone $matterBase)->whereNotNull('cm.sel_legal_practitioner')->count(),
        ];

        $mattersByAgent = DB::table('client_matters as cm')
            ->leftJoin('staff as agent', 'agent.id', '=', 'cm.sel_legal_practitioner')
            ->select(
                DB::raw("COALESCE(agent.first_name || ' ' || agent.last_name, 'Unassigned') as agent_name"),
                DB::raw('COUNT(*) as total')
            )
            ->groupBy('agent_name')
            ->orderByDesc('total')
            ->limit(5)
            ->get();

        $recentMatters = DB::table('client_matters as cm')
            ->join('admins as client', 'client.id', '=', 'cm.client_id')
            ->leftJoin('staff as agent', 'agent.id', '=', 'cm.sel_legal_practitioner')
            ->select(
                'cm.client_unique_matter_no',
                'cm.created_at',
                'client.first_name as client_first_name',
                'client.last_name as client_last_name',
                'agent.first_name as agent_first_name',
                'agent.last_name as agent_last_name'
            )
            ->orderByDesc('cm.created_at')
            ->limit(5)
            ->get();

        // Lead metrics
        $leadBase = Lead::query();
        $leadStats = [
            'total' => (clone $leadBase)->count(),
            'new30' => (clone $leadBase)->where('created_at', '>=', $now->copy()->subDays(30))->count(),
            'assigned' => (clone $leadBase)->whereNotNull('user_id')->count(),
        ];

        $leadsByStatus = (clone $leadBase)
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->orderByDesc('total')
            ->get();

        $leadMonthlyGrowth = (clone $leadBase)
            ->select(
                DB::raw("TO_CHAR(created_at, 'YYYY-MM') as sort_key"),
                DB::raw("TO_CHAR(created_at, 'Mon YYYY') as label"),
                DB::raw('COUNT(*) as total')
            )
            ->where('created_at', '>=', $now->copy()->subMonths(5)->startOfMonth())
            ->groupBy('sort_key', 'label')
            ->orderBy('sort_key')
            ->get();

        $recentLeads = (clone $leadBase)
            ->orderByDesc('created_at')
            ->limit(5)
            ->get(['first_name', 'last_name', 'status', 'created_at']);

        return view('crm.clients.insights', [
            'section' => $section,
            'clientStats' => $clientStats,
            'clientStatusBreakdown' => $clientStatusBreakdown,
            'clientMonthlyGrowth' => $clientMonthlyGrowth,
            'recentClients' => $recentClients,
            'matterStats' => $matterStats,
            'mattersByAgent' => $mattersByAgent,
            'recentMatters' => $recentMatters,
            'leadStats' => $leadStats,
            'leadsByStatus' => $leadsByStatus,
            'leadMonthlyGrowth' => $leadMonthlyGrowth,
            'recentLeads' => $recentLeads,
        ]);
    }

    public function clientsemaillist(Request $request)
    {
        // Check authorization using trait
        if ($this->hasClientListModuleAccess()) {
            $sortField = $request->get('sort', 'id');
            $sortDirection = $request->get('direction', 'desc');

            $query = Admin::where('is_archived', '=', '0')
                ->where('type', '=', 'client')
                ->whereNotNull('email')
                ->where('email', '!=', '')
                ->whereNull('is_deleted');
            StaffClientVisibility::restrictAdminEloquentQuery($query);
            $query->orderBy($sortField, $sortDirection);

            $totalData = $query->count();

            if ($request->has('client_id')) {
                $client_id = $request->input('client_id');
                if(trim($client_id) != '') {
                    $query->where('client_id', '=', $client_id);
                }
            }

            if ($request->has('name')) {
                $name = trim($request->input('name'));
                if ($name != '') {
                    CrmListingTextSearch::applyToAdminsTableQuery($query, $name);
                }
            }

            if ($request->has('email')) {
                $email = $request->input('email');
                if(trim($email) != '') {
                    $query->where('email', 'LIKE', '%' . $email . '%');
                }
            }

            $lists = $query->paginate(20);
        } else {
            $query = Admin::where('id', '=', '')->whereIn('type', ['client', 'lead'])->whereNull('is_deleted');
            $lists = $query->sortable(['id' => 'desc'])->paginate(20);
            $totalData = 0;
        }
        
        return view('crm.clients.clientsemaillist', compact(['lists', 'totalData']));
    }

    public function archived(Request $request)
	{
		$query 		= Admin::where('is_archived', '=', '1')->whereIn('type', ['client', 'lead']);
        StaffClientVisibility::restrictAdminEloquentQuery($query);
        $totalData 	= $query->count();

        $allowedPerPage = [10, 20, 50, 100, 200];
        $perPage = (int) $request->get('per_page', 20);
        if (! in_array($perPage, $allowedPerPage, true)) {
            $perPage = 20;
        }
        // Infinite scroll listings always load in batches of 20.
        $perPage = 20;

        $lists = $query->sortable(['id' => 'desc'])
            ->paginate($perPage)
            ->appends($request->except('page'));

        return view('crm.archived.index', compact('lists', 'totalData', 'perPage'));
    }

    /**
     * Archive a client
     * Sets is_archived = 1, archived_by = current user, archived_on = now
     *
     * @param Request $request
     * @param string $id Encoded client ID
     * @return \Illuminate\Http\RedirectResponse
     */
    public function archive(Request $request, $id)
    {
        try {
            // Decode the client ID
            $decodedId = convert_uudecode(base64_decode($id));
            
            if (!is_numeric($decodedId)) {
                return redirect()->route('clients.index')
                    ->with('error', 'Invalid client ID.');
            }
            
            // Find the client
            $client = Admin::where('id', $decodedId)
                ->whereIn('type', ['client', 'lead'])
                ->first();
            
            if (!$client) {
                return redirect()->route('clients.index')
                    ->with('error', 'Client not found.');
            }

            if (! StaffClientVisibility::canAccessClientOrLead((int) $decodedId, Auth::user())) {
                return redirect()->route('clients.index')
                    ->with('error', config('constants.unauthorized'));
            }
            
            // Check if already archived
            if ($client->is_archived == 1) {
                return redirect()->route('clients.index')
                    ->with('info', 'Client is already archived.');
            }
            
            // Archive the client
            $client->is_archived = 1;
            $client->archived_by = Auth::id();
            $client->archived_on = now();
            $client->save();
            
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Client has been archived successfully.',
                    'client_id' => (int) $decodedId,
                ]);
            }

            return redirect()->route('clients.index')
                ->with('success', 'Client has been archived successfully.');
                
        } catch (\Exception $e) {
            Log::error('Error archiving client: ' . $e->getMessage());

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'An error occurred while archiving the client. Please try again.',
                ], 500);
            }

            return redirect()->route('clients.index')
                ->with('error', 'An error occurred while archiving the client. Please try again.');
        }
    }

    /**
     * Unarchive a client
     * Sets is_archived = 0 for the specified client
     *
     * @param Request $request
     * @param int $id Client ID
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\Http\JsonResponse
     */
    public function unarchive(Request $request, $id)
    {
        try {
            // Find the client (including archived ones)
            $client = Admin::where('id', $id)
                ->whereIn('type', ['client', 'lead'])
                ->first();
            
            if (!$client) {
                $message = 'Client not found.';
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json(['status' => 0, 'message' => $message], 404);
                }
                return redirect()->route('clients.archived')
                    ->with('error', $message);
            }

            if (! StaffClientVisibility::canAccessClientOrLead((int) $id, Auth::user())) {
                $message = config('constants.unauthorized');
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json(['status' => 0, 'message' => $message], 403);
                }
                return redirect()->route('clients.archived')
                    ->with('error', $message);
            }
            
            // Check if already unarchived
            if ($client->is_archived == 0) {
                $message = 'Client is already unarchived.';
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json(['status' => 0, 'message' => $message], 200);
                }
                return redirect()->route('clients.archived')
                    ->with('info', $message);
            }
            
            // Unarchive the client
            $client->is_archived = 0;
            $client->save();
            
            $message = 'Client has been unarchived successfully.';
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['status' => 1, 'message' => $message], 200);
            }
            
            return redirect()->route('clients.archived')
                ->with('success', $message);
                
        } catch (\Exception $e) {
            Log::error('Error unarchiving client: ' . $e->getMessage());
            $message = 'An error occurred while unarchiving the client. Please try again.';
            
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['status' => 0, 'message' => $message], 500);
            }
            
            return redirect()->route('clients.archived')
                ->with('error', $message);
        }
    }

	// REMOVED - prospects method
	// public function prospects(Request $request)
	// {
    //     return view('crm.prospects.index');
    // }

    // NOTE: Client creation is done via lead conversion, not direct creation
    // The create() method has been removed as clients are created by converting leads
    // See: LeadConversionController for lead-to-client conversion

    public function store(Request $request)
    {   //dd($request->all());
        $requestData = $request->all();
        
        try {
            // Validate the request data
            $validated = $request->validate([
                'first_name' => 'required|string|max:255',
                'last_name' => 'nullable|string|max:255',
                'dob' => [
                    'nullable',
                    'regex:/^\d{2}\/\d{2}\/\d{4}$/',
                    function ($attribute, $value, $fail) {
                        if (empty($value)) return;
                        try {
                            $date = \Carbon\Carbon::createFromFormat('d/m/Y', $value);
                            if ($date->isFuture()) {
                                $fail('The date of birth cannot be a future date.');
                            }
                        } catch (\Exception $e) {
                            // Format validation handles invalid dates
                        }
                    }
                ],
                'dob_verified' => 'nullable|in:1',
                'dob_verify_document' => 'nullable|string|max:255',
                'age' => 'nullable|string',
                'gender' => 'nullable|in:Male,Female,Other',
                'marital_status' => 'nullable|in:Never Married,Engaged,Married,De Facto,Separated,Divorced,Widowed',

                'phone_verified' => 'nullable|in:1',
                'contact_type_hidden.*' => 'nullable|in:Personal,Office,Work,Mobile,Business,Secondary,Father,Mother,Brother,Sister,Uncle,Aunt,Cousin,Others,Partner,Not In Use',
                'country_code.*' => 'nullable|string|max:10',
                'phone.*' => 'nullable|string|max:20',
                'email_type_hidden.*' => 'nullable|in:Personal,Work,Business,Secondary,Additional,Sister,Brother,Father,Mother,Uncle,Auntie',
                'email.*' => 'nullable|email|max:255',
                'is_current_address' => 'nullable|in:1',
                'address.*' => 'nullable|string|max:1000',
                'zip.*' => 'nullable|string|max:20',
                'address_start_date.*' => [
                    'nullable',
                    'regex:/^\d{2}\/\d{2}\/\d{4}$/',
                    function ($attribute, $value, $fail) {
                        if (empty($value)) return;
                        try {
                            $date = \Carbon\Carbon::createFromFormat('d/m/Y', $value);
                            if ($date->isFuture()) {
                                $fail('The address start date cannot be a future date.');
                            }
                        } catch (\Exception $e) {}
                    }
                ],
                'address_end_date.*' => [
                    'nullable',
                    'regex:/^\d{2}\/\d{2}\/\d{4}$/',
                    function ($attribute, $value, $fail) {
                        if (empty($value)) return;
                        try {
                            $date = \Carbon\Carbon::createFromFormat('d/m/Y', $value);
                            if ($date->isFuture()) {
                                $fail('The address end date cannot be a future date.');
                            }
                        } catch (\Exception $e) {}
                    }
                ],
                'source' => 'nullable|in:SubAgent,Others',
                'type' => 'required|in:lead,client',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return redirect()->back()
                ->withErrors($e->validator)
                ->withInput();
        }

        // Custom validation: Check if at least one unique email is provided
        if (empty($validated['email']) || !array_filter($validated['email'])) {
            return redirect()->back()
                ->withErrors(['email' => 'At least one email address is required.'])
                ->withInput();
        }

        // Check if at least one email is unique (not already in database)
        $hasUniqueEmail = false;
        foreach ($validated['email'] as $email) {
            if (!empty($email) && !Admin::where('email', $email)->exists()) {
                $hasUniqueEmail = true;
                break;
            }
        }
        
        if (!$hasUniqueEmail) {
            return redirect()->back()
                ->withErrors(['email' => 'At least one unique email address is required.'])
                ->withInput();
        }

        // Custom validation: Check if at least one phone is provided
        if (empty($validated['phone']) || !array_filter($validated['phone'])) {
            return redirect()->back()
                ->withErrors(['phone' => 'At least one phone number is required.'])
                ->withInput();
        }

        // Check if at least one phone is unique (not already in database)
        $hasUniquePhone = false;
        foreach ($validated['phone'] as $index => $phone) {
            if (!empty($phone)) {
                $countryCode = $validated['country_code'][$index] ?? '';
                $fullPhone = $countryCode . $phone;
                if (!Admin::where('phone', $fullPhone)->exists()) {
                    $hasUniquePhone = true;
                    break;
                }
            }
        }
        
        if (!$hasUniquePhone) {
            return redirect()->back()
                ->withErrors(['phone' => 'At least one unique phone number is required.'])
                ->withInput();
        }

        // Check for duplicate Personal phone types
        if (!empty($validated['contact_type_hidden'])) {
            $personalPhoneCount = array_count_values($validated['contact_type_hidden'])['Personal'] ?? 0;
            if ($personalPhoneCount > 1) {
                return redirect()->back()->withErrors(['phone' => 'Only one phone number can be marked as Personal.'])->withInput();
            }
        }

        // Check for duplicate Personal email types
        if (!empty($validated['email_type_hidden'])) {
            $personalEmailCount = array_count_values($validated['email_type_hidden'])['Personal'] ?? 0;
            
        // Custom validation: DOB Verify Document is required when DOB is verified
        if (isset($validated['dob_verified']) && $validated['dob_verified'] === '1' && empty($requestData['dob_verify_document'])) {
            return redirect()->back()
                ->withErrors(['dob_verify_document' => 'DOB Verify Document is required when DOB is verified.'])
                ->withInput();
        }
            if ($personalEmailCount > 1) {
                return redirect()->back()->withErrors(['email' => 'Only one email address can be marked as Personal.'])->withInput();
            }
        }

        // Get the last email and email type
        $lastEmail = null;
        $lastEmailType = null;
        if (!empty($validated['email_type_hidden']) && !empty($validated['email'])) {
            $emailCount = count($validated['email']);
            for ($i = $emailCount - 1; $i >= 0; $i--) {
                if (!empty($validated['email'][$i])) {
                    $lastEmail = $validated['email'][$i];
                    $lastEmailType = $validated['email_type_hidden'][$i];
                    break;
                }
            }
        }

        // Get the last contact type and phone number
        $lastContactType = null;
        $lastPhone = null;
        $lastCountryCode = null;
        if (!empty($validated['contact_type_hidden']) && !empty($validated['phone'])) {
            $phoneCount = count($validated['phone']);
            for ($i = $phoneCount - 1; $i >= 0; $i--) {
                if (!empty($validated['phone'][$i])) {
                    $lastContactType = $validated['contact_type_hidden'][$i];
                    $lastCountryCode = $validated['country_code'][$i] ?? '';
                    $lastPhone = $validated['phone'][$i];
                    break;
                }
            }
        }

        // Handle special cases for duplicate email and phone
        $timestamp = time();
        $modifiedEmail = $lastEmail;
        $modifiedPhone = $lastPhone;
        $emailModified = false;
        $phoneModified = false;

                        // Check for duplicate email and handle special case
                if ($lastEmail) {
                    if (Admin::where('email', $lastEmail)->exists()) {
                        // Special case: allow demo@gmail.com to be duplicated with timestamp
                        if ($lastEmail === 'demo@gmail.com') {
                            // Add timestamp to local part (before @ symbol)
                            $emailParts = explode('@', $lastEmail);
                            $localPart = $emailParts[0];
                            $domainPart = $emailParts[1];
                            $modifiedEmail = $localPart . '_' . $timestamp . '@' . $domainPart;
                            $emailModified = true;
                        } else {
                            return redirect()->back()->withErrors(['email' => 'The provided email is already in use.'])->withInput();
                        }
                    }
                }

        // Check for duplicate phone and handle special case
        if ($lastPhone) {
            if (Admin::where('phone', $lastPhone)->exists()) {
                // Special case: allow 4444444444 to be duplicated with timestamp
                if ($lastPhone === '4444444444') {
                    $modifiedPhone = $lastPhone . '_' . $timestamp;
                    $phoneModified = true;
                } else {
                    return redirect()->back()->withErrors(['phone' => 'The provided phone number is already in use.'])->withInput();
                }
            }
        }

        // Start a database transaction
        DB::beginTransaction();

        try {
            // Generate client_counter and client_id using centralized service
            // This prevents race conditions and duplicate references
            $referenceService = app(ClientReferenceService::class);
            $reference = $referenceService->generateClientReference($validated['first_name']);
            $client_id = $reference['client_id'];
            $client_current_counter = $reference['client_counter'];

            // Create the main client/lead record in the admins table
            // Use Lead model if type is 'lead', otherwise use Admin model for clients
            $client = ($validated['type'] === 'lead') ? new \App\Models\Lead() : new Admin();
            $client->first_name = $validated['first_name'];
            $client->last_name = $validated['last_name'] ?? null;
            $client->dob = $validated['dob'] ? date('Y-m-d', strtotime(str_replace('/', '-', $validated['dob']))) : null;

            $currentDateTime = \Carbon\Carbon::now();
            $currentUserId = Auth::user()->id;

            // DOB verification
            if (isset($validated['dob_verified']) && $validated['dob_verified'] === '1') {
                $client->dob_verified_date = $currentDateTime;
                $client->dob_verified_by = $currentUserId;
                
                // Recalculate age when DOB is verified (ensures age is current)
                if ($client->dob && $client->dob !== null) {
                    try {
                        $dobDate = \Carbon\Carbon::parse($client->dob);
                        $client->age = $dobDate->diff(\Carbon\Carbon::now())->format('%y years %m months');
                    } catch (\Exception $e) {
                        // If calculation fails, use provided age or keep existing
                        $client->age = $validated['age'] ?? null;
                    }
                } else {
                    $client->age = $validated['age'] ?? null;
                }
            } else {
                $client->dob_verified_date = null;
                $client->dob_verified_by = null;
                $client->age = $validated['age'] ?? null;
            }
            $client->gender = $validated['gender'] ?? null;
            $client->marital_status = $validated['marital_status'] ?? null;
            $client->client_counter = $client_current_counter;
            $client->client_id = $client_id;
            $client->email = $modifiedEmail;
            $client->email_type = $lastEmailType ?? null;


            $client->country_code = $lastCountryCode ?? null;
            $client->contact_type = $lastContactType ?? null;
            $client->phone = $modifiedPhone;

            if (isset($validated['phone_verified']) && $validated['phone_verified'] === '1') {
                $client->phone_verified_date = $currentDateTime;
                $client->phone_verified_by = $currentUserId;
            } else {
                $client->phone_verified_date = null;
                $client->phone_verified_by = null;
            }

            $client->source = $validated['source'] ?? null;
            $client->type = $validated['type'];
            // Staff id for lead list visibility (restrictLeadListQuery) and assignment; same for clients
            $client->user_id = $currentUserId;

            $client->dob_verify_document = $requestData['dob_verify_document'] ?? null;

            // Ensure password is set to satisfy PostgreSQL NOT NULL constraint on admins table
            if (empty($client->password)) {
                $client->password = Hash::make('CLIENT_PLACEHOLDER_' . Str::random(16));
            }

            $client->created_at = now();
            $client->updated_at = now();

            $client->save();

            // Save phone numbers
            if (!empty($validated['contact_type_hidden']) && !empty($validated['phone'])) {
                foreach ($validated['contact_type_hidden'] as $index => $contact_type) {
                    if (!empty($validated['phone'][$index])) {
                        $phoneToSave = $validated['phone'][$index];
                        
                        // If this is the last phone and it was modified, use the modified version
                        if ($index === array_key_last($validated['phone']) && $phoneModified) {
                            $phoneToSave = $modifiedPhone;
                        }
                        
                        ClientContact::create([
                            'client_id' => $client->id,
                            'admin_id' => Auth::user()->id,
                            'contact_type' => $contact_type,
                            'country_code' => $validated['country_code'][$index] ?? null,
                            'phone' => $phoneToSave,
                            'is_verified' => false,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }
            }

            // Save email addresses
            if (!empty($validated['email_type_hidden']) && !empty($validated['email'])) {
                foreach ($validated['email_type_hidden'] as $index => $email_type) {
                    if (!empty($validated['email'][$index])) {
                        $emailToSave = $validated['email'][$index];
                        
                        // If this is the last email and it was modified, use the modified version
                        if ($index === array_key_last($validated['email']) && $emailModified) {
                            $emailToSave = $modifiedEmail;
                        }
                        
                        ClientEmail::create([
                            'client_id' => $client->id,
                            'admin_id' => Auth::user()->id,
                            'email_type' => $email_type,
                            'email' => $emailToSave,
                            'is_verified' => false,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }
            }

            // Save addresses
            if (!empty($validated['address'])) {
                $count = count($validated['address']);
                if ($count > 0) {
                    $lastIndex = $count - 1;
                    $lastAddress = $validated['address'][$lastIndex];
                    $lastZip = $validated['zip'][$lastIndex];

                    if (!empty($lastAddress) || !empty($lastZip)) {
                        $client->address = $lastAddress;
                        $client->zip = $lastZip;
                        $client->save();
                    }

                    $isCurrentAddress = isset($validated['is_current_address']) && $validated['is_current_address'] === '1';
                    $reversedKeys = array_reverse(array_keys($validated['address']));
                    $lastIndexInLoop = count($reversedKeys) - 1;

                    foreach ($reversedKeys as $index => $key) {
                        $addr = $validated['address'][$key] ?? null;
                        $zip = $validated['zip'][$key] ?? null;
                        $start_date = $validated['address_start_date'][$key] ?? null;
                        $end_date = $validated['address_end_date'][$key] ?? null;

                        $formatted_start_date = null;
                        if (!empty($start_date)) {
                            try {
                                $date = \Carbon\Carbon::createFromFormat('d/m/Y', $start_date);
                                $formatted_start_date = $date->format('Y-m-d');
                            } catch (\Exception $e) {
                                throw new \Exception('Invalid Address Start Date format: ' . $start_date);
                            }
                        }

                        $formatted_end_date = null;
                        if (!empty($end_date)) {
                            try {
                                $date = \Carbon\Carbon::createFromFormat('d/m/Y', $end_date);
                                $formatted_end_date = $date->format('Y-m-d');
                            } catch (\Exception $e) {
                                throw new \Exception('Invalid Address End Date format: ' . $end_date);
                            }
                        }

                        if (!empty($addr) || !empty($zip)) {
                            $isCurrent = ($index === $lastIndexInLoop && $isCurrentAddress) ? 1 : 0;
                            ClientAddress::create([
                                'client_id' => $client->id,
                                'admin_id' => Auth::user()->id,
                                'address' => $addr,
                                'zip' => $zip,
                                'start_date' => $formatted_start_date,
                                'end_date' => $formatted_end_date,
                                'is_current' => $isCurrent,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        }
                    }
                }
            }

            // Commit the transaction
            DB::commit();

            // Redirect with success message
            if ($validated['type'] === 'lead') {
                return redirect()->route('leads.index')->with('success', 'Lead created successfully.');
            } else {
                return redirect()->route('clients.index')->with('success', 'Client created successfully.');
            }
        } catch (\Exception $e) {
            // Roll back the transaction on error
            DB::rollBack();

            // Log the error for debugging
            Log::error('Lead/Client creation failed: ' . $e->getMessage());

            // Redirect back with error message
            if ($validated['type'] === 'lead') {
                return redirect()->back()->withErrors(['error' => 'Failed to create lead. Please try again: ' . $e->getMessage()])->withInput();
            } else {
                return redirect()->back()->withErrors(['error' => 'Failed to create client. Please try again: ' . $e->getMessage()])->withInput();
            }
        }
    }

    // getNextCounter method moved to ClientHelpers trait

	/*public function downloadpdf(Request $request, $id = NULL){
	    $fetchd = \App\Models\Document::where('id',$id)->first();
	    $data = ['title' => 'Welcome to codeplaners.com','image' => $fetchd->myfile];
        $pdf = PDF::loadView('myPDF', $data);
        return $pdf->stream('codeplaners.pdf');
	}*/

	public function downloadpdf(Request $request, $id = NULL)
	{
		$fetchd = \App\Models\Document::where('id', $id)->first();
		if (!$fetchd || empty($fetchd->myfile)) {
			abort(404, 'Document not found.');
		}

		$admin = DB::table('admins')->select('id', 'client_id')->where('id', $fetchd->client_id)->first();
		if (!$admin) {
			abort(404, 'Client not found.');
		}

		// Verify staff access permissions
		$actor = Auth::guard('admin')->user() ?: Auth::user();
		if ($actor && ! StaffClientVisibility::canAccessClientOrLead((int) $fetchd->client_id, $actor)) {
			abort(403, 'Unauthorized access to this client document.');
		}

		$durable = app(CrmDurableStorage::class);
		$bytes = null;

		// 1. Try candidate keys from document metadata
		$candidateKeys = $durable->resolveCandidateKeysFromDocument($fetchd, $admin->client_id ?? null);
		foreach ($candidateKeys as $key) {
			$bytes = $durable->get($key, (string) $fetchd->myfile);
			if ($bytes !== null && $bytes !== '') {
				break;
			}
		}

		// 2. Try parsing myfile directly if candidate keys didn't yield bytes
		if (($bytes === null || $bytes === '') && !empty($fetchd->myfile)) {
			$parsedKey = $durable->parseStorageKeyFromMyfile((string) $fetchd->myfile);
			if ($parsedKey) {
				$bytes = $durable->get($parsedKey, (string) $fetchd->myfile);
			}
		}

		// 3. Fallback: check legacy local filesystem paths
		if (($bytes === null || $bytes === '') && !empty($fetchd->myfile)) {
			$localCandidate = public_path('img/documents/' . basename($fetchd->myfile));
			if (is_file($localCandidate)) {
				$bytes = @file_get_contents($localCandidate);
			}
		}

		if ($bytes === null || $bytes === '') {
			Log::warning('Document image content could not be retrieved for PDF export', [
				'document_id' => $id,
				'client_id'   => $admin->client_id ?? null,
				'myfile'      => $fetchd->myfile,
			]);
			abort(404, 'Document file could not be retrieved from storage.');
		}

		// Determine clean, professional filename
		$rawName = !empty($fetchd->file_name)
			? pathinfo($fetchd->file_name, PATHINFO_FILENAME)
			: 'Bansal_Lawyers_Document_' . $id;
		$slugName = Str::slug($rawName);
		$downloadName = ($slugName !== '' ? $slugName : 'Bansal_Lawyers_Document_' . $id) . '.pdf';

		// Detect mime type
		$detectedMime = null;
		if (function_exists('finfo_open')) {
			$finfo = finfo_open(FILEINFO_MIME_TYPE);
			if ($finfo) {
				$detectedMime = @finfo_buffer($finfo, $bytes);
			}
		}

		// If the source document is already a PDF, stream it directly
		if ($detectedMime === 'application/pdf' || strtolower((string) pathinfo($fetchd->file_name ?: $fetchd->myfile, PATHINFO_EXTENSION)) === 'pdf') {
			return response($bytes, 200, [
				'Content-Type'        => 'application/pdf',
				'Content-Disposition' => 'inline; filename="' . $downloadName . '"',
			]);
		}

		// Map image MIME type
		$mimeType = $detectedMime;
		if (empty($mimeType) || !str_starts_with($mimeType, 'image/')) {
			$ext = strtolower((string) pathinfo($fetchd->file_name ?: ($fetchd->myfile_key ?: $fetchd->myfile), PATHINFO_EXTENSION));
			$mimeMap = [
				'png'  => 'image/png',
				'jpg'  => 'image/jpeg',
				'jpeg' => 'image/jpeg',
				'gif'  => 'image/gif',
				'webp' => 'image/webp',
				'svg'  => 'image/svg+xml',
				'bmp'  => 'image/bmp',
			];
			$mimeType = $mimeMap[$ext] ?? 'image/jpeg';
		}

		try {
			$base64 = 'data:' . $mimeType . ';base64,' . base64_encode($bytes);

			/** @var \Barryvdh\DomPDF\PDF $pdf */
			$pdf = app('dompdf.wrapper');
			$pdf->setOptions([
				'isRemoteEnabled'      => true,
				'isHtml5ParserEnabled' => true,
				'defaultFont'          => 'sans-serif',
			]);
			$pdf = $pdf->loadView('myPDF', [
				'imageUrl' => $base64,
				'title'    => $rawName,
			]);

			return $pdf->stream($downloadName);
		} catch (\Throwable $e) {
			Log::error('DomPDF image-to-pdf conversion failed: ' . $e->getMessage(), [
				'document_id' => $id,
				'error'       => $e->getMessage(),
			]);
			abort(500, 'Unable to convert image to PDF. Please try downloading the original file.');
		}
	}

    public function edit($id = null)
    {
        $id = $id ?? request()->input('id') ?? request()->input('user_id') ?? request()->input('client_id');
        if (isset($id) && !empty($id)) {
            $decodedId = is_numeric($id) ? (int) $id : $this->decodeString($id);
            if ($decodedId !== false && !empty($decodedId)) {
                $id = $decodedId;
            }
            $actor = Auth::guard('admin')->user() ?: Auth::user();
            if (!$actor || ! StaffClientVisibility::canAccessClientOrLead((int) $id, $actor)) {
                return Redirect::to('/clients')->with('error', config('constants.unauthorized'));
            }
            $crmSubjectTypes = array_merge(['client'], Lead::LEAD_TYPE_VALUES);
            if (Admin::where('id', '=', $id)->whereIn('type', $crmSubjectTypes)->exists()) {
                $fetchedData = Admin::with('company.contactPerson')->find($id);
                
                // Route to appropriate edit page
                if ($fetchedData && $fetchedData->is_company) {
                    // Use service to get all data with optimized queries (prevents N+1)
                    $data = app(\App\Services\ClientEditService::class)->getClientEditData($id);
                    
                    // Use separate company edit page
                    return view('crm.clients.company_edit', $data);
                } else {
                    // Use service to get all data with optimized queries (prevents N+1)
                    $data = app(\App\Services\ClientEditService::class)->getClientEditData($id);
                    
                    return view('crm.clients.edit', $data);
                }
            } else {
                return Redirect::to('/clients')->with('error', 'Client does not exist.');
            }
        } else {
            return Redirect::to('/clients')->with('error', config('constants.unauthorized'));
        }
    }

    public function detail(Request $request, $id = NULL, $id1 = NULL, $tab = NULL)
    {

        if (isset($request->t)) {
            if (\App\Models\Notification::where('id', $request->t)->exists()) {
                $ovv = \App\Models\Notification::find($request->t);
                if ($ovv && (int) $ovv->receiver_id === (int) (Auth::id() ?? 0)) {
                    app(\App\Services\MatterReopenNotificationService::class)
                        ->tryMarkAsRead($ovv, (int) Auth::id());
                }
            }
        }

        if (isset($id) && !empty($id)) {
            $encodeId = $id;
            $id = $this->decodeString($id);

            // If $id1 holds a tab name rather than a matter reference (happens when the URL
            // only has two segments, e.g. /clients/detail/{client}/{tab}), move it to $tab
            // so that every downstream view receives a clean null $id1.
            $knownTabNames = [
                'personaldetails', 'companydetails', 'activityfeed', 'noteterm', 'personaldocuments', 'matterdocuments',
                'emails', 'client_portal', 'legalforms',
                // Shorter tab slugs / legacy bookmarks
                'overview', 'documents', 'clientaction',
                // Legacy removed tab slugs - keep as reserved so they are not treated as matter IDs
                'formgenerations', 'formgenerationsl',
                'workflow', 'checklists', 'account', 'notuseddocuments',
                'visadocuments', // legacy alias → matterdocuments
            ];
            if ($id1 && in_array(strtolower($id1), $knownTabNames)) {
                if (empty($tab)) {
                    $tab = $id1;
                }
                $id1 = null;
            }
            if ($tab !== null && strtolower((string) $tab) === 'visadocuments') {
                $tab = 'matterdocuments';
            }

            $targetRecord = Admin::query()
                ->where('id', (int) $id)
                ->whereIn('type', ['client', 'lead'])
                ->first(['id', 'type', 'first_name', 'last_name', 'client_id']);

            if (! $targetRecord) {
                return redirect()->route('clients.index')->with('error', 'Clients Not Exist');
            }

            if (! StaffClientVisibility::canAccessClientOrLead((int) $id, Auth::user())) {
                $displayName = trim((string) (($targetRecord->first_name ?? '') . ' ' . ($targetRecord->last_name ?? '')));
                if ($displayName === '') {
                    $displayName = (string) ($targetRecord->client_id ?? ('#' . (int) $id));
                }

                $recordType = (string) ($targetRecord->type ?? 'client');
                $accessUi = StaffClientVisibility::crossAccessUiFlags(Auth::user());
                $canRequestAccess = ($accessUi['show_quick'] ?? false) || ($accessUi['show_supervisor'] ?? false);

                return view('crm.access.detail-gate', [
                    'displayName' => $displayName,
                    'recordType' => $recordType,
                    'canRequestAccess' => $canRequestAccess,
                    'accessModalPayload' => [
                        'id' => $encodeId . '/Client',
                        'cid' => (int) $id,
                        'name' => $displayName,
                        'record_type' => $recordType,
                        // Return user to the exact URL they opened (including query string).
                        'redirect_to' => $request->fullUrl(),
                    ],
                ]);
            }

            // Set default tab if not provided
            $detailService = app(ClientDetailService::class);
            $resolved = $detailService->resolveActiveTab($tab, $id1, (int) $id);
            $activeTab = $resolved['activeTab'];
            $id1 = $resolved['matterRef'];

            if ($id1 && \App\Support\MatterScopedAccess::isEnabled()) {
                if (! \App\Support\MatterScopedAccess::canAccessMatterByReference((int) $id, (string) $id1, Auth::user())) {
                    $displayName = trim((string) (($targetRecord->first_name ?? '') . ' ' . ($targetRecord->last_name ?? '')));
                    if ($displayName === '') {
                        $displayName = (string) ($targetRecord->client_id ?? ('#' . (int) $id));
                    }

                    $matterRow = ClientMatter::query()
                        ->where('client_id', (int) $id)
                        ->where('client_unique_matter_no', (string) $id1)
                        ->first(['id', 'client_unique_matter_no']);

                    $matterDayPending = false;
                    if ($matterRow && Auth::user() instanceof Staff) {
                        $pendingQuery = \App\Models\ClientAccessGrant::query()
                            ->where('staff_id', (int) Auth::id())
                            ->where('grant_type', \App\Support\MatterScopedAccess::GRANT_TYPE_MATTER_TEMP)
                            ->where('status', 'pending');
                        \App\Support\MatterScopedAccess::applyMatterGrantNoteFilter($pendingQuery, (int) $matterRow->id);
                        $matterDayPending = $pendingQuery->exists();
                    }

                    return view('crm.access.detail-gate', [
                        'displayName' => $displayName . ' — ' . $id1,
                        'recordType' => (string) ($targetRecord->type ?? 'client'),
                        'canRequestAccess' => false,
                        'accessModalPayload' => null,
                        'gateMessage' => 'Request Access and you will be granted one day access.',
                        'canRequestMatterDay' => $matterRow !== null,
                        'matterDayPending' => $matterDayPending,
                        'matterDayRequest' => $matterRow ? [
                            'client_matter_id' => (int) $matterRow->id,
                            'reasons' => config('crm_access.quick_reason_options', []),
                            'url' => route('crm.access.matter-day'),
                        ] : null,
                    ]);
                }
            }

            if (Admin::where('id', '=', $id)->whereIn('type', ['client', 'lead'])->exists()) {
                $fetchedData = $detailService->loadClientRecord((int) $id);

                if (! $fetchedData) {
                    return redirect()->route('clients.index')->with('error', 'Clients Not Exist');
                }

                $payload = $detailService->buildViewPayload((int) $id, $id1, $activeTab, $fetchedData);
                extract($payload);

                $matterNav = $detailService->resolveMatterNavContext((int) $id, $id1, $fetchedData);
                extract($matterNav);

                // Get current admin user data for SMS templates
                $currentAdmin = Auth::user();
                $staffName = $currentAdmin->first_name . ' ' . $currentAdmin->last_name;
                $matterNumber = $id1 ?? '';
                $officePhone = $currentAdmin->phone ?? '';
                $officeCountryCode = '+61';
                $notPickedCallSmsDefault = $this->notPickedCallSmsDefaultForClient($fetchedData);

                $showGoogleReviewReminderModal = $this->shouldShowGoogleReviewReminderModal($fetchedData);

                $accessFlags = app(ClientDetailService::class)->resolveDetailAccessFlags(
                    (int) $id,
                    ! empty($activeClientMatterId) ? (int) $activeClientMatterId : null,
                    $id1 ?? null,
                    Auth::user()
                );
                $canAccessEmails = $accessFlags['canAccessEmails'];
                $canWriteClientNotes = $accessFlags['canWriteClientNotes'];

                if (! $canAccessEmails && strtolower((string) $activeTab) === 'emails') {
                    $activeTab = 'personaldetails';
                }

                return view('crm.clients.detail', compact(
                    'fetchedData',
                    'encodeId', 'id1', 'activeTab',
                    'staffName', 'matterNumber', 'officePhone', 'officeCountryCode',
                    'notPickedCallSmsDefault',
                    'assignableStaff', 'leadStageLabels', 'showGoogleReviewReminderModal',
                    'matterFormForLead', '__crmEditLeadType',
                    'selectedClientMatter', 'isClosedMatterView',
                    'conflictParties', 'latestConflictCheck', 'conflictCheckHistory',
                    'activeClientMatterId', 'conflictCheckStaleness', 'partiesUpdatedAt',
                    'accountTabData', 'clientAddresses', 'clientContacts', 'emails',
                    'matter_cnt', 'crmDetailNavIsLead', 'crmShowMatterDocsForConvertedLead',
                    'hideMatterDocumentsForBankMatter', 'showMatterDocumentsTab', 'showMatterBundleTabs',
                    'isMatterIdInUrl',
                    'canAccessEmails',
                    'canWriteClientNotes'
                ));
            } else {
                return redirect()->route('clients.index')->with('error', 'Clients Not Exist');
            }
        } else {
            return redirect()->route('clients.index')->with('error', config('constants.unauthorized'));
        }
    }

    public function accountTabHtml(Request $request, $client_id)
    {
        $id = $this->decodeString($client_id);
        if (! $id) {
            abort(404);
        }

        $this->ensureCrmRecordAccess((int) $id);

        $fetchedData = Admin::query()
            ->where('id', (int) $id)
            ->whereIn('type', ['client', 'lead'])
            ->first();

        if (! $fetchedData) {
            abort(404);
        }

        $matterId = $request->query('client_matter_id');
        $matterId = ($matterId !== null && $matterId !== '') ? (int) $matterId : null;

        $accountIsLead = (($fetchedData->type ?? null) === 1)
            || in_array(strtolower(trim((string) ($fetchedData->type ?? ''))), ['lead', 'l', '1'], true);
        // Lead billing stays unscoped to a matter; converted clients keep prior lead (null-matter) rows accessible.
        $matterForAccount = $accountIsLead ? null : $matterId;
        $accountTabData = app(ClientAccountTabService::class)->build(
            (int) $id,
            $matterForAccount,
            includeLeadPreMatter: ! $accountIsLead,
            autoResolveMatter: ! $accountIsLead
        );
        $accountTabData['loaded'] = true;
        $activeClientMatterId = $matterForAccount;

        return view('crm.clients.tabs.account_content', compact(
            'accountTabData',
            'fetchedData',
            'activeClientMatterId'
        ));
    }

    public function detailTabHtml(Request $request, $client_id, $tab)
    {
        $id = $this->decodeString($client_id);
        if (! $id) {
            abort(404);
        }

        $this->ensureCrmRecordAccess((int) $id);

        $tabService = app(ClientDetailTabHtmlService::class);
        $slug = strtolower((string) $tab);
        if (! $tabService->isSupportedTab($slug)) {
            abort(404);
        }

        $fetchedData = app(ClientDetailService::class)->loadClientRecord((int) $id);
        if (! $fetchedData) {
            abort(404);
        }

        $matterRef = $request->query('matter_ref');
        $matterRef = ($matterRef !== null && $matterRef !== '') ? (string) $matterRef : null;
        if ($matterRef === null) {
            $alt = $request->query('client_matter_id');
            if ($alt !== null && $alt !== '') {
                $matterRow = ClientMatter::query()
                    ->where('client_id', (int) $id)
                    ->where('id', (int) $alt)
                    ->value('client_unique_matter_no');
                if ($matterRow) {
                    $matterRef = (string) $matterRow;
                }
            }
        }

        if ($matterRef && \App\Support\MatterScopedAccess::isEnabled()) {
            if (! \App\Support\MatterScopedAccess::canAccessMatterByReference((int) $id, $matterRef, Auth::user())) {
                abort(403, 'You do not have access to this matter.');
            }
        }

        return response(
            $tabService->render((int) $id, (string) $client_id, $slug, $matterRef, $fetchedData)
        )->header('Content-Type', 'text/html; charset=UTF-8');
    }

    protected function googleReviewCrmTemplateExists(): bool
    {
        if ($this->googleReviewCrmTemplateExistsCache !== null) {
            return $this->googleReviewCrmTemplateExistsCache;
        }

        $this->googleReviewCrmTemplateExistsCache = EmailTemplate::crm()
            ->where(function ($q) {
                $q->where('alias', 'google_review')
                    ->orWhere('name', 'like', '%Google Review%');
            })
            ->exists();

        return $this->googleReviewCrmTemplateExistsCache;
    }

    /**
     * Roles in config `crm.google_review_reminder_exclude_role_ids` must not see
     * the reminder modal or change reminder state via API (Calling, Accounts, etc.).
     */
    protected function currentStaffIsExcludedFromGoogleReviewReminder(): bool
    {
        $user = Auth::user();
        if (! $user) {
            return false;
        }

        $roleId = (int) ($user->role ?? 0);
        $excluded = config('crm.google_review_reminder_exclude_role_ids', [14, 15]);

        return $roleId > 0 && in_array($roleId, $excluded, true);
    }

    protected function shouldShowGoogleReviewReminderModal(Admin $record): bool
    {
        if ($this->currentStaffIsExcludedFromGoogleReviewReminder()) {
            return false;
        }

        if ($record->is_company) {
            return false;
        }
        if ((int) ($record->is_archived ?? 0) === 1) {
            return false;
        }
        if (! in_array($record->type, ['client', 'lead'], true)) {
            return false;
        }
        if (trim((string) $record->email) === '') {
            return false;
        }

        $status = strtolower(trim((string) ($record->google_review_reminder_status ?? '')));
        if (in_array($status, [
            Admin::GOOGLE_REVIEW_REMINDER_NOT_INTERESTED,
            Admin::GOOGLE_REVIEW_REMINDER_REVIEW_RECEIVED,
        ], true)) {
            return false;
        }

        $until = $record->google_review_reminder_snooze_until;
        if ($until && $until->isFuture()) {
            return false;
        }

        if (! $this->googleReviewCrmTemplateExists()) {
            return false;
        }

        return true;
    }

    public function updateGoogleReviewReminder(Request $request)
    {
        if ($this->currentStaffIsExcludedFromGoogleReviewReminder()) {
            return response()->json(['ok' => false, 'message' => 'Forbidden'], 403);
        }

        $validated = $request->validate([
            'client_id' => 'required|integer|min:1',
            'action' => 'required|in:snooze,snooze_one_day,not_interested,review_received',
        ]);

        $admin = Admin::query()
            ->where('id', $validated['client_id'])
            ->whereIn('type', ['client', 'lead'])
            ->first();

        if (! $admin || $admin->is_company) {
            return response()->json(['ok' => false, 'message' => 'Record not found'], 404);
        }

        if ((int) ($admin->is_archived ?? 0) === 1) {
            return response()->json(['ok' => false, 'message' => 'Record not found'], 404);
        }

        if (! StaffClientVisibility::canAccessClientOrLead((int) $admin->id, Auth::user())) {
            return response()->json(['ok' => false, 'message' => 'Unauthorized'], 403);
        }

        switch ($validated['action']) {
            case 'snooze':
                $admin->google_review_reminder_snooze_until = Carbon::now()->addWeek();
                break;
            case 'snooze_one_day':
                $admin->google_review_reminder_snooze_until = Carbon::now()->addDay();
                break;
            case 'not_interested':
                $admin->google_review_reminder_status = Admin::GOOGLE_REVIEW_REMINDER_NOT_INTERESTED;
                $admin->google_review_reminder_snooze_until = null;
                break;
            case 'review_received':
                $admin->google_review_reminder_status = Admin::GOOGLE_REVIEW_REMINDER_REVIEW_RECEIVED;
                $admin->google_review_reminder_snooze_until = null;
                break;
        }

        $admin->save();

        return response()->json(['ok' => true]);
    }

    /**
     * Send SMS with Google review link from the client/lead detail reminder modal.
     * Looks up the active SMS template by title "Google_review_link" (case-insensitive),
     * falling back to the legacy title "Google review link". No env/config involvement.
     * Available template variables: {first_name}, {last_name}.
     */
    public function sendGoogleReviewReminderSms(Request $request)
    {
        if ($this->currentStaffIsExcludedFromGoogleReviewReminder()) {
            return response()->json(['ok' => false, 'message' => 'Forbidden'], 403);
        }

        $validated = $request->validate([
            'client_id' => 'required|integer|min:1',
        ]);

        $admin = Admin::query()
            ->where('id', $validated['client_id'])
            ->whereIn('type', ['client', 'lead'])
            ->first();

        if (! $admin || $admin->is_company) {
            return response()->json(['ok' => false, 'message' => 'Record not found'], 404);
        }

        if ((int) ($admin->is_archived ?? 0) === 1) {
            return response()->json(['ok' => false, 'message' => 'Record not found'], 404);
        }

        if (! StaffClientVisibility::canAccessClientOrLead((int) $admin->id, Auth::user())) {
            return response()->json(['ok' => false, 'message' => 'Unauthorized'], 403);
        }

        $rawPhone = trim((string) ($admin->country_code ?? '')).trim((string) ($admin->phone ?? ''));
        if ($rawPhone === '') {
            return response()->json(['ok' => false, 'message' => 'No phone number on file for this contact'], 422);
        }

        $rawFirst = trim((string) ($admin->first_name ?? ''));
        $firstDisplay = $rawFirst !== ''
            ? mb_convert_case(mb_strtolower($rawFirst), MB_CASE_TITLE, 'UTF-8')
            : 'there';

        $variables = [
            'first_name' => $firstDisplay,
            'last_name'  => trim((string) ($admin->last_name ?? '')),
        ];

        $template = null;
        foreach (['Google_review_link', 'Google review link'] as $tryTitle) {
            $found = SmsTemplate::active()
                ->whereRaw('lower(title) = ?', [mb_strtolower($tryTitle)])
                ->orderBy('id')
                ->first();
            if ($found) {
                $template = $found;
                break;
            }
        }

        if (! $template) {
            return response()->json([
                'ok'      => false,
                'message' => 'Google review SMS template not found. Please ensure an active SMS template titled "Google_review_link" exists in the Admin Console.',
            ], 422);
        }

        $result = $this->smsManager->sendFromTemplate(
            $rawPhone,
            (int) $template->id,
            $variables,
            ['client_id' => (int) $admin->id]
        );

        if ($result['success'] ?? false) {
            return response()->json([
                'ok' => true,
                'message' => 'Review link sent by SMS',
            ]);
        }

        return response()->json([
            'ok' => false,
            'message' => $result['message'] ?? $result['error'] ?? 'Failed to send SMS',
        ], 422);
    }

    //Update session to be complete
    public function updatesessioncompleted(Request $request,CheckinLog $checkinLog)
    {
        $data = $request->all(); //dd($data['client_id']);
        $sessionExist = CheckinLog::where('client_id', $data['client_id'])
        ->where('status', 2)
        ->update(['status' => 1]);
        if($sessionExist){
            $response['status'] 	= 	true;
            $response['message']	=	'Session completed successfully';
        } else {
            $response['status'] 	= 	false;
            $response['message']	=	'Please try again';
        }
        echo json_encode($response);
    }

	public function getrecipients(Request $request){
		$squery = $request->q;
		if($squery != ''){
				$d = '';
			 $squeryLower = strtolower($squery);
			 $clients = \App\Models\Admin::with('company')
       ->where('is_archived', '=', 0)
       ->whereIn('type', ['client', 'lead'])
       ->where(
           function($query) use ($squeryLower) {
             return $query
                    ->whereRaw('LOWER(email) LIKE ?', ['%'.$squeryLower.'%'])
                    ->orWhereRaw('LOWER(first_name) LIKE ?', ['%'.$squeryLower.'%'])
                    ->orWhereRaw('LOWER(last_name) LIKE ?', ['%'.$squeryLower.'%'])
                    ->orWhereRaw('LOWER(client_id) LIKE ?', ['%'.$squeryLower.'%'])
                    ->orWhereRaw('LOWER(phone) LIKE ?', ['%'.$squeryLower.'%'])
                    ->orWhereRaw("LOWER(COALESCE(first_name, '') || ' ' || COALESCE(last_name, '')) LIKE ?", ['%'.$squeryLower.'%'])
                    ->orWhereHas('company', function($q) use ($squeryLower) {
                        $q->whereRaw('LOWER(company_name) LIKE ?', ['%'.$squeryLower.'%']);
                    });
            });
            StaffClientVisibility::restrictAdminEloquentQuery($clients);
            $clients = $clients->get();

            /* $leads = \App\Models\Lead::where('converted', '=', 0)
			->where(
			function($query) use ($squery,$d) {
				return $query
					->where('email', 'LIKE', '%'.$squery.'%')
					->orwhere('first_name', 'LIKE','%'.$squery.'%')->orwhere('last_name', 'LIKE','%'.$squery.'%')->orwhere('phone', 'LIKE','%'.$squery.'%')  ->orWhere(DB::raw("(COALESCE(first_name, '') || ' ' || COALESCE(last_name, ''))"), 'LIKE', "%".$squery."%");
				})
            ->get();*/

			// Exclude contact persons when their company is already in results (avoid duplicates)
			$companyIdsInResults = $clients->where('is_company', true)->pluck('id')->toArray();
			$contactPersonIdsToExclude = \App\Models\Company::whereIn('admin_id', $companyIdsInResults)
				->pluck('contact_person_id')
				->filter()
				->unique()
				->values()
				->toArray();

			$items = array();
			foreach($clients as $clint){
				if (!$clint->is_company && in_array($clint->id, $contactPersonIdsToExclude)) {
					continue; // Skip contact person - their company is already in results
				}
				$displayName = $clint->company_name_or_personal_name;
				$items[] = array('name' => $displayName,'email'=>$clint->email,'status'=>$clint->type,'id'=>$clint->id,'cid'=>base64_encode(convert_uuencode(@$clint->id)));
			}

			$litems = array();
			/*	foreach($leads as $lead){
				$litems[] = array('name' => $lead->first_name.' '.$lead->last_name,'email'=>$lead->email,'status'=>'Lead','id'=>$lead->id,'cid'=>base64_encode(convert_uuencode(@$lead->id)));
			}*/
			$m = array_merge($items, $litems);
			echo json_encode(array('items'=>$m));
		}
	}

	public function getonlyclientrecipients(Request $request){
		$squery = $request->q;
		if($squery != ''){
				$d = '';
			$squeryLower = strtolower($squery);
			$clients = \App\Models\Admin::with('company')
			->where('is_archived', '=', 0)
			->whereIn('type', ['client', 'lead'])
			->where(
           function($query) use ($squeryLower) {
             	return $query
                    ->whereRaw('LOWER(email) LIKE ?', ['%'.$squeryLower.'%'])
                    ->orWhereRaw('LOWER(first_name) LIKE ?', ['%'.$squeryLower.'%'])
                    ->orWhereRaw('LOWER(last_name) LIKE ?', ['%'.$squeryLower.'%'])
                    ->orWhereRaw('LOWER(client_id) LIKE ?', ['%'.$squeryLower.'%'])
                    ->orWhereRaw('LOWER(phone) LIKE ?', ['%'.$squeryLower.'%'])
                    ->orWhereRaw("LOWER(COALESCE(first_name, '') || ' ' || COALESCE(last_name, '')) LIKE ?", ['%'.$squeryLower.'%'])
                    ->orWhereHas('company', function($q) use ($squeryLower) {
                        $q->whereRaw('LOWER(company_name) LIKE ?', ['%'.$squeryLower.'%']);
                    });
            });
            StaffClientVisibility::restrictAdminEloquentQuery($clients);
            $clients = $clients->get();

			// Exclude contact persons when their company is already in results (avoid duplicates)
			$companyIdsInResults = $clients->where('is_company', true)->pluck('id')->toArray();
			$contactPersonIdsToExclude = \App\Models\Company::whereIn('admin_id', $companyIdsInResults)
				->pluck('contact_person_id')
				->filter()
				->unique()
				->values()
				->toArray();

			$items = array();
			foreach($clients as $clint){
				if (!$clint->is_company && in_array($clint->id, $contactPersonIdsToExclude)) {
					continue; // Skip contact person - their company is already in results
				}
				$displayName = $clint->company_name_or_personal_name;
				$items[] = array('name' => $displayName,'email'=>$clint->email,'status'=>$clint->type,'id'=>$clint->id,'cid'=>base64_encode(convert_uuencode(@$clint->id)));
			}

			$litems = array();

			$m = array_merge($items, $litems);
			echo json_encode(array('items'=>$m));
		}
	}

    /*public function getallclients(Request $request)
    {
        $squery = $request->q;

        if ($squery != '') {
            $results = [];

            // First: search client_unique_matter_no in client_matters
            $matterMatches = DB::table('client_matters')
                ->where('client_unique_matter_no', 'LIKE', "%{$squery}%")
                ->get();

            foreach ($matterMatches as $matter) {
                $clientM = \App\Models\Admin::where('id', $matter->client_id)->first();
                $results[] = [
                    'id' => base64_encode(convert_uuencode($matter->client_id)) . '/Matter/'.$matter->client_unique_matter_no,
                    'name' => $clientM->first_name . ' ' . $clientM->last_name,
                    'email' => $clientM->email,
                    'status' => $clientM->is_archived ? 'Archived' : $clientM->type,
                    'cid' => $clientM->id,
                ];
            }

            // Second: search client (admin)
            $d = '';
            if (strstr($squery, '/')) {
                $dob = explode('/', $squery);
                if (!empty($dob) && is_array($dob)) {
                    $d = $dob[2] . '/' . $dob[1] . '/' . $dob[0];
                }
            }

            $squeryLower = strtolower($squery);
            $clients = \App\Models\Admin::whereIn('type', ['client', 'lead'])
                ->whereNull('is_deleted')
                ->where(function ($query) use ($squery, $squeryLower, $d) {
                    $query->orWhereRaw('LOWER(email) LIKE ?', ["%$squeryLower%"])
                        ->orWhereRaw('LOWER(first_name) LIKE ?', ["%$squeryLower%"])
                        ->orWhereRaw('LOWER(last_name) LIKE ?', ["%$squeryLower%"])
                        ->orWhereRaw('LOWER(client_id) LIKE ?', ["%$squeryLower%"])
                        ->orWhereRaw('LOWER(phone) LIKE ?', ["%$squeryLower%"])
                        ->orWhereRaw("LOWER(COALESCE(first_name, '') || ' ' || COALESCE(last_name, '')) LIKE ?", ["%$squeryLower%"]);
                    if ($d != "") {
                        $query->orWhere('dob', '=', $d);
                    }
                })
                ->get();

            foreach ($clients as $client) {
                // Check if active matter exists
                $latestMatter = DB::table('client_matters')
                    ->where('client_id', $client->id)
                    ->where('matter_status', 1)
                    ->orderByDesc('id') // or use created_at if preferred
                    ->first();

                if ($latestMatter) {
                    $resultFinalId = base64_encode(convert_uuencode($client->id)) . '/Matter/' . $latestMatter->client_unique_matter_no;
                } else {
                    $resultFinalId = base64_encode(convert_uuencode($client->id)) . '/Client';
                }
                $results[] = [
                    'id' => $resultFinalId,
                    'name' => $client->first_name . ' ' . $client->last_name,
                    'email' => $client->email,
                    'status' => $client->is_archived ? 'Archived' : $client->type,
                    'cid' => $client->id,
                ];
            }
            return response()->json(['items' => $results]);
        }
    } */

    //Chnage at 15aug2025 after slow issue
	/*public function getallclients(Request $request)
    {
        $squery = $request->q;
        if ($squery != '') {
            $results = [];
            // First: search client_unique_matter_no in client_matters
            $matterMatches = DB::table('client_matters')
                ->where('client_unique_matter_no', 'LIKE', "%{$squery}%")
                ->get();

            foreach ($matterMatches as $matter) {
                $clientM = \App\Models\Admin::where('id', $matter->client_id)->first();
                $results[] = [
                    'id' => base64_encode(convert_uuencode($matter->client_id)) . '/Matter/'.$matter->client_unique_matter_no,
                    'name' => $clientM->first_name . ' ' . $clientM->last_name,
                    'email' => $clientM->email,
                    'status' => $clientM->is_archived ? 'Archived' : $clientM->type,
                    'cid' => $clientM->id,
                ];
            }

            // Second: search client (admin)
            $d = '';
            if (strstr($squery, '/')) {
                $dob = explode('/', $squery);
                if (!empty($dob) && is_array($dob)) {
                    $d = $dob[2] . '/' . $dob[1] . '/' . $dob[0];
                }
            }

            $clients = \App\Models\Admin::whereIn('type', ['client', 'lead'])
                ->whereNull('is_deleted')
                ->leftJoin('client_contacts', 'admins.id', '=', 'client_contacts.client_id')
                ->leftJoin('client_emails', 'admins.id', '=', 'client_emails.client_id')
                ->where(function ($query) use ($squery, $d) {
                    $squeryLower = strtolower($squery);
                    $query->orWhereRaw('LOWER(admins.email) LIKE ?', ["%$squeryLower%"])
                        ->orWhereRaw('LOWER(admins.first_name) LIKE ?', ["%$squeryLower%"])
                        ->orWhereRaw('LOWER(admins.last_name) LIKE ?', ["%$squeryLower%"])
                        ->orWhereRaw('LOWER(admins.client_id) LIKE ?', ["%$squeryLower%"])
                        ->orWhereRaw('LOWER(admins.phone) LIKE ?', ["%$squeryLower%"])
                        ->orWhereRaw("LOWER(COALESCE(admins.first_name, '') || ' ' || COALESCE(admins.last_name, '')) LIKE ?", ["%$squeryLower%"])
                        ->orWhereRaw('LOWER(client_contacts.phone) LIKE ?', ["%$squeryLower%"])
                        ->orWhereRaw('LOWER(client_emails.email) LIKE ?', ["%$squeryLower%"]);
                    if ($d != "") {
                        $query->orWhere('admins.dob', '=', $d);
                    }
                })
                ->select(
                    'admins.*',
                    DB::raw('STRING_AGG(DISTINCT client_contacts.phone, \', \' ORDER BY client_contacts.contact_type) as all_phones'),
                    DB::raw('STRING_AGG(DISTINCT client_emails.email, \', \' ORDER BY client_emails.email_type) as all_emails')
                )
                ->groupBy('admins.id')
                ->get();

            foreach ($clients as $client) {
                // Check if active matter exists
                $latestMatter = DB::table('client_matters')
                    ->where('client_id', $client->id)
                    ->where('matter_status', 1)
                    ->orderByDesc('id') // or use created_at if preferred
                    ->first();

                if ($latestMatter) {
                    $resultFinalId = base64_encode(convert_uuencode($client->id)) . '/Matter/' . $latestMatter->client_unique_matter_no;
                } else {
                    $resultFinalId = base64_encode(convert_uuencode($client->id)) . '/Client';
                }
                $results[] = [
                    'id' => $resultFinalId,
                    'name' => $client->first_name . ' ' . $client->last_name,
                    'email' => $client->email,
                    'status' => $client->is_archived ? 'Archived' : $client->type,
                    'cid' => $client->id,
                    'phones' => $client->all_phones, // all phone numbers combined
                    'emails' => $client->all_emails, // All emails combined
                ];
            }
            return response()->json(['items' => $results]);
        }
    }*/

    public function getallclients(Request $request)
    {
        $squery = $request->q;
        if ($squery != '') {
            $results = [];

            // Log the search query for debugging
            Log::info('Header search query: ' . $squery);

            /**
             * 1. Search for composite references (client_id + matter_no, format "<client_id>-<matter_no>")
             * Optimized: Use JOIN instead of N+1 queries
             */
            if (strpos($squery, '-') !== false) {
                $parts = explode('-', $squery, 2);
                if (count($parts) == 2) {
                    $clientIdPart = $parts[0];
                    $matterNoPart = $parts[1];
                    
                    // Optimized: Single query with JOIN instead of nested loops
                    $clientIdPartLower = strtolower($clientIdPart);
                    $matterNoPartLower = strtolower($matterNoPart);
                    $matterResults = DB::table('admins')
                        ->join('client_matters', 'admins.id', '=', 'client_matters.client_id')
                        ->leftJoin('companies', 'companies.admin_id', '=', 'admins.id')
                        ->leftJoin('workflow_stages as ws', 'client_matters.workflow_stage_id', '=', 'ws.id')
                        ->whereIn('admins.type', ['client', 'lead'])
                        ->whereNull('admins.is_deleted')
                        ->where('admins.is_archived', 0)
                        ->whereRaw('LOWER(admins.client_id) LIKE ?', ["%{$clientIdPartLower}%"])
                        ->whereRaw('LOWER(client_matters.client_unique_matter_no) LIKE ?', ["%{$matterNoPartLower}%"])
                        ->tap(function ($q) {
                            StaffClientVisibility::applyExcludeSuperAdminOnlyLockedClientsOnAdminJoin($q, 'admins');
                            StaffClientVisibility::applyAllocatedClientVisibilityOnAdminJoin($q, 'admins');
                            \App\Support\MatterScopedAccess::constrainMatterRows($q, 'client_matters');
                        })
                        ->select(
                            'admins.id as client_id',
                            'admins.first_name',
                            'admins.last_name',
                            'admins.is_company',
                            'admins.email',
                            'admins.is_archived',
                            'admins.type',
                            'companies.company_name',
                            'client_matters.client_unique_matter_no',
                            'client_matters.matter_status',
                            'ws.name as workflow_stage_name'
                        )
                        ->get();
                    
                    foreach ($matterResults as $result) {
                        $results[] = $this->mapGlobalSearchMatterRow($result);
                    }
                }
            }

            /**
             * 1b. Display format "CLIENT_ID / CIV_6" (client ref + matter no or matter type nick/title).
             */
            if (str_contains($squery, '/')) {
                $slashTokens = preg_split('#\s*/\s*#u', trim($squery), -1, PREG_SPLIT_NO_EMPTY);
                if (count($slashTokens) === 2) {
                    $clientIdPart = trim($slashTokens[0]);
                    $matterToken = trim($slashTokens[1]);
                    if ($clientIdPart !== '' && $matterToken !== '') {
                        $clientIdPartLower = mb_strtolower($clientIdPart, 'UTF-8');
                        $matterTokenLower = mb_strtolower($matterToken, 'UTF-8');
                        $likeClient = '%' . addcslashes($clientIdPartLower, '%_\\') . '%';
                        $likeMatter = '%' . addcslashes($matterTokenLower, '%_\\') . '%';
                        $slashResults = DB::table('admins')
                            ->join('client_matters', 'admins.id', '=', 'client_matters.client_id')
                            ->leftJoin('matters', 'matters.id', '=', 'client_matters.sel_matter_id')
                            ->leftJoin('companies', 'companies.admin_id', '=', 'admins.id')
                            ->leftJoin('workflow_stages as ws', 'client_matters.workflow_stage_id', '=', 'ws.id')
                            ->whereIn('admins.type', ['client', 'lead'])
                            ->whereNull('admins.is_deleted')
                            ->where('admins.is_archived', 0)
                            ->whereRaw('LOWER(admins.client_id) LIKE ?', [$likeClient])
                            ->where(function ($q) use ($likeMatter) {
                                $q->whereRaw('LOWER(client_matters.client_unique_matter_no) LIKE ?', [$likeMatter])
                                    ->orWhereRaw('LOWER(COALESCE(matters.nick_name, \'\')) LIKE ?', [$likeMatter])
                                    ->orWhereRaw('LOWER(COALESCE(matters.title, \'\')) LIKE ?', [$likeMatter]);
                            })
                            ->tap(function ($q) {
                                StaffClientVisibility::applyExcludeSuperAdminOnlyLockedClientsOnAdminJoin($q, 'admins');
                                StaffClientVisibility::applyAllocatedClientVisibilityOnAdminJoin($q, 'admins');
                                \App\Support\MatterScopedAccess::constrainMatterRows($q, 'client_matters');
                            })
                            ->select(
                                'admins.id as client_id',
                                'admins.first_name',
                                'admins.last_name',
                                'admins.is_company',
                                'admins.email',
                                'admins.is_archived',
                                'admins.type',
                                'companies.company_name',
                                'client_matters.client_unique_matter_no',
                                'client_matters.matter_status',
                                'ws.name as workflow_stage_name'
                            )
                            ->get();

                        foreach ($slashResults as $result) {
                            $results[] = $this->mapGlobalSearchMatterRow($result);
                        }
                    }
                }
            }

            /**
             * 2. Search in client_matters by client_unique_matter_no
             * Optimized: Use JOIN to fetch client data in single query
             */
            $likeMatterOnly = '%' . addcslashes(mb_strtolower($squery, 'UTF-8'), '%_\\') . '%';
            $matterMatches = DB::table('client_matters')
                ->join('admins', 'client_matters.client_id', '=', 'admins.id')
                ->leftJoin('companies', 'companies.admin_id', '=', 'admins.id')
                ->leftJoin('workflow_stages as ws', 'client_matters.workflow_stage_id', '=', 'ws.id')
                ->whereIn('admins.type', ['client', 'lead'])
                ->whereNull('admins.is_deleted')
                ->where('admins.is_archived', 0)
                ->tap(function ($q) {
                    StaffClientVisibility::applyExcludeSuperAdminOnlyLockedClientsOnAdminJoin($q, 'admins');
                    StaffClientVisibility::applyAllocatedClientVisibilityOnAdminJoin($q, 'admins');
                    \App\Support\MatterScopedAccess::constrainMatterRows($q, 'client_matters');
                })
                ->whereRaw('LOWER(client_matters.client_unique_matter_no) LIKE ?', [$likeMatterOnly])
                ->select(
                    'admins.id as client_id',
                    'admins.first_name',
                    'admins.last_name',
                    'admins.is_company',
                    'admins.email',
                    'admins.is_archived',
                    'admins.type',
                    'companies.company_name',
                    'client_matters.client_unique_matter_no',
                    'client_matters.matter_status',
                    'ws.name as workflow_stage_name'
                )
                ->limit(40)
                ->get();
            
            // Log matter matches for debugging
            Log::info('Matter matches found: ' . count($matterMatches) . ' for query: ' . $squery);

            foreach ($matterMatches as $matter) {
                $results[] = $this->mapGlobalSearchMatterRow($matter);
            }

            /**
             * 3. Search in admins (clients) - OPTIMIZED VERSION
             * Replaced correlated subqueries with LEFT JOINs
             * Replaced IN subqueries with EXISTS or LEFT JOINs
             */
            // DOB filter: only when the whole query is dd/mm/yyyy (not "CLIENT / CIV_6").
            $d = '';
            if (preg_match('#^\s*(\d{1,2})\s*/\s*(\d{1,2})\s*/\s*(\d{2,4})\s*$#', $squery, $dobMatch)) {
                $d = $dobMatch[3] . '/' . $dobMatch[2] . '/' . $dobMatch[1];
            }

            // Optimized: Use LEFT JOINs instead of correlated subqueries
            // Use EXISTS or LEFT JOINs instead of IN subqueries
            $squeryLower = strtolower($squery);
            $isUniversalEmail = ($squery === 'demo@gmail.com');
            $isUniversalPhone = ($squery === '4444444444');
            $phoneDigitVariants = GlobalSearchPhoneMatcher::searchDigitVariants($squery);
            
            $clientsQuery = \App\Models\Admin::query()
                ->with('company')
                ->whereIn('admins.type', ['client', 'lead'])
                ->whereNull('admins.is_deleted')
                ->where('admins.is_archived', 0)
                ->where(function ($query) use ($squery, $squeryLower, $d, $isUniversalEmail, $isUniversalPhone, $phoneDigitVariants) {
                    if ($isUniversalEmail) {
                        $query->where(function ($emailSubQuery) use ($squeryLower) {
                            $emailSubQuery->whereRaw('LOWER(admins.email) LIKE ?', ["%{$squeryLower}%"])
                                ->orWhereRaw('LOWER(admins.email) LIKE ?', ['demo_%@gmail.com']);
                        });
                    } else {
                        $query->whereRaw('LOWER(admins.email) LIKE ?', ["%{$squeryLower}%"]);
                    }

                    $query->orWhereRaw('LOWER(admins.first_name) LIKE ?', ["%{$squeryLower}%"])
                        ->orWhereRaw('LOWER(admins.last_name) LIKE ?', ["%{$squeryLower}%"])
                        ->orWhereRaw('LOWER(admins.client_id) LIKE ?', ["%{$squeryLower}%"]);

                    $query->orWhereHas('company', function ($q) use ($squeryLower) {
                        $q->whereRaw('LOWER(company_name) LIKE ?', ["%{$squeryLower}%"]);
                    });

                    if ($isUniversalPhone) {
                        $query->orWhere(function ($phoneSubQuery) use ($squery, $squeryLower) {
                            $phoneSubQuery->whereRaw('LOWER(admins.phone) LIKE ?', ["%{$squeryLower}%"])
                                ->orWhereRaw('LOWER(admins.phone) LIKE ?', ["%{$squery}_%"]);
                        });
                    } else {
                        $query->orWhereRaw('LOWER(admins.phone) LIKE ?', ["%{$squeryLower}%"]);
                    }

                    if ($phoneDigitVariants !== []) {
                        $query->orWhere(function ($phoneDigitQuery) use ($phoneDigitVariants) {
                            GlobalSearchPhoneMatcher::whereDigitsMatch(
                                $phoneDigitQuery,
                                'admins.phone',
                                $phoneDigitVariants
                            );
                        });
                        $query->orWhere(function ($phoneDigitQuery) use ($phoneDigitVariants) {
                            GlobalSearchPhoneMatcher::whereDigitsMatch(
                                $phoneDigitQuery,
                                "CONCAT(COALESCE(admins.country_code, ''), COALESCE(admins.phone, ''))",
                                $phoneDigitVariants
                            );
                        });
                    }

                    // CONCAT works on MySQL/MariaDB and PostgreSQL; `||` is logical OR on MySQL.
                    $query->orWhereRaw(
                        "LOWER(CONCAT(COALESCE(admins.first_name, ''), ' ', COALESCE(admins.last_name, ''))) LIKE ?",
                        ["%{$squeryLower}%"]
                    );

                    $query->orWhereExists(function ($sub) use ($squery, $squeryLower, $isUniversalPhone, $phoneDigitVariants) {
                        $sub->select(DB::raw('1'))
                            ->from('client_contacts')
                            ->whereColumn('client_contacts.client_id', 'admins.id')
                            ->where(function ($phoneQuery) use ($squery, $squeryLower, $isUniversalPhone, $phoneDigitVariants) {
                                if ($isUniversalPhone) {
                                    $phoneQuery->whereRaw('LOWER(client_contacts.phone) LIKE ?', ["%{$squeryLower}%"])
                                        ->orWhereRaw('LOWER(client_contacts.phone) LIKE ?', ["%{$squery}_%"]);
                                } else {
                                    $phoneQuery->whereRaw('LOWER(client_contacts.phone) LIKE ?', ["%{$squeryLower}%"]);
                                }

                                if ($phoneDigitVariants !== []) {
                                    $phoneQuery->orWhere(function ($digitQuery) use ($phoneDigitVariants) {
                                        GlobalSearchPhoneMatcher::whereContactPhoneDigitsMatch(
                                            $digitQuery,
                                            $phoneDigitVariants
                                        );
                                    });
                                }
                            });
                    });

                    $query->orWhereExists(function ($sub) use ($squeryLower, $isUniversalEmail) {
                        $sub->select(DB::raw('1'))
                            ->from('client_emails')
                            ->whereColumn('client_emails.client_id', 'admins.id')
                            ->where(function ($emailQuery) use ($squeryLower, $isUniversalEmail) {
                                if ($isUniversalEmail) {
                                    $emailQuery->whereRaw('LOWER(client_emails.email) LIKE ?', ["%{$squeryLower}%"])
                                        ->orWhereRaw('LOWER(client_emails.email) LIKE ?', ['demo_%@gmail.com']);
                                } else {
                                    $emailQuery->whereRaw('LOWER(client_emails.email) LIKE ?', ["%{$squeryLower}%"]);
                                }
                            });
                    });

                    if ($d != '') {
                        $query->orWhere('admins.dob', '=', $d);
                    }
                });
            $clientsQuery->tap(function ($q) {
                StaffClientVisibility::restrictAdminEloquentQuery($q);
            });
            $clientsQuery = $clientsQuery
                ->select('admins.*')
                ->orderBy('admins.created_at', 'desc')
                ->limit(40)
                ->get();

            // Get client IDs for batch loading of related data
            $clientIds = $clientsQuery->pluck('id')->toArray();
            
            if (!empty($clientIds)) {
                // Optimized: Batch load all phones, emails, and latest matters in separate queries
                // This is much faster than correlated subqueries
                
                // Get all phones grouped by client_id
                $phonesData = DB::table('client_contacts')
                    ->whereIn('client_id', $clientIds)
                    ->select('client_id', 'phone', 'country_code', 'contact_type')
                    ->orderBy('client_id')
                    ->orderBy('contact_type')
                    ->get()
                    ->groupBy('client_id');
                
                // Get all emails grouped by client_id
                $emailsData = DB::table('client_emails')
                    ->whereIn('client_id', $clientIds)
                    ->select('client_id', 'email', 'email_type')
                    ->orderBy('client_id')
                    ->orderBy('email_type')
                    ->get()
                    ->groupBy('client_id');
                
                // All matters per matched client (active + closed) so client-ref search shows each matter.
                $allClientMatters = DB::table('client_matters')
                    ->join('admins', 'client_matters.client_id', '=', 'admins.id')
                    ->leftJoin('companies', 'companies.admin_id', '=', 'admins.id')
                    ->leftJoin('workflow_stages as ws', 'client_matters.workflow_stage_id', '=', 'ws.id')
                    ->whereIn('client_matters.client_id', $clientIds);
                \App\Support\MatterScopedAccess::constrainMatterRows($allClientMatters, 'client_matters');
                $allClientMatters = $allClientMatters
                    ->select(
                        'admins.id as client_id',
                        'admins.first_name',
                        'admins.last_name',
                        'admins.is_company',
                        'admins.email',
                        'admins.is_archived',
                        'admins.type',
                        'companies.company_name',
                        'client_matters.client_unique_matter_no',
                        'client_matters.matter_status',
                        'ws.name as workflow_stage_name'
                    )
                    ->orderByDesc('client_matters.id')
                    ->get()
                    ->groupBy('client_id');

                // Process results
                foreach ($clientsQuery as $client) {
                    // Aggregate phones (ordered by contact_type as in original query)
                    $allPhones = '';
                    if (isset($phonesData[$client->id])) {
                        $phones = $phonesData[$client->id]
                            ->sortBy('contact_type')
                            ->map(function ($row) {
                                $phone = trim((string) ($row->phone ?? ''));
                                if ($phone === '') {
                                    return null;
                                }
                                $code = trim((string) ($row->country_code ?? ''));

                                return $code !== '' ? ($code . $phone) : $phone;
                            })
                            ->filter()
                            ->unique()
                            ->values()
                            ->toArray();
                        $allPhones = implode(', ', $phones);
                    }
                    
                    // Aggregate emails (ordered by email_type as in original query)
                    $allEmails = '';
                    if (isset($emailsData[$client->id])) {
                        $emails = $emailsData[$client->id]
                            ->sortBy('email_type')
                            ->pluck('email')
                            ->unique()
                            ->values()
                            ->toArray();
                        $allEmails = implode(', ', $emails);
                    }

                    $clientMatters = $allClientMatters->get($client->id, collect());

                    if ($clientMatters->isNotEmpty()) {
                        $hasActiveMatter = $clientMatters->contains(
                            static fn ($matterRow) => ! ClientMatter::isClosedRow($matterRow)
                        );
                        if (! $hasActiveMatter) {
                            $results[] = StaffClientVisibility::enrichGlobalSearchItem([
                                'id' => base64_encode(convert_uuencode($client->id)) . '/Client',
                                'name' => $client->company_name_or_personal_name,
                                'email' => $client->email,
                                'status' => $client->is_archived ? 'Archived' : $client->type,
                                'cid' => $client->id,
                                'phones' => $allPhones,
                                'emails' => $allEmails,
                                'is_company' => (bool) $client->is_company,
                                'record_type' => $client->type,
                            ], (string) $client->type);
                        }
                        foreach ($clientMatters as $matterRow) {
                            $item = $this->mapGlobalSearchMatterRow($matterRow);
                            $item['phones'] = $allPhones;
                            $item['emails'] = $allEmails;
                            $results[] = StaffClientVisibility::enrichGlobalSearchItem($item, (string) $matterRow->type);
                        }
                    } else {
                        $results[] = StaffClientVisibility::enrichGlobalSearchItem([
                            'id' => base64_encode(convert_uuencode($client->id)) . '/Client',
                            'name' => $client->company_name_or_personal_name,
                            'email' => $client->email,
                            'status' => $client->is_archived ? 'Archived' : $client->type,
                            'cid' => $client->id,
                            'phones' => $allPhones,
                            'emails' => $allEmails,
                            'is_company' => (bool) $client->is_company,
                            'record_type' => $client->type,
                        ], (string) $client->type);
                    }
                }
            }

            // Deduplicate by result id (matter-specific rows share cid but differ by matter ref).
            $seenKeys = [];
            $results = array_values(array_filter($results, function ($r) use (&$seenKeys) {
                $key = (string) ($r['id'] ?? ('cid:' . ($r['cid'] ?? '')));
                if ($key === '' || isset($seenKeys[$key])) {
                    return false;
                }
                $seenKeys[$key] = true;

                return true;
            }));

            // Exclude contact persons when their company is already in results (avoid duplicates)
            $cidsInResults = array_column($results, 'cid');
            $companyIdsInResults = \App\Models\Admin::whereIn('id', $cidsInResults)
                ->where('is_company', 1)
                ->pluck('id')
                ->toArray();
            $contactPersonIdsToExclude = \App\Models\Company::whereIn('admin_id', $companyIdsInResults)
                ->pluck('contact_person_id')
                ->filter()
                ->unique()
                ->values()
                ->toArray();
            $results = array_values(array_filter($results, function($r) use ($contactPersonIdsToExclude) {
                return !in_array($r['cid'], $contactPersonIdsToExclude);
            }));

            $results = StaffClientVisibility::filterGlobalSearchResultsForViewer($results, Auth::user());

            $results = $this->enrichGlobalSearchResultRefs($results);

            // Keep dropdown snappy on large production DBs.
            if (count($results) > 50) {
                $results = array_slice($results, 0, 50);
            }

            return response()->json(['items' => $results])
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate, private')
                ->header('Pragma', 'no-cache');
        }
        
        // Return empty array when query is empty
        return response()->json(['items' => []])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, private')
            ->header('Pragma', 'no-cache');
    }

    /**
     * Map a global-search matter row to a Tom Select item (includes closed matters).
     *
     * @return array<string, mixed>
     */
    private function mapGlobalSearchMatterRow(object $result): array
    {
        $displayName = ($result->is_company && $result->company_name)
            ? $result->company_name
            : trim(($result->first_name ?? '') . ' ' . ($result->last_name ?? ''));
        $isClosed = ClientMatter::isClosedRow($result);
        $status = $result->is_archived
            ? 'Archived'
            : ($isClosed ? 'Closed' : 'Active');

        return StaffClientVisibility::enrichGlobalSearchItem([
            'id' => base64_encode(convert_uuencode($result->client_id)) . '/Matter/' . $result->client_unique_matter_no,
            'name' => $displayName,
            'email' => $result->email,
            'status' => $status,
            'cid' => $result->client_id,
            'is_company' => (bool) $result->is_company,
            'record_type' => (string) $result->type,
            'matter_closed' => $isClosed,
        ], (string) $result->type);
    }

    /**
     * Add client/matter reference fields for global search UI (Tom Select display + optional local match).
     *
     * @param  list<array<string, mixed>>  $results
     * @return list<array<string, mixed>>
     */
    private function enrichGlobalSearchResultRefs(array $results): array
    {
        if ($results === []) {
            return $results;
        }

        $cids = array_values(array_unique(array_filter(array_column($results, 'cid'))));
        $clientRefs = $cids === []
            ? collect()
            : \App\Models\Admin::query()->whereIn('id', $cids)->pluck('client_id', 'id');

        foreach ($results as &$row) {
            $cid = (int) ($row['cid'] ?? 0);
            $clientRef = trim((string) ($clientRefs[$cid] ?? ''));
            $matterRef = '';

            if (! empty($row['id']) && preg_match('#/Matter/([^/]+)$#', (string) $row['id'], $matterMatch)) {
                $matterRef = trim((string) ($matterMatch[1] ?? ''));
            }

            $row['client_id'] = $clientRef;
            $row['matter_ref'] = $matterRef;
            $row['search_label'] = $matterRef !== ''
                ? trim($clientRef . ' / ' . $matterRef)
                : $clientRef;
        }
        unset($row);

        return $results;
    }

    /**
     * Get staff for assignment/search (e.g. assignee dropdown).
     * Returns staff from staff table with pagination.
     */
    public function getAllStaff(Request $request) {
        $query = \App\Models\Staff::query()->select('id', 'first_name', 'last_name', 'email');
        if ($request->q) {
            $q = '%' . strtolower($request->q) . '%';
            $query->whereRaw('LOWER(first_name) LIKE ? OR LOWER(last_name) LIKE ?', [$q, $q]);
        }
        return $query->paginate(10, ['*'], 'page', $request->page ?? 1)->toArray();
    }

	public function activities(Request $request)
	{
		ReleaseSessionLock::forParallelRequests();

		$response = [
			'status' => false,
			'message' => 'An error occurred while fetching activities',
		];

		try {
			if (! $request->has('id') || $request->id === '' || $request->id === null) {
				$response['message'] = 'Client ID is required';

				return response()->json($response);
			}

			$clientId = (int) $request->id;
			$clientExists = Admin::whereIn('type', ['client', 'lead'])->where('id', $clientId)->exists();

			if ($clientExists && ! StaffClientVisibility::canAccessClientOrLead($clientId, Auth::user())) {
				$response['message'] = config('constants.unauthorized');

				return response()->json($response);
			}

			if (! $clientExists) {
				$response['message'] = 'Client not found';

				return response()->json($response);
			}

			$page = ActivityFeedQuery::page($request);
			$perPage = ActivityFeedQuery::perPage($request);

			$query = ActivitiesLog::query()
				->where('activities_logs.client_id', $clientId)
				->with('creator');
			ActivityFeedQuery::apply($query, $request);
			$query->orderBy('activities_logs.created_at', 'DESC')->orderBy('activities_logs.id', 'DESC');

			$rows = $query->skip(($page - 1) * $perPage)->take($perPage + 1)->get();
			$hasMore = $rows->count() > $perPage;
			$activities = $rows->take($perPage);
			$accountingSources = ActivityFeedAccountingSource::mapForActivities($clientId, $activities);

			$data = [];
			foreach ($activities as $activit) {
				$admin = $activit->creator;
				$fullName = ($admin && method_exists($admin, 'activityFeedDisplayName'))
					? $admin->activityFeedDisplayName()
					: 'Unknown';
				$subjectWithoutStaffPrefix = ActivitiesLog::displaySubjectWithoutStaffPrefix(
					$activit->activity_type ?? null,
					$activit->subject ?? null
				);
				$followupDateDisplay = '';
				if (! empty($activit->followup_date)) {
					try {
						$followupDateDisplay = \Carbon\Carbon::parse($activit->followup_date)->format('d M Y, g:i A');
					} catch (\Throwable $e) {
						$followupDateDisplay = (string) $activit->followup_date;
					}
				}
				$data[] = [
					'activity_id' => $activit->id,
					'subject' => $activit->subject ?? '',
					'subject_without_staff_prefix' => $subjectWithoutStaffPrefix,
					'createdname' => $fullName !== '' && $fullName !== 'Unknown' ? substr($fullName, 0, 1) : '?',
					'name' => $fullName,
					'message' => NoteDescriptionHtml::forDisplay($activit->description ?? ''),
					'date' => date('d M Y, H:i A', strtotime($activit->created_at)),
					'created_at_ymd' => $activit->created_at ? \Carbon\Carbon::parse($activit->created_at)->format('Y-m-d') : '',
					'followup_date' => $activit->followup_date ?? '',
					'followup_date_display' => $followupDateDisplay,
					'task_group' => $activit->task_group ?? '',
					'pin' => $activit->pin ?? 0,
					'activity_type' => $activit->activity_type ?? 'activity',
					'created_by' => $activit->created_by,
					'raw_description' => $activit->description,
					'raw_created_at' => $activit->created_at ? (string) $activit->created_at : '',
					'accounting_source' => $accountingSources[(int) $activit->id] ?? null,
				];
			}

			return response()->json([
				'status' => true,
				'data' => $data,
				'page' => $page,
				'per_page' => $perPage,
				'has_more' => $hasMore,
			]);
		} catch (\Throwable $e) {
			Log::error('Error fetching activities: '.$e->getMessage(), [
				'client_id' => $request->id ?? 'N/A',
				'file' => $e->getFile(),
				'line' => $e->getLine(),
			]);
			$response['message'] = 'An error occurred while fetching activities';

			return response()->json($response);
		}
	}

	public function uploadmail(Request $request){
		$requestData 		= 	$request->all();
        $obj				= 	new \App\Models\EmailLog;
		$obj->user_id		=	Auth::user()->id;
		$obj->from_mail 	=  $requestData['from'];
		$obj->to_mail 		=  $requestData['to'];
		$obj->subject		=  $requestData['subject'];
		$obj->message		=  $requestData['message'];
		$obj->mail_type		=  1;
		$obj->client_id		=  @$requestData['client_id'];
		$saved				=	$obj->save();
		if(!$saved) {
            return redirect()->back()->with('error', config('constants.server_error'));
        } else {
            return redirect()->back()->with('success', 'Email uploaded Successfully');
        }
	}


    /*public function merge_records(Request $request){
        if(isset($request->merge_record_ids) && $request->merge_record_ids != ""){
            if( strpos($request->merge_record_ids, ',') !== false ) {
                $merge_record_ids_arr = explode(",",$request->merge_record_ids);
                //echo "<pre>";print_r($merge_record_ids_arr);

                //check 1st and 2nd record
                $first_record = Admin::where('id', $merge_record_ids_arr[0])->select('id','phone','email')->first();
                //echo "<pre>";print_r($first_record);
                if(!empty($first_record)){
                    $first_phone = $first_record['phone'];
                    $first_email = $first_record['email'];
                }

                $second_record = Admin::where('id', $merge_record_ids_arr[1])->select('id','phone','email')->first();
                //echo "<pre>";print_r($second_record);
                if(!empty($second_record)){
                    $second_phone = $second_record['phone'];
                    $second_email = $second_record['email'];
                }

               DB::table('admins')
                ->where('id', $merge_record_ids_arr[0])
                ->update(['phone' => $second_phone,'email' => $second_email]);

                DB::table('admins')
                ->where('id', $merge_record_ids_arr[1])
                ->update(['phone' => $first_phone,'email' => $first_email]);

                $notelist1 = Note::where('client_id', $merge_record_ids_arr[0])->whereNull('assigned_to')->where('type', 'client')->orderby('pin', 'DESC')->orderBy('created_at', 'DESC')->get();
                //dd($notelist1);

                $notelist2 = Note::where('client_id', $merge_record_ids_arr[1])->whereNull('assigned_to')->where('type', 'client')->orderby('pin', 'DESC')->orderBy('created_at', 'DESC')->get();
                //dd($notelist2);

                if(!empty($notelist2)){
                    foreach($notelist2 as $key2=>$list2){
                        $obj1 = new \App\Models\Note;
                        $obj1->user_id = $list2->user_id;
                        $obj1->client_id = $merge_record_ids_arr[0];
                        $obj1->lead_id = $list2->lead_id;
                        $obj1->title = $list2->title;
                        $obj1->description = $list2->description;
                        $obj1->mail_id = $list2->mail_id;
                        $obj1->type = $list2->type;
                        $obj1->pin = $list2->pin;
                        $obj1->action_date = $list2->action_date;
                        $obj1->is_action = $list2->is_action;
                        $obj1->assigned_to = $list2->assigned_to;
                        $obj1->status = $list2->status;
                        $obj1->task_group = $list2->task_group;
                        $saved1 = $obj1->save();
                    }
                }

                if(!empty($notelist1)){
                    foreach($notelist1 as $key1=>$list1){
                        $obj2 = new \App\Models\Note;
                        $obj2->user_id = $list1->user_id;
                        $obj2->client_id = $merge_record_ids_arr[1];
                        $obj2->lead_id = $list1->lead_id;
                        $obj2->title = $list1->title;
                        $obj2->description = $list1->description;
                        $obj2->mail_id = $list1->mail_id;
                        $obj2->type = $list1->type;
                        $obj2->pin = $list1->pin;
                        $obj2->action_date = $list1->action_date;
                        $obj2->is_action = $list1->is_action;
                        $obj2->assigned_to = $list1->assigned_to;
                        $obj2->status = $list1->status;
                        $obj2->task_group = $list1->task_group;
                        $saved2 = $obj2->save();
                    }
                }

                if($saved2){
                    $response['status'] 	= 	true;
				    $response['message']	=	'You have successfully merged records.';
                }else{
                    $response['status'] 	= 	false;
                    $response['message']	=	'Please try again';
                }
                echo json_encode($response);
            }
        }
    }*/

    public function merge_records(Request $request){
        $response = array();
        $fromId = (int) ($request->merge_from ?? 0);
        $toId = (int) ($request->merge_into ?? 0);

        if ($fromId > 0 && $toId > 0 && $fromId !== $toId) {
            $this->ensureCrmRecordAccess($fromId);
            $this->ensureCrmRecordAccess($toId);

            DB::beginTransaction();
            try {
                // 1. Backfill missing personal details on survivor (toId) from source (fromId)
                $fromAdmin = DB::table('admins')->where('id', $fromId)->first();
                $toAdmin = DB::table('admins')->where('id', $toId)->first();

                if ($fromAdmin && $toAdmin) {
                    $fieldsToBackfill = [
                        'first_name', 'last_name', 'email', 'phone', 'country_code', 'country',
                        'state', 'city', 'address', 'zip', 'marital_status', 'refer_by', 'dob',
                        'age', 'gender', 'dob_verified_date', 'dob_verified_by',
                        'email_type', 'contact_type', 'tagname'
                    ];

                    $updates = [];
                    foreach ($fieldsToBackfill as $field) {
                        if (property_exists($fromAdmin, $field) && property_exists($toAdmin, $field)) {
                            $fromVal = $fromAdmin->$field;
                            $toVal = $toAdmin->$field;
                            if ((is_null($toVal) || trim((string)$toVal) === '') && (!is_null($fromVal) && trim((string)$fromVal) !== '')) {
                                $updates[$field] = $fromVal;
                            }
                        }
                    }

                    if (!empty($updates)) {
                        DB::table('admins')->where('id', $toId)->update($updates);
                    }
                }

                // 2. Soft-delete the SOURCE record (merge_from), NOT the survivor (merge_into)
                DB::table('admins')->where('id', $fromId)->update(['is_deleted' => now()]);

                // 3. Migrate client-referencing tables (incl. edge FKs / unique-safe remaps)
                app(ClientMergeService::class)->migrateRelatedRecords($fromId, $toId);

                DB::commit();
                $response['status'] = true;
                $response['message'] = 'You have successfully merged records.';
            } catch (\Exception $e) {
                DB::rollBack();
                $response['status'] = false;
                $response['message'] = 'Failed to merge records: ' . $e->getMessage();
            }
        } else {
            $response['status'] = false;
            $response['message'] = 'Invalid parameters for merge.';
        }

        return response()->json($response);
    }

    //not picked call button click
    public function notpickedcall(Request $request){
        $data = $request->all();
        $clientId = (int) ($data['id'] ?? 0);
        if ($clientId <= 0) {
            return response()->json([
                'status' => false,
                'message' => 'Client ID is required.'
            ], 422);
        }

        $this->ensureCrmRecordAccess($clientId);

        $clientInfo = Admin::select('id','country_code','phone')->where('id', $clientId)->first();
        if (!$clientInfo) {
            return response()->json([
                'status' => false,
                'message' => 'Client record not found.'
            ], 404);
        }
        
        $smsResult = null;
        $message = trim((string) ($data['message'] ?? ''));
        $clientPhone = trim((string) ($clientInfo->country_code . "" . $clientInfo->phone));

        if ($message !== '' && $clientPhone !== '') {
            $smsResult = $this->smsManager->sendSms($clientPhone, $message, 'notification', [
                'client_id' => $clientId
            ]);
        }
        
        $notPickedVal = (int) ($data['not_picked_call'] ?? 0);
        $recExist = Admin::where('id', $clientId)->update(['not_picked_call' => $notPickedVal]);

        if ($recExist) {
            if ($notPickedVal === 1) {
                $response['status'] = true;
                $response['message'] = $smsResult && !empty($smsResult['success']) 
                    ? 'Call not picked. SMS sent successfully!' 
                    : 'Call not picked. SMS failed to send or no message supplied.';
                $response['not_picked_call'] = $notPickedVal;
            } else {
                $response['status'] = true;
                $response['message'] = 'Updated call not picked status successfully.';
                $response['not_picked_call'] = $notPickedVal;
            }
        } else {
            $response['status'] = false;
            $response['message'] = 'Please try again';
            $response['not_picked_call'] = $notPickedVal;
        }

        return response()->json($response);
    }

    public function deleteactivitylog(Request $request){
		$activitylogid = $request->activitylogid;
		$activity = \App\Models\ActivitiesLog::find($activitylogid);
		if($activity){
            $clientId = (int) ($activity->client_id ?? 0);
            if ($clientId <= 0 && ! empty($activity->client_matter_id)) {
                $clientId = (int) \App\Models\ClientMatter::where('id', $activity->client_matter_id)->value('client_id');
            }

            if ($clientId <= 0) {
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
                }
                abort(403, 'Unauthorized access to activity log');
            }

            $this->ensureCrmRecordAccess($clientId);

			$data = \App\Models\ActivitiesLog::select('client_id','subject','description')->where('id',$activitylogid)->first();
			$res = DB::table('activities_logs')->where('id', @$activitylogid)->delete();
			if($res){
				$response['status'] 	= 	true;
			    $response['data']	=	$data;
			}else{
				$response['status'] 	= 	false;
			    $response['message']	=	'Please try again';
			}
		}else{
			$response['status'] 	= 	false;
			$response['message']	=	'Activity log record not found';
		}
		echo json_encode($response);
	}

    public function pinactivitylog(Request $request){
		$requestData = $request->all();
		$activity = \App\Models\ActivitiesLog::find($requestData['activity_id'] ?? 0);
        if($activity){
            $clientId = (int) ($activity->client_id ?? 0);
            if ($clientId <= 0 && ! empty($activity->client_matter_id)) {
                $clientId = (int) \App\Models\ClientMatter::where('id', $activity->client_matter_id)->value('client_id');
            }

            if ($clientId <= 0) {
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
                }
                abort(403, 'Unauthorized access to activity log');
            }

            $this->ensureCrmRecordAccess($clientId);

			if($activity->pin == 0){
				$obj = \App\Models\ActivitiesLog::find($activity->id);
				$obj->pin = 1;
				$saved = $obj->save();
			}else{
				$obj = \App\Models\ActivitiesLog::find($activity->id);
				$obj->pin = 0;
				$saved = $obj->save();
			}
			$response['status'] 	= 	true;
			$response['message']	=	'Pin Option added successfully';
		}else{
			$response['status'] 	= 	false;
			$response['message']	=	'Record not found';
		}
		echo json_encode($response);
	}

    //Fetch all contact list of any client at create note popup



    //Re-assign inbox email
    public function reassiginboxemail(Request $request) {
        $requestData = $request->all();
        $uploaded_doc_id = (int) ($requestData['uploaded_doc_id'] ?? 0);
        $dest_assign_client_id = (int) ($requestData['reassign_client_id'] ?? 0);
        $email_id = (int) ($requestData['memail_id'] ?? 0);
        $target_matter_id = !empty($requestData['reassign_client_matter_id']) ? (int) $requestData['reassign_client_matter_id'] : null;

        if ($dest_assign_client_id <= 0) {
            return redirect()->back()->with('error', 'Destination client ID is required.');
        }

        $email_log_info = \App\Models\EmailLog::find($email_id);
        if (!$email_log_info) {
            return redirect()->back()->with('error', 'Email log not found.');
        }

        $document_info = null;
        if ($uploaded_doc_id > 0) {
            $document_info = \App\Models\Document::select('id','file_name','filetype','myfile','client_id')->where('id', '=', $uploaded_doc_id)->first();
        }

        $source_client_id = (int) ($email_log_info->client_id ?? ($document_info['client_id'] ?? 0));
        if ($source_client_id > 0) {
            $this->ensureCrmRecordAccess($source_client_id);
        }
        $this->ensureCrmRecordAccess($dest_assign_client_id);

        if ($target_matter_id !== null && $target_matter_id > 0) {
            if (!\App\Models\ClientMatter::where('id', $target_matter_id)->where('client_id', $dest_assign_client_id)->exists()) {
                return redirect()->back()->with('error', 'Selected matter does not belong to the destination client.');
            }
        }

        if ($document_info && !empty($document_info->myfile)) {
            $source_doc_client_id = (int) ($document_info->client_id ?: $source_client_id);
            $source_doc_myfile = $document_info->myfile;

            $source_doc_admin_info = \App\Models\Admin::select('client_id')->where('id', '=', $source_doc_client_id)->first();
            $source_doc_client_unique_id = $source_doc_admin_info['client_id'] ?? '';

            $dest_doc_admin_info = \App\Models\Admin::select('client_id')->where('id', '=', $dest_assign_client_id)->first();
            $dest_doc_client_unique_id = $dest_doc_admin_info['client_id'] ?? '';

            if ($source_doc_client_unique_id !== '' && $dest_doc_client_unique_id !== '') {
                $sourcePath = $source_doc_client_unique_id.'/conversion_email_fetch/'.($requestData['mail_type'] ?? '').'/'.$source_doc_myfile;
                $destinationPath = $dest_doc_client_unique_id.'/conversion_email_fetch/'.($requestData['mail_type'] ?? '').'/'.$source_doc_myfile;

                try {
                    if (Storage::disk('s3')->exists($sourcePath)) {
                        Storage::disk('s3')->copy($sourcePath, $destinationPath);
                        Storage::disk('s3')->delete($sourcePath);
                    }
                } catch (\Exception $e) {
                    Log::error('Error copying S3 object in reassiginboxemail: ' . $e->getMessage());
                }
            }

            $upd_doc_info = \App\Models\Document::find($uploaded_doc_id);
            if ($upd_doc_info) {
                $upd_doc_info->client_id = $dest_assign_client_id;
                $upd_doc_info->user_id = Auth::user()->id;
                $upd_doc_info->client_matter_id = $target_matter_id;
                $upd_doc_info->save();
            }
        }

        $email_log_info->client_id = $dest_assign_client_id;
        $email_log_info->user_id = Auth::user()->id;
        $email_log_info->client_matter_id = $target_matter_id;
        $saved = $email_log_info->save();

        if ($saved) {
            $dest_admin = \App\Models\Admin::select('client_id')->where('id', '=', $dest_assign_client_id)->first();
            $dest_unique_id = $dest_admin['client_id'] ?? '';
            $client_matter_info = $target_matter_id ? \App\Models\ClientMatter::select('client_unique_matter_no')->where('id', '=', $target_matter_id)->first() : null;

            $objs = new \App\Models\ActivitiesLog;
            $objs->client_id = $dest_assign_client_id;
            $objs->created_by = Auth::user()->id;
            $objs->description = $dest_unique_id.'-'.($client_matter_info['client_unique_matter_no'] ?? '');
            $objs->subject = 'Inbox Email Re-assign';
            $objs->task_status = 0;
            $objs->pin = 0;
            $objs->save();

            if ($target_matter_id) {
                ClientMatter::touchRecentActivity((int) $target_matter_id, 'email');
            }

            return redirect()->back()->with('success', 'Inbox email re-assigned successfully');
        }

        return redirect()->back()->with('error', config('constants.server_error'));
    }

    //Re-assign sent email

    public function reassigsentemail(Request $request) {
        $requestData = $request->all();
        $uploaded_doc_id = (int) ($requestData['uploaded_doc_id'] ?? 0);
        $dest_assign_client_id = (int) ($requestData['reassign_sent_client_id'] ?? 0);
        $email_id = (int) ($requestData['memail_id'] ?? 0);
        $target_matter_id = !empty($requestData['reassign_sent_client_matter_id']) ? (int) $requestData['reassign_sent_client_matter_id'] : null;

        if ($dest_assign_client_id <= 0) {
            return redirect()->back()->with('error', 'Destination client ID is required.');
        }

        $email_log_info = \App\Models\EmailLog::find($email_id);
        if (!$email_log_info) {
            return redirect()->back()->with('error', 'Email log not found.');
        }

        $document_info = null;
        if ($uploaded_doc_id > 0) {
            $document_info = \App\Models\Document::select('id','file_name','filetype','myfile','client_id')->where('id', '=', $uploaded_doc_id)->first();
        }

        $source_client_id = (int) ($email_log_info->client_id ?? ($document_info['client_id'] ?? 0));
        if ($source_client_id > 0) {
            $this->ensureCrmRecordAccess($source_client_id);
        }
        $this->ensureCrmRecordAccess($dest_assign_client_id);

        if ($target_matter_id !== null && $target_matter_id > 0) {
            if (!\App\Models\ClientMatter::where('id', $target_matter_id)->where('client_id', $dest_assign_client_id)->exists()) {
                return redirect()->back()->with('error', 'Selected matter does not belong to the destination client.');
            }
        }

        if ($document_info && !empty($document_info->myfile)) {
            $source_doc_client_id = (int) ($document_info->client_id ?: $source_client_id);
            $source_doc_myfile = $document_info->myfile;

            $source_doc_admin_info = \App\Models\Admin::select('client_id')->where('id', '=', $source_doc_client_id)->first();
            $source_doc_client_unique_id = $source_doc_admin_info['client_id'] ?? '';

            $dest_doc_admin_info = \App\Models\Admin::select('client_id')->where('id', '=', $dest_assign_client_id)->first();
            $dest_doc_client_unique_id = $dest_doc_admin_info['client_id'] ?? '';

            if ($source_doc_client_unique_id !== '' && $dest_doc_client_unique_id !== '') {
                $sourcePath = $source_doc_client_unique_id.'/conversion_email_fetch/'.($requestData['mail_type'] ?? '').'/'.$source_doc_myfile;
                $destinationPath = $dest_doc_client_unique_id.'/conversion_email_fetch/'.($requestData['mail_type'] ?? '').'/'.$source_doc_myfile;

                try {
                    if (Storage::disk('s3')->exists($sourcePath)) {
                        Storage::disk('s3')->copy($sourcePath, $destinationPath);
                        Storage::disk('s3')->delete($sourcePath);
                    }
                } catch (\Exception $e) {
                    Log::error('Error copying S3 object in reassigsentemail: ' . $e->getMessage());
                }
            }

            $upd_doc_info = \App\Models\Document::find($uploaded_doc_id);
            if ($upd_doc_info) {
                $upd_doc_info->client_id = $dest_assign_client_id;
                $upd_doc_info->user_id = Auth::user()->id;
                $upd_doc_info->client_matter_id = $target_matter_id;
                $upd_doc_info->save();
            }
        }

        $email_log_info->client_id = $dest_assign_client_id;
        $email_log_info->user_id = Auth::user()->id;
        $email_log_info->client_matter_id = $target_matter_id;
        $saved = $email_log_info->save();

        if ($saved) {
            $client_matter_info = $target_matter_id ? \App\Models\ClientMatter::select('client_unique_matter_no')->where('id', '=', $target_matter_id)->first() : null;

            $matterRef = $client_matter_info['client_unique_matter_no'] ?? '';
            ClientActivity::log(
                $dest_assign_client_id,
                EmailTimelineActivity::subjectAssigned(
                    (string) ($email_log_info->subject ?: 'Email'),
                    $matterRef !== '' ? $matterRef : null
                ),
                ClientActivity::TYPE_EMAIL,
                EmailTimelineActivity::descriptionFrom((string) ($email_log_info->from_mail ?: 'Unknown')),
                ['source' => 'crm_emails', 'use_for' => $target_matter_id ? 'matter' : null]
            );

            if ($target_matter_id) {
                ClientMatter::touchRecentActivity((int) $target_matter_id, 'email');
            }

            return redirect()->back()->with('success', 'Sent email re-assigned successfully');
        }

        return redirect()->back()->with('error', config('constants.server_error'));
    }

    // Fetch active matters for one client/lead (assign email, reassign, compose helpers).
    public function listAllMattersWRTSelClient(Request $request)
    {
        $clientRecordId = $this->resolveClientRecordIdForMatterListing($request->input('client_id'));
        if ($clientRecordId === null) {
            return response()->json([
                'status' => false,
                'message' => 'Client not found.',
                'clientMatetrs' => [],
            ]);
        }

        $clientMatetrs = ClientMatter::query()
            ->activeForClientPicker($clientRecordId)
            ->leftJoin('matters', 'client_matters.sel_matter_id', '=', 'matters.id')
            ->select(
                'client_matters.id',
                'matters.title',
                'client_matters.client_unique_matter_no'
            )
            ->orderByDesc('client_matters.updated_at')
            ->get();

        $recordType = (string) (Admin::query()->where('id', $clientRecordId)->value('type') ?? 'client');

        return response()->json([
            'status' => $clientMatetrs->isNotEmpty(),
            'message' => $clientMatetrs->isNotEmpty()
                ? 'Client matter is successfully fetched.'
                : 'No matters found for this client.',
            'clientMatetrs' => $clientMatetrs,
            'record_type' => $recordType,
            'allows_filing_without_matter' => app(\App\Services\EmailMatchingService::class)
                ->allowsFilingWithoutMatter($clientRecordId),
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, private')
            ->header('Pragma', 'no-cache');
    }

    /**
     * Resolve admins.id from AJAX payload (numeric id or public client_id ref).
     */
    private function resolveClientRecordIdForMatterListing(mixed $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_numeric($raw)) {
            $id = (int) $raw;
            if ($id < 1) {
                return null;
            }

            $exists = Admin::query()
                ->where('id', $id)
                ->whereIn('type', ['client', 'lead'])
                ->exists();

            return $exists ? $id : null;
        }

        $ref = trim((string) $raw);
        if ($ref === '') {
            return null;
        }

        $id = Admin::query()
            ->where('client_id', $ref)
            ->whereIn('type', ['client', 'lead'])
            ->value('id');

        return $id ? (int) $id : null;
    }


    public function checkEmail(Request $request)
    {
        $actor = Auth::guard('admin')->user() ?: Auth::user();
        if (!$actor) {
            return response()->json(['status' => 'available']);
        }

        $email = trim((string) $request->input('email'));
        if ($email === '') {
            return response()->json(['status' => 'available']);
        }

        $query = Admin::query()
            ->whereIn('type', ['client', 'lead'])
            ->where(function ($q) use ($email) {
                $q->where('email', $email)
                    ->orWhereIn('id', DB::table('client_emails')->where('email', $email)->select('client_id'));
            });
        StaffClientVisibility::restrictAdminEloquentQuery($query);

        if ($query->exists()) {
            return response()->json(['status' => 'exists']);
        } else {
            return response()->json(['status' => 'available']);
        }
    }

    public function checkContact(Request $request)
    {
        $actor = Auth::guard('admin')->user() ?: Auth::user();
        if (!$actor) {
            return response()->json(['status' => 'available']);
        }

        $contact = trim((string) $request->input('phone'));
        if ($contact === '') {
            return response()->json(['status' => 'available']);
        }

        $query = Admin::query()
            ->whereIn('type', ['client', 'lead'])
            ->where(function ($q) use ($contact) {
                $q->where('phone', $contact)
                    ->orWhereIn('id', DB::table('client_contacts')->where('phone', $contact)->select('client_id'));
            });
        StaffClientVisibility::restrictAdminEloquentQuery($query);

        if ($query->exists()) {
            return response()->json(['status' => 'exists']);
        } else {
            return response()->json(['status' => 'available']);
        }
    }

    //mail preview click update mail_is_read bit
    public function updatemailreadbit(Request $request){ //dd($request->all());
        if( \App\Models\EmailLog::where('id', $request->mail_report_id)->exists()){
            $emailLogInfo = \App\Models\EmailLog::select('mail_is_read')->where('id', $request->mail_report_id)->first();
            //dd($emailLogInfo);
            if( $emailLogInfo ){
                $email_log_info = \App\Models\EmailLog::find($request->mail_report_id);
                $email_log_info->mail_is_read = true;
                $email_log_info->save();

                $response['status'] 	= 	true;
                $response['message']	=	'Mail is successfully updated';
            } else {
                $response['status'] 	= 	false;
                $response['message']	=	'Please try again';
            }
        } else {
            $response['status'] 	= 	false;
            $response['message']	=	'Please try again';
        }
        echo json_encode($response);
	}

    /**
     * Mark all unread inbox emails as read for a client (optional matter scope).
     */
    public function markAllEmailsRead(Request $request)
    {
        $clientId = $request->input('client_id');
        $clientMatterId = $request->input('client_matter_id');

        if (empty($clientId)) {
            return response()->json([
                'success' => false,
                'message' => 'Client is required.',
                'updated_count' => 0,
            ], 422);
        }

        $this->ensureEmailAccess(
            (int) $clientId,
            ! empty($clientMatterId) ? (int) $clientMatterId : null
        );

        $query = \App\Models\EmailLog::query();
        $this->applyIncomingInboxScope($query);
        $this->applyUnreadEmailScope($query);
        $query->where('client_id', $clientId);

        if (! empty($clientMatterId)) {
            $query->where('client_matter_id', $clientMatterId);
        }

        $updatedCount = (clone $query)->count();

        if ($updatedCount > 0) {
            $query->update(['mail_is_read' => true]);
        }

        return response()->json([
            'success' => true,
            'message' => $updatedCount > 0
                ? ($updatedCount === 1 ? '1 email marked as read.' : $updatedCount . ' emails marked as read.')
                : 'No unread emails to update.',
            'updated_count' => $updatedCount,
        ]);
    }

    /**
     * Mark all unread inbox emails as read for multiple selected clients.
     */
    public function markBulkClientsEmailsRead(Request $request)
    {
        if (! $this->hasClientListModuleAccess()) {
            return response()->json([
                'success' => false,
                'message' => 'You do not have permission to perform this action.',
                'updated_count' => 0,
            ], 403);
        }

        $validated = $request->validate([
            'client_ids' => 'required|array|min:1',
            'client_ids.*' => 'integer|min:1',
        ]);

        $clientIds = array_values(array_unique(array_map('intval', $validated['client_ids'])));

        $query = \App\Models\EmailLog::query();
        $this->applyIncomingInboxScope($query);
        $this->applyUnreadEmailScope($query);
        $query->whereIn('client_id', $clientIds);

        $updatedCount = (clone $query)->count();

        if ($updatedCount > 0) {
            $query->update(['mail_is_read' => true]);
        }

        $clientCount = count($clientIds);
        $message = $updatedCount > 0
            ? ($updatedCount === 1
                ? '1 unread email marked as read for ' . $clientCount . ' selected client(s).'
                : $updatedCount . ' unread emails marked as read for ' . $clientCount . ' selected client(s).')
            : 'No unread emails to update for the selected client(s).';

        return response()->json([
            'success' => true,
            'message' => $message,
            'updated_count' => $updatedCount,
            'client_count' => $clientCount,
        ]);
    }

    //chatgpt enhance message
    public function enhanceMessage(Request $request)
    {
        $request->validate([
            'message' => 'required|string',
        ]);

        try {
            $response = $this->openAiClient->post('chat/completions', [
                'json' => [
                    'model' => 'gpt-3.5-turbo', // or 'gpt-4' if you have access
                    'messages' => [
                        [
                            'role' => 'system',
                            'content' => 'You are a professional email writer. Rewrite the following content in a more professional and polished manner:'
                        ],
                        [
                            'role' => 'user',
                            'content' => $request->message
                        ]
                    ],
                    'temperature' => 0.7,
                    'max_tokens' => 500,
                ],
            ]);

            $result = json_decode($response->getBody(), true);
            $enhancedMessage = $result['choices'][0]['message']['content'];

            return response()->json(['enhanced_message' => $enhancedMessage]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to enhance message: ' . $e->getMessage()], 500);
        }
    }

    // Filter Inbox emails
    /**
     * Delete an email log (email) and its attachments.
     * Allowed when staff has {@see Staff::canDeleteEmailWithAttachments()} (granted by Admin/Super Admin).
     * Accepts DELETE or POST /email-logs/{id}/delete (POST recommended where DELETE is blocked).
     */
    public function deleteEmailLog(Request $request, $id)
    {
        $user = Auth::guard('admin')->user();
        if (! $user instanceof \App\Models\Staff || ! $user->canDeleteEmailWithAttachments()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: You do not have permission to delete emails.',
            ], 403);
        }

        try {
            $emailLog = \App\Models\EmailLog::find($id);
            if (!$emailLog) {
                return response()->json([
                    'success' => false,
                    'message' => 'Email not found.',
                ], 404);
            }

            $logClientId = (int) ($emailLog->client_id ?? 0);
            if ($logClientId <= 0 && ! empty($emailLog->client_matter_id)) {
                $logClientId = (int) \App\Models\ClientMatter::where('id', $emailLog->client_matter_id)->value('client_id');
            }

            if ($logClientId > 0) {
                $this->ensureCrmRecordAccess($logClientId);
            } else {
                if (! ($user instanceof \App\Models\Staff && ($user->canViewSyncedInboxMail() || $user->canSyncInboxEmails() || $user->hasEffectiveSuperAdminPrivileges()))) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Unauthorized: You do not have permission to delete unassigned emails.',
                    ], 403);
                }
            }

            $matterId = $request->input('client_matter_id');
            $clientId = $request->input('client_id');
            if ($matterId !== null && $matterId !== '') {
                if ((int) $emailLog->client_matter_id !== (int) $matterId) {
                    return response()->json([
                        'success' => false,
                        'message' => 'This email does not belong to the open matter.',
                    ], 403);
                }
            } elseif ($clientId !== null && $clientId !== '') {
                if ($logClientId !== (int) $clientId) {
                    return response()->json([
                        'success' => false,
                        'message' => 'This email does not belong to the open client or lead.',
                    ], 403);
                }
            }

            $logClientId = (int) ($emailLog->client_id ?? 0);
            $logMatterId = $emailLog->client_matter_id;
            $attachmentCount = \App\Models\EmailLogAttachment::where('email_log_id', $id)->count();

            $matterRef = null;
            if (!empty($logMatterId)) {
                $matterRef = DB::table('client_matters')
                    ->where('id', $logMatterId)
                    ->value('client_unique_matter_no');
            }

            $snapshot = [
                'subject' => trim((string) ($emailLog->subject ?? '')),
                'from_mail' => (string) ($emailLog->from_mail ?? ''),
                'to_mail' => (string) ($emailLog->to_mail ?? ''),
                'cc' => $emailLog->cc ?? null,
                'mail_type' => $emailLog->mail_type ?? null,
                'record_type' => $emailLog->type ?? null,
            ];

            $staffId = Auth::user()->id ?? Auth::id();

            DB::transaction(function () use ($id, $logClientId, $logMatterId, $matterRef, $staffId, $attachmentCount, $snapshot) {
                DB::table('email_label_email_log')->where('email_log_id', $id)->delete();
                \App\Models\EmailLogAttachment::where('email_log_id', $id)->delete();

                $deletedRows = \App\Models\EmailLog::where('id', $id)->delete();
                if ($deletedRows !== 1) {
                    throw new \RuntimeException('Email log could not be deleted.');
                }

                if ($logClientId <= 0 || !$staffId) {
                    if ($logClientId > 0 && !$staffId) {
                        Log::warning('Email log deleted without activity log: no authenticated staff id', [
                            'email_log_id' => $id,
                            'client_id' => $logClientId,
                        ]);
                    }

                    return;
                }

                $description = $this->buildEmailLogDeletionActivityDescription(
                    (int) $id,
                    $snapshot,
                    $attachmentCount,
                    $matterRef !== null && $matterRef !== '' ? (string) $matterRef : null,
                    $logMatterId !== null ? (int) $logMatterId : null
                );

                $activityAttrs = [
                    'source' => 'crm_emails',
                ];
                if (!empty($logMatterId)) {
                    $activityAttrs['use_for'] = 'matter';
                }
                ClientActivity::log(
                    $logClientId,
                    'Deleted email message',
                    ClientActivity::TYPE_EMAIL,
                    $description,
                    array_merge($activityAttrs, ['created_by' => $staffId])
                );
            });

            return response()->json([
                'success' => true,
                'message' => 'Email deleted successfully.',
            ]);
        } catch (\Exception $e) {
            Log::error('Error deleting email log: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete email: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Hide a marketing or duplicate email from mail lists without deleting the row or its attachments.
     */
    public function removeEmailLog(Request $request, $id)
    {
        $user = Auth::guard('admin')->user();
        if (! $user instanceof Staff) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: You do not have permission to remove emails.',
            ], 403);
        }

        $validated = $request->validate([
            'reason' => 'required|in:marketing,duplicate',
        ]);

        if (! Schema::hasColumn('email_logs', 'removed_at')) {
            return response()->json([
                'success' => false,
                'message' => 'Email removal is not available until the latest database update is applied.',
            ], 500);
        }

        $emailLog = \App\Models\EmailLog::find($id);
        if (! $emailLog) {
            return response()->json([
                'success' => false,
                'message' => 'Email not found.',
            ], 404);
        }

        $logClientId = (int) ($emailLog->client_id ?? 0);
        if ($logClientId <= 0 && ! empty($emailLog->client_matter_id)) {
            $logClientId = (int) \App\Models\ClientMatter::where('id', $emailLog->client_matter_id)->value('client_id');
        }

        $matterId = ! empty($emailLog->client_matter_id) ? (int) $emailLog->client_matter_id : null;
        $mayRemove = $user->canDeleteEmailWithAttachments()
            || ($logClientId > 0 && StaffClientVisibility::canAccessEmails($logClientId, $user, $matterId))
            || ($logClientId <= 0 && StaffClientVisibility::seesAllClientMatters($user));

        if (! $mayRemove) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: You do not have permission to remove emails.',
            ], 403);
        }

        if ($logClientId > 0) {
            $this->ensureCrmRecordAccess($logClientId);
        }

        $requestMatterId = $request->input('client_matter_id');
        $requestClientId = $request->input('client_id');
        if ($requestMatterId !== null && $requestMatterId !== '') {
            if ((int) $emailLog->client_matter_id !== (int) $requestMatterId) {
                return response()->json([
                    'success' => false,
                    'message' => 'This email does not belong to the open matter.',
                ], 403);
            }
        } elseif ($requestClientId !== null && $requestClientId !== '') {
            if ($logClientId !== (int) $requestClientId) {
                return response()->json([
                    'success' => false,
                    'message' => 'This email does not belong to the open client or lead.',
                ], 403);
            }
        }

        if ($emailLog->removed_at !== null) {
            return response()->json([
                'success' => true,
                'message' => 'Email is already removed from the list.',
            ]);
        }

        $reason = (string) $validated['reason'];
        $reasonLabel = $reason === \App\Models\EmailLog::REMOVAL_MARKETING ? 'marketing' : 'duplicate';
        $emailLog->removed_at = now();
        $emailLog->removed_by = (int) $user->id;
        $emailLog->removal_reason = $reason;
        $emailLog->save();

        if ($logClientId > 0) {
            $subject = trim((string) ($emailLog->subject ?? ''));
            $displaySubject = $subject !== '' ? $subject : '(no subject)';
            ClientActivity::log(
                $logClientId,
                'Removed email message',
                ClientActivity::TYPE_EMAIL,
                'Removed as '.$reasonLabel.': '.e($displaySubject),
                array_merge(
                    ['source' => 'crm_emails', 'created_by' => (int) $user->id],
                    $matterId ? ['use_for' => 'matter'] : []
                )
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Email removed from the list.',
        ]);
    }

    public function checkStarClient(Request $request)
    {
        $admin = \App\Models\Admin::find($request->admin_id);

        if (!$admin) {
            return response()->json(['status' => 'error', 'message' => 'Client not found']);
        }

        // is_star_client column dropped Phase 4 - always return not_star
        return response()->json(['status' => 'not_star']);
    }

    //Fetch client matter assignee


    //Delete Personal Doucment Category
    /*public function deletePersonalDocCategory(Request $request)
    {
        $request->validate([
            'id' => 'required|exists:personal_document_types,id',
        ]);

        $category = PersonalDocumentType::findOrFail($request->id);

        // Check if the category is client-generated
        if ($category->client_id !== null) {
            $category->delete();

            return response()->json(['success' => true]);
        }

        return response()->json(['success' => false, 'message' => 'Only client-generated categories can be deleted.']);
    }*/

    /**
     * Store a court hearing for a client matter.
     */
    public function storeCourtHearing(Request $request)
    {
        if ($request->has('reminder_minutes') && $request->input('reminder_minutes') === '') {
            $request->merge(['reminder_minutes' => null]);
        }

        $validated = $request->validate([
            'client_id'         => 'required|integer|exists:admins,id',
            'client_matter_id'  => 'nullable|integer|exists:client_matters,id',
            'court_name'        => 'nullable|string|max:255',
            'case_number'       => 'nullable|string|max:100',
            'judge_name'        => 'nullable|string|max:150',
            'hearing_date'      => 'required|date',
            'hearing_time'      => 'nullable|date_format:H:i',
            'hearing_type'      => 'nullable|string|max:100',
            'notes'             => 'nullable|string|max:5000',
            'status'            => 'nullable|string|max:50',
            'reminder_minutes'  => 'nullable|integer|in:60,1440,10080',
        ]);

        $this->ensureCourtHearingAccess((int) $validated['client_id'], isset($validated['client_matter_id']) ? (int) $validated['client_matter_id'] : null);

        $hearing = \App\Models\ClientCourtHearing::create([
            'client_id'        => $validated['client_id'],
            'client_matter_id' => $validated['client_matter_id'] ?? null,
            'court_name'       => $validated['court_name'] ?? null,
            'case_number'      => $validated['case_number'] ?? null,
            'judge_name'       => $validated['judge_name'] ?? null,
            'hearing_date'     => $validated['hearing_date'],
            'hearing_time'     => $validated['hearing_time'] ?? null,
            'hearing_type'     => $validated['hearing_type'] ?? null,
            'notes'            => $validated['notes'] ?? null,
            'status'           => $validated['status'] ?? 'Scheduled',
            'reminder_minutes' => $validated['reminder_minutes'] ?? null,
        ]);

        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'hearing' => $hearing]);
        }
        return redirect()->back()->with('success', 'Court hearing added.');
    }

    public function updateCourtHearing(Request $request, $id)
    {
        $hearing = \App\Models\ClientCourtHearing::findOrFail($id);
        $this->ensureCourtHearingAccess((int) $hearing->client_id, $hearing->client_matter_id ? (int) $hearing->client_matter_id : null);

        if ($request->has('reminder_minutes') && $request->input('reminder_minutes') === '') {
            $request->merge(['reminder_minutes' => null]);
        }

        $validated = $request->validate([
            'client_matter_id' => 'nullable|integer|exists:client_matters,id',
            'court_name'       => 'nullable|string|max:255',
            'case_number'      => 'nullable|string|max:100',
            'judge_name'       => 'nullable|string|max:150',
            'hearing_date'     => 'required|date',
            'hearing_time'     => 'nullable|date_format:H:i',
            'hearing_type'     => 'nullable|string|max:100',
            'notes'            => 'nullable|string|max:5000',
            'status'           => 'nullable|string|max:50',
            'reminder_minutes' => 'nullable|integer|in:60,1440,10080',
        ]);

        $oldDate = $hearing->hearing_date->format('Y-m-d');
        $oldTime = $hearing->hearing_time
            ? substr((string) $hearing->hearing_time, 0, 5)
            : null;
        $nextMatterId = isset($validated['client_matter_id']) ? (int) $validated['client_matter_id'] : null;
        if ($nextMatterId && $nextMatterId !== (int) $hearing->client_matter_id) {
            $this->ensureCourtHearingAccess((int) $hearing->client_id, $nextMatterId);
        }

        $newTime = $validated['hearing_time'] ?? null;
        $newReminder = array_key_exists('reminder_minutes', $validated)
            ? $validated['reminder_minutes']
            : $hearing->reminder_minutes;

        $updateData = [
            'client_matter_id' => $validated['client_matter_id'] ?? null,
            'court_name'       => $validated['court_name'] ?? null,
            'case_number'      => $validated['case_number'] ?? null,
            'judge_name'       => $validated['judge_name'] ?? null,
            'hearing_date'     => $validated['hearing_date'],
            'hearing_time'     => $validated['hearing_time'] ?? null,
            'hearing_type'     => $validated['hearing_type'] ?? null,
            'notes'            => $validated['notes'] ?? null,
            'status'           => $validated['status'] ?? 'Scheduled',
        ];

        if (array_key_exists('reminder_minutes', $validated)) {
            $updateData['reminder_minutes'] = $validated['reminder_minutes'];
        }

        if (
            $validated['hearing_date'] !== $oldDate
            || $newTime !== $oldTime
            || $newReminder != $hearing->reminder_minutes
        ) {
            $updateData['reminder_sms_sent_at'] = null;
        }

        $hearing->update($updateData);
        $hearing->refresh();

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'hearing' => $this->courtHearingJsonPayload($hearing),
            ]);
        }
        return redirect()->back()->with('success', 'Court hearing updated.');
    }

    /**
     * @return array<string, mixed>
     */
    protected function courtHearingJsonPayload(\App\Models\ClientCourtHearing $hearing): array
    {
        return [
            'id'                   => $hearing->id,
            'client_id'            => $hearing->client_id,
            'client_matter_id'     => $hearing->client_matter_id,
            'court_name'           => $hearing->court_name,
            'case_number'          => $hearing->case_number,
            'judge_name'           => $hearing->judge_name,
            'hearing_date'         => $hearing->hearing_date?->format('Y-m-d'),
            'hearing_time'         => $hearing->hearing_time
                ? substr((string) $hearing->hearing_time, 0, 5)
                : null,
            'hearing_type'         => $hearing->hearing_type,
            'notes'                => $hearing->notes,
            'status'               => $hearing->status,
            'reminder_minutes'     => $hearing->reminder_minutes,
            'reminder_sms_sent_at' => $hearing->reminder_sms_sent_at?->toIso8601String(),
        ];
    }

    private function viewerMaySeeEmailClient($staff, int $clientId): bool
    {
        if ($clientId <= 0) {
            return false;
        }

        if (! $staff instanceof \App\Models\Staff) {
            return true;
        }

        return $staff->canViewAllSyncedInboxMail()
            || \App\Support\StaffClientVisibility::canAccessClientOrLead($clientId, $staff);
    }

    private function concealEmailClientLink($email): void
    {
        $email->unsetRelation('client');
        $email->unsetRelation('matter');
        $email->makeHidden(['client_id', 'client_matter_id']);
        $email->client_name = '';
        $email->client_ref = '';
        $email->client_url = '';
        $email->can_unlink_synced_email = false;
    }

    private function ensureCourtHearingAccess(int $clientId, ?int $matterId): void
    {
        if ($matterId && $matterId > 0) {
            $matter = \App\Models\ClientMatter::query()->find($matterId);
            if (! $matter || (int) $matter->client_id !== $clientId) {
                abort(403, 'Unauthorized');
            }
            $this->ensureClientMatterAccess($matter);

            return;
        }

        $this->ensureCrmRecordAccess($clientId);
    }

    public function deleteCourtHearing(Request $request, $id)
    {
        $hearing = \App\Models\ClientCourtHearing::findOrFail($id);
        $this->ensureCourtHearingAccess((int) $hearing->client_id, $hearing->client_matter_id ? (int) $hearing->client_matter_id : null);
        $hearing->delete();

        if ($request->expectsJson()) {
            return response()->json(['success' => true]);
        }
        return redirect()->back()->with('success', 'Court hearing deleted.');
    }

    public function storeLeadMatterFromEdit(Request $request)
    {
        ReleaseSessionLock::forParallelRequests();

        $validated = $request->validate([
            'client_id' => 'required|integer|exists:admins,id',
            'matter_id' => 'required|integer|exists:matters,id',
            'legal_practitioner' => 'nullable|integer|exists:staff,id',
            'person_responsible' => 'nullable|integer|exists:staff,id',
            'person_assisting' => 'nullable|integer|exists:staff,id',
            'office_id' => 'nullable|integer|exists:branches,id',
            'case_detail' => 'nullable|string|max:5000',
            'date_of_incidence' => 'nullable|date',
            'incidence_type' => 'nullable|string|max:255',
            'our_party_role' => 'required|string|max:64',
            'opposing_parties_json' => 'nullable|string|max:65535',
        ]);

        $admin = Admin::query()->find((int) $validated['client_id']);
        if (! $admin || ! $admin->isCrmClientOrLeadSubject()) {
            return response()->json([
                'success' => false,
                'message' => 'Matters can only be added for lead or client records from this form.',
            ], 422);
        }

        if (! StaffClientVisibility::canAccessClientOrLead((int) $admin->id, Auth::user())) {
            return response()->json([
                'success' => false,
                'message' => config('constants.unauthorized'),
            ], 403);
        }

        $matterId = (int) $validated['matter_id'];
        if (! Matter::allowedForClientIsCompany($matterId, (bool) $admin->is_company)) {
            return response()->json([
                'success' => false,
                'message' => 'This matter type is not valid for this record.',
            ], 422);
        }

        $matterRow = Matter::query()->find($matterId);
        $stream = $matterRow && $matterRow->stream
            ? (string) $matterRow->stream
            : 'general';

        $ourRole = MatterStreamHelper::resolvePartyRoleKey($stream, $validated['our_party_role'] ?? '');
        if ($ourRole === null || $ourRole === '') {
            return response()->json([
                'success' => false,
                'message' => 'Our client\'s role is required.',
            ], 422);
        }
        if (! MatterStreamHelper::isValidPartyRole($stream, $ourRole)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid party role for this matter stream.',
            ], 422);
        }

        $opposingParties = [];
        if (! empty($validated['opposing_parties_json'])) {
            try {
                $opposingParties = \App\Support\OpposingPartyHelper::parseJsonPayload((string) $validated['opposing_parties_json']);
            } catch (\InvalidArgumentException $e) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }
        }

        $row = new ClientMatter();
        $row->user_id = Auth::id();
        $row->client_id = (int) $admin->id;
        $row->office_id = $validated['office_id'] ?? optional(Auth::user())->office_id ?? null;
        $row->sel_legal_practitioner = isset($validated['legal_practitioner']) ? (int) $validated['legal_practitioner'] : null;
        $row->sel_person_responsible = isset($validated['person_responsible']) && $validated['person_responsible'] !== ''
            ? (int) $validated['person_responsible']
            : null;
        $row->sel_person_assisting = isset($validated['person_assisting']) && $validated['person_assisting'] !== ''
            ? (int) $validated['person_assisting']
            : null;
        $row->sel_matter_id = $matterId;
        $caseDetail = isset($validated['case_detail']) ? trim((string) $validated['case_detail']) : '';
        $row->case_detail = $caseDetail !== '' ? $caseDetail : null;
        $row->date_of_incidence = $validated['date_of_incidence'] ?? null;
        $incidenceType = isset($validated['incidence_type']) ? trim((string) $validated['incidence_type']) : '';
        $row->incidence_type = $incidenceType !== '' ? $incidenceType : null;
        if (Schema::hasColumn('client_matters', 'our_party_role')) {
            $row->our_party_role = $ourRole;
        }

        $row->client_unique_matter_no = ClientMatter::generateUniqueMatterNumber((int) $admin->id, $matterId);

        $matterType = Matter::find($matterId);
        $workflowId = $matterType && $matterType->workflow_id
            ? $matterType->workflow_id
            : WorkflowStageCatalog::generalWorkflowId();

        if (!$workflowId) {
            $workflowId = \App\Models\Workflow::create([
                'name' => 'General', 'status' => 1,
            ])->id;
        }

        $firstStageId = WorkflowStageCatalog::firstStageIdForWorkflow((int) $workflowId)
            ?? \App\Models\WorkflowStage::orderByRaw('COALESCE(sort_order, id) ASC')->value('id');

        $row->workflow_id = $workflowId;
        $row->workflow_stage_id = $firstStageId;
        $row->matter_status = 1;

        MatterAssigneeDefaults::applyMissingToNewMatter($row);

        if (! $row->workflow_stage_id) {
            $generalWorkflowId = WorkflowStageCatalog::ensureGeneralWorkflowStages();
            if ($generalWorkflowId) {
                $row->workflow_id = $generalWorkflowId;
                $row->workflow_stage_id = WorkflowStageCatalog::firstStageIdForWorkflow($generalWorkflowId);
            }
        }

        if (! $row->workflow_stage_id) {
            return response()->json([
                'success' => false,
                'message' => 'No workflow stages are configured. Ask an administrator to set up matter workflows.',
            ], 422);
        }

        try {
            DB::transaction(function () use ($row, $opposingParties) {
                $row->save();
                \App\Support\OpposingPartyHelper::syncForMatter((int) $row->id, $opposingParties);
            });

            try {
                \App\Support\MatterOtherPartiesHelper::syncConflictPartiesAfterMatterSave(
                    (int) $admin->id,
                    (int) $row->id,
                    $opposingParties
                );
            } catch (\Throwable $e) {
                Log::warning('Conflict party sync after matter create failed', [
                    'client_id' => $admin->id,
                    'client_matter_id' => $row->id,
                    'error' => $e->getMessage(),
                ]);
            }

            try {
                \App\Services\LeadMatterAssignedConversion::applyForAdminId((int) $admin->id);
            } catch (\Throwable $e) {
                Log::warning('Lead auto-conversion after matter create failed', [
                    'client_id' => $admin->id,
                    'client_matter_id' => $row->id,
                    'error' => $e->getMessage(),
                ]);
            }
        } catch (\Throwable $e) {
            report($e);

            $message = 'Could not create matter. Please try again.';
            if (config('app.debug')) {
                $message .= ' (' . $e->getMessage() . ')';
            }

            return response()->json([
                'success' => false,
                'message' => $message,
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Matter ' . $row->client_unique_matter_no . ' created.',
            'matter' => [
                'id' => $row->id,
                'client_unique_matter_no' => $row->client_unique_matter_no,
            ],
            'conflict_warning' => $this->conflictCheckWarningForClient((int) $admin->id, (int) $row->id),
        ]);
    }

    /**
     * Soft warning when client has no Clear/Waived conflict check (or latest is pending/conflict).
     */
    private function conflictCheckWarningForClient(int $clientId, ?int $clientMatterId = null): ?string
    {
        $checkQuery = \App\Models\ClientConflictCheck::where('client_id', $clientId)
            ->forActiveMatter($clientMatterId);

        $hasClearOrWaived = (clone $checkQuery)
            ->whereIn('outcome', ['clear', 'waived'])
            ->exists();

        if (! $hasClearOrWaived) {
            return 'Remember: no conflict check has been recorded as Clear or Waived for this matter. Complete it on Personal Details.';
        }

        $latest = (clone $checkQuery)
            ->orderByDesc('checked_at')
            ->first();

        if ($latest && in_array($latest->outcome, ['pending', 'conflict_found'], true)) {
            return 'Remember: the latest conflict check is "'
                . str_replace('_', ' ', $latest->outcome)
                . '". Review on Personal Details.';
        }

        return null;
    }

    //Convert activity to note
	public function convertActivityToNote(Request $request){
		try {
			// Validate request
			$request->validate([
				'activity_id' => 'required|integer',
				'client_id' => 'required|integer',
				'client_matter_id' => 'required|integer',
				'note_type' => 'required|string'
			]);

			// Get the activity details
			$activity = \App\Models\ActivitiesLog::find($request->activity_id);
			if (!$activity) {
				return response()->json([
					'success' => false,
					'message' => 'Activity not found'
				]);
			}

			// Check if client matter exists
			$clientMatter = \App\Models\ClientMatter::find($request->client_matter_id);
			if (!$clientMatter) {
				return response()->json([
					'success' => false,
					'message' => 'Client matter not found'
				]);
			}

			// Create new note
            $note = new \App\Models\Note;
            $note->client_id = $request->client_id;
            $note->user_id = Auth::user()->id;
            $note->title = 'Matter Discussion';
            $note->description = $request->note_description; // Use processed description
            $note->matter_id = $request->client_matter_id;
            $note->type = 'client';
            $note->task_group = $request->note_type;
            $note->status = 1;
			
			$saved = $note->save();

			if ($saved) {
				// Create activity log for the conversion
				$activityLog = new \App\Models\ActivitiesLog;
				$activityLog->client_id = $request->client_id;
				$activityLog->created_by = Auth::user()->id;
				$activityLog->description = '<span class="text-semi-bold">Activity Converted to Note</span><p>Activity "' . $activity->subject . '" has been converted to a note.</p>';
                $activityLog->subject = 'converted activity to note';
                $activityLog->activity_type = 'activity';
                $activityLog->task_status = 0;
                $activityLog->pin = 0;
                $activityLog->save();

				// Update client matter timestamp
				$clientMatter->updated_at = date('Y-m-d H:i:s');
				$clientMatter->save();

				return response()->json([
					'success' => true,
					'message' => 'Activity successfully converted to note'
				]);
			} else {
				return response()->json([
					'success' => false,
					'message' => 'Failed to save note'
				]);
			}

		} catch (\Exception $e) {
			Log::error('Error converting activity to note: ' . $e->getMessage());
			return response()->json([
				'success' => false,
				'message' => 'An error occurred while converting activity to note'
			]);
		}
	}
	
	//Get client matters for activity conversion
	public function getClientMatters($clientId){
		try {
			if (!\App\Support\StaffClientVisibility::canAccessClientOrLead((int) $clientId, Auth::user())) {
				return response()->json([
					'success' => false,
					'message' => 'Unauthorized access'
				], 403);
			}

			$clientMatters = DB::table('client_matters')
				->leftJoin('matters', 'client_matters.sel_matter_id', '=', 'matters.id')
				->select('client_matters.id', 'client_matters.client_unique_matter_no', 'matters.title', 'client_matters.sel_matter_id')
				->where('client_matters.matter_status', 1)
				->where('client_matters.client_id', $clientId)
				->orderBy('client_matters.id', 'desc');
			\App\Support\MatterScopedAccess::constrainMatterRows($clientMatters, 'client_matters');
			$clientMatters = $clientMatters->get();
			
			$matters = [];
			foreach($clientMatters as $matter){
				$matterName = Matter::displayTitleFromJoinedRow($matter->title ?? null);
				
				$displayName = $matterName . ' - ' . $matter->client_unique_matter_no;
				$matters[] = [
					'id' => $matter->id,
					'display_name' => $displayName,
					'client_unique_matter_no' => $matter->client_unique_matter_no
				];
			}
			
			return response()->json([
				'success' => true,
				'matters' => $matters
			]);
			
		} catch (\Exception $e) {
			Log::error('Error fetching client matters: ' . $e->getMessage());
			return response()->json([
				'success' => false,
				'message' => 'An error occurred while fetching client matters'
			]);
		}
	}


    /**
     * Decode string helper method - consistent with other controllers
     * 
     * @param string|null $string
     * @return string|false
     */
    public function decodeString($string = null)
    {
        if (empty($string)) {
            return false;
        }

        if (is_numeric($string)) {
            return (int) $string;
        }
        
        if (base64_encode(base64_decode($string, true)) === $string) {
            try {
                $decoded = @convert_uudecode(base64_decode($string));
                return ($decoded !== false && $decoded !== '') ? $decoded : $string;
            } catch (\ValueError $e) {
                return $string;
            }
        }
        
        return $string;
    }

    // Service Taken methods REMOVED - client_service_takens table does not exist
    // Model clientServiceTaken.php deleted, table was never created in database
    // Methods removed: createservicetaken(), removeservicetaken(), getservicetaken()
    // Routes removed from routes/clients.php
    // Modals removed from detail.blade.php and companies/detail.blade.php

    /**
     * Change client type (lead to client conversion)
     */
    public function changetype(Request $request,$id = Null, $slug = Null){
        if (! $request->isMethod('post')) {
            return Redirect::to('/clients')->with('error', 'Invalid request method.');
        }

        Log::info('ConvertLeadToClient: changetype called', ['id_raw' => $id, 'slug' => $slug, 'query' => $request->query()]);
        if(isset($id) && !empty($id)) {
            $id = $this->decodeString($id);
            Log::info('ConvertLeadToClient: decoded id', ['decoded_id' => $id]);
            if(Admin::where('id', '=', $id)->whereIn('type', ['client', 'lead'])->exists()) {
                $obj = Admin::find($id);
                $client_type = $obj->type;
                Log::info('ConvertLeadToClient: admin found', ['admin_id' => $id, 'client_type' => $client_type]);
                
                $this->ensureCrmRecordAccess((int) $id);

                if($slug === 'client') {
                    // Cross-check: form client_id must match the URL-encoded id
                    if ((int) ($request['client_id'] ?? 0) !== (int) $id) {
                        Log::warning('ConvertLeadToClient: client_id mismatch', ['url_id' => $id, 'form_client_id' => $request['client_id']]);
                        return Redirect::to('/clients/detail/'.base64_encode(convert_uuencode(@$id)))->with('error', 'Invalid request.');
                    }
                    $matterIdChangetype = (int) ($request['matter_id'] ?? 0);
                    if (! Matter::allowedForClientIsCompany($matterIdChangetype, (bool) $obj->is_company)) {
                        return Redirect::to('/clients/detail/'.base64_encode(convert_uuencode(@$id)))->with('error', 'This matter type is not valid for this client record.');
                    }

                    $obj->type = 'client';
                    $obj->lead_status = 'converted';
                    $obj->status = 'active';
                    if (empty($obj->user_id)) {
                        $obj->user_id = Auth::user()->id;
                    }

                    if (empty($obj->client_id) || empty($obj->client_counter)) {
                        try {
                            $refService = app(\App\Services\ClientReferenceService::class);
                            $reference = $refService->generateClientReference($obj->first_name ?: 'Client');
                            $obj->client_id = $reference['client_id'];
                            $obj->client_counter = $reference['client_counter'];
                        } catch (\Throwable $e) {
                            Log::warning('changetype: failed generating client reference', ['error' => $e->getMessage()]);
                        }
                    }

                    $saved = $obj->save();
                    Log::info('ConvertLeadToClient: admin type updated to client', ['saved' => $saved]);

                    $matter = new ClientMatter();
                    $matter->user_id = $obj->user_id;
                    $matter->client_id = (int) $id;
                    $matter->office_id = $request['office_id'] ?? optional(Auth::user())->office_id ?? null;
                    $matter->sel_legal_practitioner = $request['legal_practitioner'];
                    $matter->sel_person_responsible = $request['person_responsible'];
                    $matter->sel_person_assisting = $request['person_assisting'];
                    $matter->sel_matter_id = $request['matter_id'];
                    Log::info('ConvertLeadToClient: matter payload', [
                        'client_id' => $request['client_id'],
                        'user_id' => $matter->user_id,
                        'matter_id' => $request['matter_id'],
                        'office_id' => $matter->office_id,
                        'legal_practitioner' => $request['legal_practitioner'],
                    ]);

                    $matter->client_unique_matter_no = \App\Models\ClientMatter::generateUniqueMatterNumber((int) $id, (int) $request['matter_id']);
                    Log::info('ConvertLeadToClient: client_unique_matter_no', ['client_unique_matter_no' => $matter->client_unique_matter_no]);

                    $matterType = Matter::find($request['matter_id']);
                    $workflowId = $matterType && $matterType->workflow_id
                        ? $matterType->workflow_id
                        : WorkflowStageCatalog::generalWorkflowId();
                    if (!$workflowId) {
                        $workflowId = \App\Models\Workflow::create(['name' => 'General', 'status' => 1])->id;
                    }
                    $firstStageId = WorkflowStageCatalog::firstStageIdForWorkflow((int) $workflowId)
                        ?? \App\Models\WorkflowStage::orderByRaw('COALESCE(sort_order, id) ASC')->value('id');
                    $matter->workflow_id = $workflowId;
                    $matter->workflow_stage_id = $firstStageId;
                    $matter->matter_status = 1; // Active by default
                    MatterAssigneeDefaults::applyMissingToNewMatter($matter);
                    $matter->save();
                    Log::info('ConvertLeadToClient: matter saved', ['matter_id' => $matter->id]);

                    if($client_type == 'lead'){
                        $activity = new \App\Models\ActivitiesLog;
                        $activity->client_id = $request['client_id'];
                        $activity->created_by = Auth::user()->id;
                        $activity->subject = 'Lead converted to client. Matter '.$matter->client_unique_matter_no. ' created';
                        $activity->description = 'Lead converted to client. Matter '.$matter->client_unique_matter_no. ' created';
                        $activity->activity_type = 'lead_converted';
                        $activity->task_status = 0;
                        $activity->pin = 0;
                        $activity->save();

                        $msg = 'Lead converted to client. Matter '.$matter->client_unique_matter_no. ' created';
                    }  else if($client_type == 'client'){
                        $activity = new \App\Models\ActivitiesLog;
                        $activity->client_id = $request['client_id'];
                        $activity->created_by = Auth::user()->id;
                        $activity->subject = 'Matter '.$matter->client_unique_matter_no. ' created';
                        $activity->description = 'Matter '.$matter->client_unique_matter_no. ' created';
                        $activity->task_status = 0;
                        $activity->pin = 0;
                        $activity->save();

                        $msg = 'Matter '.$matter->client_unique_matter_no. ' created';
                    }
                    // Redirect with matter number in URL
                    $redirectUrl = '/clients/detail/'.base64_encode(convert_uuencode(@$id)).'/'.$matter->client_unique_matter_no;
                    Log::info('ConvertLeadToClient: success, redirecting', ['redirect_url' => $redirectUrl]);
                    return Redirect::to($redirectUrl)->with('success', $msg);
                }
                Log::info('ConvertLeadToClient: redirecting to detail (slug was '.$slug.')');
                return Redirect::to('/clients/detail/'.base64_encode(convert_uuencode(@$id)))->with('success', 'Record Updated successfully');
            } else {
                Log::warning('ConvertLeadToClient: admin not found or wrong type', ['id' => $id]);
                return Redirect::to('/clients')->with('error', 'Clients Not Exist');
            }
        } else {
                Log::warning('ConvertLeadToClient: missing or empty id', ['id' => $id]);
                return Redirect::to('/clients')->with('error', config('constants.unauthorized'));
            }
	}

    /**
     * Convert lead to client only (no new matter - for leads who already have matters)
     */
    public function convertLeadOnly(Request $request)
    {
        $clientId = $request->input('client_id');
        if (empty($clientId)) {
            return redirect()->back()->with('error', 'Client ID is required.');
        }
        $this->ensureCrmRecordAccess((int) $clientId);
        $obj = Admin::where('id', $clientId)->first();
        if (!$obj) {
            return redirect()->back()->with('error', 'Record not found.');
        }
        $typeTrim = trim((string) ($obj->type ?? ''));
        $isLeadRow = ($obj->type === 1)
            || in_array($typeTrim, Lead::LEAD_TYPE_VALUES, true);
        if (!$isLeadRow) {
            return redirect()->back()->with('error', 'Only leads can be converted.');
        }

        if (! ClientMatter::clientHasActiveAssignedMatter((int) $clientId)) {
            $encoded = base64_encode(convert_uuencode((string) $clientId));

            return redirect()->route('clients.edit', $encoded)
                ->with('matter_required_before_convert', true)
                ->with('warning', 'Please assign an active matter before converting this lead to a client.');
        }

        $obj->type = 'client';
        $obj->lead_status = 'converted';
        $obj->status = 'active';
        if (empty($obj->user_id)) {
            $obj->user_id = Auth::user()->id;
        }

        if (empty($obj->client_id) || empty($obj->client_counter)) {
            try {
                $refService = app(\App\Services\ClientReferenceService::class);
                $reference = $refService->generateClientReference($obj->first_name ?: 'Client');
                $obj->client_id = $reference['client_id'];
                $obj->client_counter = $reference['client_counter'];
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('convertLeadOnly: failed generating client reference', ['error' => $e->getMessage()]);
            }
        }

        $obj->save();

        $activity = new \App\Models\ActivitiesLog;
        $activity->client_id = $clientId;
        $activity->created_by = Auth::user()->id;
        $activity->subject = 'Lead converted to client';
        $activity->description = 'Lead converted to client';
        $activity->activity_type = 'lead_converted';
        $activity->task_status = 0;
        $activity->pin = 0;
        $activity->save();

        $firstMatter = \App\Models\ClientMatter::where('client_id', $clientId)->where('matter_status', 1)->orderBy('id')->first();
        $redirectUrl = '/clients/detail/' . base64_encode(convert_uuencode($clientId));
        if ($firstMatter) {
            $redirectUrl .= '/' . $firstMatter->client_unique_matter_no;
        }

        return redirect($redirectUrl)->with('success', 'Lead converted to client.');
    }

    /**
     * Save tags for a client
     * Handles the tag assignment functionality from the client detail modal
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse|\Illuminate\Http\RedirectResponse
     */
    public function save_tag(Request $request)
    {
        $wantsJson = $request->ajax() || $request->wantsJson();

        $request->validate([
            'client_id' => 'required|integer',
            'tag_normal' => 'nullable|array',
            'tag_normal.*' => 'nullable|string|max:255',
            'tag_red' => 'nullable|array',
            'tag_red.*' => 'nullable|string|max:255',
        ]);

        $clientId = (int) $request->input('client_id');
        $normal = ClientTagStorage::normalizeList(array_filter(
            (array) $request->input('tag_normal', []),
            static fn ($v) => $v !== null && $v !== ''
        ));
        $red = ClientTagStorage::normalizeList(array_filter(
            (array) $request->input('tag_red', []),
            static fn ($v) => $v !== null && $v !== ''
        ));

        try {
            $client = Admin::find($clientId);

            if (! $client || ! $client->isCrmClientOrLeadSubject()) {
                if ($wantsJson) {
                    return response()->json(['success' => false, 'message' => 'Client not found'], 404);
                }

                return redirect()->back()->with('error', 'Client not found');
            }

            if (! StaffClientVisibility::canAccessClientOrLead($clientId, Auth::user())) {
                if ($wantsJson) {
                    return response()->json(['success' => false, 'message' => config('constants.unauthorized')], 403);
                }

                return redirect()->back()->with('error', config('constants.unauthorized'));
            }

            $client->tagname = ClientTagStorage::encode($normal, $red);
            $client->save();

            if ($wantsJson) {
                return response()->json(['success' => true, 'message' => 'Tags saved successfully']);
            }

            return redirect()->back()->with('success', 'Tags saved successfully');

        } catch (\Throwable $e) {
            Log::error('Error saving tags: ' . $e->getMessage(), ['exception' => $e]);

            if ($wantsJson) {
                return response()->json(['success' => false, 'message' => 'An error occurred while saving tags'], 500);
            }

            return redirect()->back()->with('error', 'An error occurred while saving tags');
        }
    }

    /**
     * Update office assignment for a matter
     * POST /matters/update-office
     */
    public function updateMatterOffice(Request $request)
    {
        try {
            $this->validate($request, [
                'matter_id' => 'required|exists:client_matters,id',
                'office_id' => 'required|exists:branches,id',
            ]);
            
            $matter = ClientMatter::findOrFail($request->matter_id);
            $oldOffice = $matter->office ? $matter->office->office_name : 'None';
            $newOffice = Branch::findOrFail($request->office_id);
            
            // Update matter
            $matter->office_id = $request->office_id;
            $matter->save();
            
            // Log activity
            $activitySubject = $oldOffice === 'None' 
                ? "assigned matter to {$newOffice->office_name} office"
                : "changed matter office from {$oldOffice} to {$newOffice->office_name}";
            
            if (!empty($request->notes)) {
                $activitySubject .= " - Notes: {$request->notes}";
            }
            
            $activityLog = new ActivitiesLog;
            $activityLog->client_id = $matter->client_id;
            $activityLog->created_by = Auth::id();
            $activityLog->subject = $activitySubject;
            $activityLog->activity_type = 'activity';
            $activityLog->task_status = 0;
            $activityLog->pin = 0;
            $activityLog->save();
            
            return response()->json([
                'success' => true,
                'message' => 'Office assigned successfully',
                'office_name' => $newOffice->office_name,
                'office_id' => $newOffice->id
            ]);
            
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error: ' . implode(', ', $e->errors())
            ], 422);
        } catch (\Exception $e) {
            Log::error('Error updating matter office: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to assign office: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Add appointment (legacy appointment system using Note model)
     * POST /add-appointment
     */
    public function addAppointment(Request $request)
    {
        try {
            $requestData = $request->all();
            
            // Validate required fields
            $validator = Validator::make($requestData, [
                'client_id' => 'required|exists:admins,id',
                'title' => 'required|string|max:255',
                'appoint_date' => 'required|date',
                'appoint_time' => 'required',
                'timezone' => 'required|string',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Combine date and time into datetime
            $appointmentDateTime = $requestData['appoint_date'] . ' ' . $requestData['appoint_time'];
            // Parse the datetime in the user's selected timezone, then convert to UTC for storage
            $followupDateTime = Carbon::createFromFormat('Y-m-d H:i', $appointmentDateTime, $requestData['timezone'])
                ->setTimezone(config('app.timezone', 'UTC'));
            
            // Create appointment as Note record
            $appointment = new Note();
            $appointment->client_id = $requestData['client_id'];
            $appointment->user_id = Auth::id();
            $appointment->title = $requestData['title'];
            $appointment->description = $requestData['description'] ?? '';
            $appointment->action_date = $followupDateTime->toDateTimeString();
            $appointment->type = 'application'; // Legacy appointment type
            $appointment->is_action = 1; // Active action
            $appointment->status = 0; // Incomplete
            $appointment->pin = 0;
            
            // Set assigned_to from invitees if provided
            if (!empty($requestData['invitees'])) {
                $appointment->assigned_to = $requestData['invitees'];
            }
            
            $appointment->save();

            // Log activity
            $activityLog = new ActivitiesLog();
            $activityLog->client_id = $requestData['client_id'];
            $activityLog->created_by = Auth::id();
            $activityLog->subject = 'Appointment created: ' . $requestData['title'];
            $activityLog->description = $requestData['description'] ?? '';
                $activityLog->followup_date = $followupDateTime->toDateTimeString();
                $activityLog->activity_type = 'activity';
                $activityLog->task_status = 0;
                $activityLog->pin = 0;
                $activityLog->save();

            // Return JSON response matching expected format (status instead of success)
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => true,
                    'success' => true, // Also include for compatibility
                    'message' => 'Appointment created successfully'
                ]);
            }

            return redirect()->back()->with('success', 'Appointment created successfully');
            
        } catch (\Exception $e) {
            Log::error('Error creating appointment: ' . $e->getMessage());
            
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => false,
                    'success' => false, // Also include for compatibility
                    'message' => 'Failed to create appointment: ' . $e->getMessage()
                ], 500);
            }
            
            return redirect()->back()->with('error', 'Failed to create appointment: ' . $e->getMessage());
        }
    }

    /**
     * Add booking appointment (new booking system using BookingAppointment model)
     * POST /add-appointment-book
     */
    public function addAppointmentBook(Request $request)
    {
        try {
            $requestData = $request->all();
            
            // Validate required fields
            $crmNoeIds = array_column(config('booking_nature_of_enquiry.crm'), 'id');

            $validator = Validator::make($requestData, [
                'client_id' => 'required|exists:admins,id',
                'noe_id' => ['required', 'integer', Rule::in($crmNoeIds)],
                'service_id' => 'required|string|in:promo_free,paid,paid_extended',
                'appoint_date' => 'required|string', // Accept string format (dd/mm/yyyy), validate after conversion
                'appoint_time' => 'required|string',
                'description' => 'required|string',
                'appointment_details' => 'required|in:phone,in_person,video_call',
                'preferred_language' => 'required|string',
                'inperson_address' => 'required|in:2',
                'send_confirmation_email' => 'nullable|boolean',
                'consultant_id' => 'nullable|integer|exists:appointment_consultants,id',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Validation failed: ' . $validator->errors()->first(),
                    'errors' => $validator->errors()
                ], 422);
            }

            // Get client information
            $client = Admin::findOrFail($requestData['client_id']);
            
            // Validate client has required fields
            $clientName = trim($client->first_name . ' ' . ($client->last_name ?? ''));
            if (empty($clientName)) {
                $clientName = $client->email ?? 'Client ' . $client->id;
            }
            
            $clientEmail = $client->email ?? '';
            if (empty($clientEmail)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Client email is required. Please update client information first.'
                ], 422);
            }
            
            // Form slugs: promo_free -> DB 2 (free 10), paid -> DB 1 ($150/30), paid_extended -> DB 3 ($220/60)
            $product = \App\Support\BookingCatalogue::productBySlug((string) $requestData['service_id']);
            if (!$product) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid service_id.',
                ], 422);
            }
            $serviceId = (int) $product['db_service_id'];
            $durationMinutes = (int) $product['duration_minutes'];
            $amount = (float) $product['price'];

            $noeRow = collect(config('booking_nature_of_enquiry.crm'))->firstWhere('id', (int) $requestData['noe_id']);
            $serviceTypeMapping = $noeRow
                ? ['service_type' => $noeRow['service_type'], 'enquiry_type' => $noeRow['enquiry_type']]
                : ['service_type' => 'Other', 'enquiry_type' => 'general'];

            // Melbourne only
            $location = \App\Support\BookingCatalogue::locationFromInpersonAddress($requestData['inperson_address']);
            $inpersonAddress = \App\Support\BookingCatalogue::inpersonAddressMelbourne();

            // Map meeting type
            $meetingTypeMap = [
                'phone' => 'phone',
                'in_person' => 'in_person',
                'video_call' => 'video',
            ];
            $meetingType = $meetingTypeMap[$requestData['appointment_details']] ?? 'in_person';

            // Parse appointment time - handle different formats
            // Time can be in format "10:00 AM - 10:15 AM" or "10:00 AM" or "10:00:00"
            $timeStr = trim($requestData['appoint_time']);
            
            // Extract start time if in range format (e.g., "10:00 AM - 10:15 AM")
            if (preg_match('/^([0-9]{1,2}:[0-9]{2}\s*(?:AM|PM)?)/i', $timeStr, $matches)) {
                $timeStr = trim($matches[1]);
            }
            
            // Parse time - handle 12-hour format with AM/PM
            try {
                if (preg_match('/(AM|PM)/i', $timeStr)) {
                    // 12-hour format with AM/PM
                    $parsedTime = Carbon::createFromFormat('g:i A', $timeStr);
                    $timeStr = $parsedTime->format('H:i');
                } else {
                    // 24-hour format - extract just HH:MM
                    if (preg_match('/^(\d{1,2}):(\d{2})/', $timeStr, $timeMatches)) {
                        $timeStr = $timeMatches[1] . ':' . $timeMatches[2];
                    }
                }
            } catch (\Exception $e) {
                // If parsing fails, try to extract HH:MM format
                if (preg_match('/^(\d{1,2}):(\d{2})/', $timeStr, $timeMatches)) {
                    $timeStr = $timeMatches[1] . ':' . $timeMatches[2];
                } else {
                    throw new \Exception('Invalid time format: ' . $requestData['appoint_time']);
                }
            }

            // Combine date and time
            $dateStr = $requestData['appoint_date'];
            $timezone = $requestData['timezone'] ?? 'Australia/Melbourne';
            
            // Convert date from dd/mm/yyyy to Y-m-d format if needed
            if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $dateStr, $dateMatches)) {
                // Date is in dd/mm/yyyy format, convert to Y-m-d
                $dateStr = $dateMatches[3] . '-' . $dateMatches[2] . '-' . $dateMatches[1];
            }
            
            try {
                $appointmentDateTime = Carbon::createFromFormat('Y-m-d H:i', $dateStr . ' ' . $timeStr, $timezone)
                    ->setTimezone(config('app.timezone', 'UTC'));
            } catch (\Exception $e) {
                // Try alternative date format
                try {
                    $appointmentDateTime = Carbon::createFromFormat('Y-m-d H:i:s', $dateStr . ' ' . $timeStr . ':00', $timezone)
                        ->setTimezone(config('app.timezone', 'UTC'));
                } catch (\Exception $e2) {
                    throw new \Exception('Invalid date/time format. Date: ' . $requestData['appoint_date'] . ', Time: ' . $timeStr . '. Error: ' . $e2->getMessage());
                }
            }

            // Check for duplicate appointments - prevent booking the same time slot across all clients
            $existingAppointment = BookingAppointment::where('appointment_datetime', $appointmentDateTime)
                ->whereNotIn('status', ['cancelled', 'rescheduled', 'no_show'])
                ->first();

            if ($existingAppointment) {
                return response()->json([
                    'status' => false,
                    'message' => 'The selected time slot already has an appointment booked. Please choose a different time slot.',
                ], 422);
            }

            $consultantAssigner = app(\App\Services\BansalAppointmentSync\ConsultantAssignmentService::class);
            $appointmentDataForConsultant = [
                'noe_id' => $requestData['noe_id'],
                'service_id' => $serviceId,
                'location' => $location,
                'inperson_address' => $inpersonAddress,
                'noe_scheme' => 'crm',
            ];

            $consultant = null;
            if (! empty($requestData['consultant_id'])) {
                $picked = AppointmentConsultant::query()
                    ->where('id', (int) $requestData['consultant_id'])
                    ->where('is_active', true)
                    ->first();
                if (! $picked) {
                    return response()->json([
                        'status' => false,
                        'success' => false,
                        'message' => 'The selected consultant is invalid or inactive.',
                    ], 422);
                }
                $consultant = $picked;
            } else {
                $consultant = $consultantAssigner->assignConsultant($appointmentDataForConsultant);

                if (! $consultant) {
                    Log::warning('No consultant assigned for appointment', [
                        'noe_id' => $requestData['noe_id'],
                        'service_id' => $serviceId,
                        'location' => $location,
                        'inperson_address' => $inpersonAddress,
                    ]);
                }
            }

            if (\App\Support\AjayBookingBlackout::blocks($consultant, $appointmentDateTime)) {
                return response()->json([
                    'status' => false,
                    'success' => false,
                    'message' => \App\Support\AjayBookingBlackout::message(),
                ], 422);
            }

            $specificService = $product['specific_service'];

            // Prepare appointment data for Bansal API
            // Format appointment date and time separately as API expects
            $appointmentDateForApi = $appointmentDateTime->copy()->setTimezone($timezone)->format('Y-m-d');
            
            // Format appointment time - API expects H:i format (without seconds) for validation
            // Extract the time from the parsed datetime in the original timezone
            $appointmentTimeForApi = $appointmentDateTime->copy()->setTimezone($timezone)->format('H:i');
            
            // Format appointment time slot for display (e.g., "1:00 PM-1:15 PM")
            $appointmentTimeSlot = $requestData['appoint_time'];

            // Build payload for Bansal API (matching the expected structure from API error response)
            $bansalApiPayload = [
                'full_name' => $clientName,
                'email' => $clientEmail,
                'phone' => $client->phone ?? '',
                'appointment_date' => $appointmentDateForApi,  // Required: YYYY-MM-DD format
                'appointment_time' => $appointmentTimeForApi, // Required: HH:MM:SS format
                'appointment_datetime' => $appointmentDateTime->copy()->setTimezone($timezone)->format('Y-m-d H:i:s'),
                'duration_minutes' => $durationMinutes,
                'location' => $location,
                'meeting_type' => $meetingType,
                'preferred_language' => $requestData['preferred_language'],
                'specific_service' => $specificService,
                'enquiry_type' => $serviceTypeMapping['enquiry_type'], // Required: use enquiry_type not service_type
                'service_type' => $serviceTypeMapping['service_type'],
                'enquiry_details' => $requestData['description'],
                'is_paid' => false,
                'amount' => $amount,
                'final_amount' => $amount,
                'payment_status' => ($serviceId == 2) ? null : 'pending',
            ];

            // Call Bansal API to create appointment and get real bansal_appointment_id
            $bansalAppointmentId = null;
            $bansalApiError = null;
            
            try {
                $bansalApiClient = app(BansalApiClient::class);
                $bansalApiResponse = $bansalApiClient->createAppointment($bansalApiPayload);
                
                // Extract bansal_appointment_id from API response
                if (isset($bansalApiResponse['data']['id'])) {
                    $bansalAppointmentId = (int) $bansalApiResponse['data']['id'];
                } elseif (isset($bansalApiResponse['data']['appointment_id'])) {
                    $bansalAppointmentId = (int) $bansalApiResponse['data']['appointment_id'];
                } elseif (isset($bansalApiResponse['appointment_id'])) {
                    $bansalAppointmentId = (int) $bansalApiResponse['appointment_id'];
                } else {
                    throw new \Exception('Bansal API did not return appointment ID. Response: ' . json_encode($bansalApiResponse));
                }
                
                Log::info('Appointment created on Bansal website', [
                    'bansal_appointment_id' => $bansalAppointmentId,
                    'client_id' => $client->id,
                    'client_email' => $clientEmail
                ]);
            } catch (\Exception $apiException) {
                $bansalApiError = $apiException->getMessage();
                Log::error('Failed to create appointment on Bansal website via API', [
                    'error' => $bansalApiError,
                    'client_id' => $client->id,
                    'client_email' => $clientEmail,
                    'payload' => $bansalApiPayload,
                    'trace' => $apiException->getTraceAsString()
                ]);
                
                // Slot availability error - do NOT create appointment locally, return error immediately
                $errorLower = strtolower($bansalApiError);
                $isSlotUnavailable = str_contains($errorLower, 'time slot')
                    || (str_contains($errorLower, 'slot') && str_contains($errorLower, 'not available'))
                    || (str_contains($errorLower, 'slot') && (str_contains($errorLower, 'already') || str_contains($errorLower, 'booked') || str_contains($errorLower, 'taken')));
                if ($isSlotUnavailable) {
                    return response()->json([
                        'status' => false,
                        'success' => false,
                        'message' => 'The selected time slot is not available. Please choose a different time slot.',
                    ], 422);
                }

                // If general API call fails (network/timeout), allow local appointment creation with temporary ID
                $bansalAppointmentId = null;
            }

            // If API call failed, use a placeholder ID that indicates manual creation
            // This allows the appointment to exist in CRM while we can retry API sync later
            if ($bansalAppointmentId === null) {
                // Generate temporary ID starting from 2000000 to distinguish from old system
                // This will be replaced when API sync succeeds
                $bansalAppointmentId = 2000000 + (time() % 900000) + mt_rand(1, 99999);
                
                // Ensure uniqueness
                while (BookingAppointment::where('bansal_appointment_id', $bansalAppointmentId)->exists()) {
                    $bansalAppointmentId = 2000000 + (time() % 900000) + mt_rand(1, 99999);
                }
                
                Log::warning('Using temporary bansal_appointment_id due to API failure', [
                    'temporary_id' => $bansalAppointmentId,
                    'api_error' => $bansalApiError,
                    'client_id' => $client->id
                ]);
            }

            $staffActorId = Auth::id();
            $assignedByStaffId = ($staffActorId && Staff::where('id', $staffActorId)->exists())
                ? $staffActorId
                : null;

            // Create booking appointment — paid status only after verified payment checkout
            $appointment = BookingAppointment::create([
                'bansal_appointment_id' => $bansalAppointmentId,
                'order_hash' => null, // No payment for manually created appointments
                
                'client_id' => $client->id,
                'consultant_id' => $consultant ? $consultant->id : null,
                'assigned_by_admin_id' => $assignedByStaffId,
                
                'client_name' => $clientName,
                'client_email' => $clientEmail,
                'client_phone' => $client->phone ?? null,
                'client_timezone' => $requestData['timezone'] ?? 'Australia/Melbourne',
                
                'appointment_datetime' => $appointmentDateTime,
                'timeslot_full' => $requestData['appoint_time'], // Store as provided
                'duration_minutes' => $durationMinutes,
                'location' => $location,
                'inperson_address' => $inpersonAddress,
                'meeting_type' => $meetingType,
                'preferred_language' => $requestData['preferred_language'],
                
                'service_id' => $serviceId,
                'noe_id' => $requestData['noe_id'],
                'noe_scheme' => 'crm',
                'enquiry_type' => $serviceTypeMapping['enquiry_type'],
                'service_type' => $serviceTypeMapping['service_type'],
                'enquiry_details' => $requestData['description'],
                
                'status' => ($serviceId == 2) ? 'confirmed' : 'pending',
                'confirmed_at' => ($serviceId == 2) ? now() : null,
                'is_paid' => false,
                'amount' => $amount,
                'final_amount' => $amount,
                'payment_status' => ($serviceId == 2) ? null : 'pending',
                
                // Boolean fields with default values
                'confirmation_email_sent' => false,
                'reminder_sms_sent' => false,
                
                // Sync status tracking
                'sync_status' => $bansalApiError ? 'error' : 'synced',
                'sync_error' => $bansalApiError,
                'last_synced_at' => $bansalApiError ? null : now(),
                
                'user_id' => Auth::id(),
            ]);

            // Log activity with detailed appointment information
            $this->createActivityLogForBookingAppointment($appointment, $serviceId, $requestData['noe_id']);

            // Send confirmation email unless staff explicitly opted out (checkbox / send_confirmation_email=0).
            // Default true so a missing field still emails the client (CRM booking expectation).
            $confirmationEmailSent = false;
            $confirmationEmailFailed = false;
            $shouldSendConfirmationEmail = $request->boolean('send_confirmation_email', true);
            if ($shouldSendConfirmationEmail) {
                try {
                    $notificationService = app(\App\Services\BansalAppointmentSync\NotificationService::class);
                    $confirmationEmailSent = $notificationService->sendDetailedConfirmationEmail($appointment);
                    $confirmationEmailFailed = !$confirmationEmailSent;
                } catch (\Throwable $e) {
                    $confirmationEmailFailed = true;
                    Log::error('Failed to send appointment confirmation email', [
                        'appointment_id' => $appointment->id,
                        'client_email' => $appointment->client_email,
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString()
                    ]);
                }
            } else {
                Log::info('Appointment confirmation email skipped by staff opt-out', [
                    'appointment_id' => $appointment->id,
                    'client_email' => $appointment->client_email,
                ]);
            }

            // Prepare response message
            if ($bansalApiError) {
                Log::warning('Appointment created locally but Bansal API sync failed', [
                    'appointment_id' => $appointment->id,
                    'bansal_appointment_id' => $bansalAppointmentId,
                    'api_error' => $bansalApiError
                ]);
            }
            $successMessage = 'Appointment booked successfully';
            if ($confirmationEmailFailed) {
                $successMessage = 'Appointment saved, but the confirmation email could not be sent.';
            }

            // Return JSON response matching expected format
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => true,
                    'success' => true,
                    'message' => $successMessage,
                    'bansal_synced' => !$bansalApiError,
                    'bansal_appointment_id' => $bansalAppointmentId
                ]);
            }

            $flashType = $confirmationEmailFailed ? 'warning' : 'success';
            return redirect()->back()->with($flashType, $successMessage);
            
        } catch (\Exception $e) {
            Log::error('Error creating booking appointment: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'request_data' => $request->all()
            ]);
            
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => false,
                    'success' => false,
                    'message' => 'Failed to create appointment: ' . $e->getMessage()
                ], 500);
            }
            
            return redirect()->back()->with('error', 'Failed to create appointment: ' . $e->getMessage());
        }
    }

    /**
     * Get appointments HTML for a client (for AJAX refresh after booking)
     * 
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function getAppointments(Request $request)
    {
        $clientId = $request->input('clientid');

        if (!$clientId || !is_numeric($clientId)) {
            return response()->json(['error' => 'Client ID is required'], 400);
        }

        // Get client
        $client = Admin::find((int) $clientId);
        if (!$client) {
            return response()->json(['error' => 'Client not found'], 404);
        }

        if (!StaffClientVisibility::canAccessClientOrLead((int) $clientId, Auth::guard('admin')->user())) {
            return response()->json(StaffClientVisibility::unauthorizedPayload(), 403);
        }

        // Get appointments for this client
        $appointmentlists = BookingAppointment::where('client_id', $clientId)
            ->orderby('created_at', 'DESC')
            ->get();

        $appointmentlistslast = $appointmentlists->first();
        $appointmentdata = [];

        $html = '<div class="row">
            <div class="col-md-5 appointment_grid_list">';

        $rr = 0;
        foreach ($appointmentlists as $appointmentlist) {
            $admin = Staff::select('id', 'first_name', 'email')
                ->where('id', $appointmentlist->user_id)
                ->first();
            $first_name = $admin->first_name ?? 'N/A';
            $datetime = $appointmentlist->created_at;
            $timeago = \App\Http\Controllers\Controller::time_elapsed_string($datetime);

            // Extract start time from timeslot_full
            $appointmentTime = '';
            if ($appointmentlist->timeslot_full) {
                $timeslotParts = explode(' - ', $appointmentlist->timeslot_full);
                $appointmentTime = trim($timeslotParts[0] ?? '');
            }

            $appointmentdata[$appointmentlist->id] = [
                'title' => $appointmentlist->service_type ?? 'N/A',
                'time' => $appointmentTime,
                'date' => $appointmentlist->appointment_datetime ? date('d D, M Y', strtotime($appointmentlist->appointment_datetime)) : '',
                'description' => htmlspecialchars($appointmentlist->enquiry_details ?? '', ENT_QUOTES, 'UTF-8'),
                'createdby' => substr($first_name, 0, 1),
                'createdname' => $first_name,
                'createdemail' => $admin->email ?? 'N/A',
            ];

            $activeClass = ($rr == 0) ? 'active' : '';
            $appointmentDate = $appointmentlist->appointment_datetime ? date('d/m/Y', strtotime($appointmentlist->appointment_datetime)) : '';

            $html .= '<div class="appointmentdata ' . $activeClass . '" data-id="' . $appointmentlist->id . '">
                <div class="appointment_col">
                    <div class="appointdate">
                        <h5>' . $appointmentDate . '</h5>
                        <p>' . $appointmentTime . '<br>
                        <i><small>' . $timeago . '</small></i></p>
                    </div>
                    <div class="title_desc">
                        <h5>' . htmlspecialchars($appointmentlist->service_type) . '</h5>
                        <p>' . htmlspecialchars($appointmentlist->enquiry_details ?? '') . '</p>
                    </div>
                    <div class="appoint_created">
                        <span class="span_label">Created By:
                        <span>' . substr($first_name, 0, 1) . '</span></span>
                    </div>
                </div>
            </div>';
            
            $rr++;
        }

        $html .= '</div>
            <div class="col-md-7">
                <div class="editappointment">';

        if ($appointmentlistslast) {
            $adminfirst = Staff::select('id', 'first_name', 'email')
                ->where('id', $appointmentlistslast->user_id)
                ->first();
            
            $displayTimeLast = '';
            if ($appointmentlistslast->timeslot_full) {
                $timeslotPartsLast = explode(' - ', $appointmentlistslast->timeslot_full);
                $displayTimeLast = trim($timeslotPartsLast[0] ?? '');
            }
            
            $appointmentDateLast = $appointmentlistslast->appointment_datetime 
                ? date('d D, M Y', strtotime($appointmentlistslast->appointment_datetime)) 
                : '';

            $html .= '<div class="content">
                <h4 class="appointmentname">' . htmlspecialchars($appointmentlistslast->service_type) . '</h4>
                <div class="appitem">
                    <i class="fa-solid fa-clock"></i>
                    <span class="appcontent appointmenttime">' . $displayTimeLast . '</span>
                </div>
                <div class="appitem">
                    <i class="fa-solid fa-calendar"></i>
                    <span class="appcontent appointmentdate">' . $appointmentDateLast . '</span>
                </div>
                <div class="description appointmentdescription">
                    <p>' . htmlspecialchars($appointmentlistslast->enquiry_details ?? '') . '</p>
                </div>
                <div class="created_by">
                    <span class="label">Created By:</span>
                    <div class="createdby">
                        <span class="appointmentcreatedby">' . substr($adminfirst->first_name ?? 'N/A', 0, 1) . '</span>
                    </div>
                    <div class="createdinfo">
                        <a href="" class="appointmentcreatedname">' . htmlspecialchars($adminfirst->first_name ?? 'N/A') . '</a>
                        <p class="appointmentcreatedemail">' . htmlspecialchars($adminfirst->email ?? 'N/A') . '</p>
                    </div>
                </div>
            </div>';
        }

        $html .= '</div>
            </div>
        </div>';

        // Add JavaScript to update window.appointmentData
        $html .= '<script>
            window.appointmentData = ' . json_encode($appointmentdata, JSON_FORCE_OBJECT) . ';
        </script>';

        return $html;
    }

    protected function getNatureOfEnquiryLabelFromConfig(int $noeId): string
    {
        $row = collect(config('booking_nature_of_enquiry.crm'))->firstWhere('id', $noeId);

        return $row['label'] ?? 'Appointment';
    }

    /**
     * Create detailed activity log for booking appointment (manual creation from CRM)
     *
     * @param BookingAppointment $appointment
     * @param int $serviceId
     * @param int $noeId
     * @return void
     */
    protected function createActivityLogForBookingAppointment(BookingAppointment $appointment, int $serviceId, int $noeId): void
    {
        // Determine subject based on service type
        $subject = 'scheduled an appointment';
        $serviceTitle = 'Appointment';
        
        if ($serviceId == 2) {
            $subject = 'scheduled a free appointment';
            $serviceTitle = 'Free Consultation';
        } elseif ($serviceId == 1) {
            $subject = 'scheduled a paid appointment';
            $serviceTitle = 'Standard Consultation';
        } elseif ($serviceId == 3) {
            $subject = 'scheduled a paid appointment';
            $serviceTitle = 'Extended Consultation';
        }

        $enquiryTitle = $this->getNatureOfEnquiryLabelFromConfig($noeId);

        // Format meeting type
        $appointmentDetails = '';
        if ($appointment->meeting_type) {
            $meetingType = strtolower($appointment->meeting_type);
            if ($meetingType === 'in_person') {
                $appointmentDetails = 'In Person';
            } elseif ($meetingType === 'phone') {
                $appointmentDetails = 'Phone';
            } elseif ($meetingType === 'video') {
                $appointmentDetails = 'Video Call';
            }
        }

        // Format appointment date
        $appointmentDate = $appointment->appointment_datetime;
        if ($appointmentDate instanceof Carbon) {
            $activityLogDate = $appointmentDate->format('Y-m-d');
        } elseif ($appointmentDate) {
            $activityLogDate = Carbon::parse($appointmentDate)->format('Y-m-d');
        } else {
            $activityLogDate = date('Y-m-d');
        }
        
        // Format appointment time
        $appointmentTime = $appointment->timeslot_full ?? '';
        if (empty($appointmentTime) && $appointmentDate) {
            if ($appointmentDate instanceof Carbon) {
                $appointmentTime = $appointmentDate->format('h:i A');
            } else {
                $appointmentTime = Carbon::parse($appointmentDate)->format('h:i A');
            }
        }

        // Get location display name
        $locationDisplay = '';
        if ($appointment->location) {
            $locationDisplay = match ($appointment->location) {
                'melbourne' => 'Melbourne',
                'adelaide' => 'Melbourne', // retired office; show Melbourne for Lawyers CRM
                default => ucfirst((string) $appointment->location),
            };
            if ((int) $appointment->service_id === 2) {
                $locationDisplay .= ' — Free Consultation';
            }
        }

        // Build description HTML (matching synced appointment format)
        $description = '<div style="display: -webkit-inline-box;">
                <span style="height: 60px; width: 60px; border: 1px solid rgb(3, 169, 244); border-radius: 50%; display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 2px;overflow: hidden;">
                    <span  style="flex: 1 1 0%; width: 100%; text-align: center; background: rgb(237, 237, 237); border-top-left-radius: 120px; border-top-right-radius: 120px; font-size: 12px;line-height: 24px;">
                        ' . date('d M', strtotime($activityLogDate)) . '
                    </span>
                    <span style="background: rgb(84, 178, 75); color: rgb(255, 255, 255); flex: 1 1 0%; width: 100%; border-bottom-left-radius: 120px; border-bottom-right-radius: 120px; text-align: center;font-size: 12px; line-height: 21px;">
                        ' . date('Y', strtotime($activityLogDate)) . '
                    </span>
                </span>
            </div>
            <div style="display:inline-grid;">
                <span class="text-semi-bold">' . e($enquiryTitle) . '</span> 
                <span class="text-semi-bold">' . e($serviceTitle) . '</span>';
        
        if ($appointmentDetails) {
            $description .= '  <span class="text-semi-bold">' . e($appointmentDetails) . '</span>';
        }
        
        if ($appointment->preferred_language) {
            $description .= '  <span class="text-semi-bold">' . e($appointment->preferred_language) . '</span>';
        }
        
        if ($appointment->enquiry_details) {
            $description .= '  <span class="text-semi-bold">' . e($appointment->enquiry_details) . '</span>';
        }
        
        if ($appointmentTime) {
            $description .= '  <p class="text-semi-light-grey col-v-1">@ ' . e($appointmentTime) . '</p>';
        }
        
        $description .= '</div>';

        // Get client name for subject
        $clientName = '';
        if ($appointment->client_id) {
            // Try to get client name from Admin model (first_name + last_name)
            $client = Admin::where('id', $appointment->client_id)
                ->whereIn('type', ['client', 'lead'])
                ->select('first_name', 'last_name')
                ->first();
            
            if ($client) {
                $clientName = trim(($client->first_name ?? '') . ' ' . ($client->last_name ?? ''));
            }
        }
        
        // Fallback to client_name field if Admin lookup didn't work
        if (empty($clientName) && $appointment->client_name) {
            $clientName = trim($appointment->client_name);
        }

        // Create activity log entry
        ActivitiesLog::create([
            'client_id' => $appointment->client_id,
            'created_by' => Auth::id(),
            'subject' => $subject,
            'description' => $description,
            'activity_type' => 'activity',
            'task_status' => 0,
            'pin' => 0,
        ]);
    }

    /**
     * Export client data to JSON file
     * 
     * @param string $id Encoded client ID
     * @return \Illuminate\Http\Response
     */
    public function export($id)
    {
        try {
            // Decode the client ID
            $clientId = $this->decodeString($id);
            
            if (!$clientId) {
                return redirect()->route('clients.index')
                    ->with('error', 'Invalid client ID.');
            }

            // Check if client exists
            $client = Admin::where('id', $clientId)
                ->whereIn('type', ['client', 'lead'])
                ->first();

            if (!$client) {
                return redirect()->route('clients.index')
                    ->with('error', 'Client not found.');
            }

            if (! StaffClientVisibility::canAccessClientOrLead((int) $clientId, Auth::user())) {
                return redirect()->route('clients.index')
                    ->with('error', config('constants.unauthorized'));
            }

            // Export client data
            $exportService = app(ClientExportService::class);
            $exportData = $exportService->exportClient($clientId);

            // Generate filename
            $filename = 'client_export_' . ($client->client_id ?? $clientId) . '_' . date('Y-m-d_His') . '.json';

            // Return JSON file download
            return response()->json($exportData, 200, [
                'Content-Type' => 'application/json',
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        } catch (\Exception $e) {
            Log::error('Client export error: ' . $e->getMessage(), [
                'client_id' => $id,
                'trace' => $e->getTraceAsString()
            ]);

            return redirect()->route('clients.index')
                ->with('error', 'Failed to export client data: ' . $e->getMessage());
        }
    }

    /**
     * Import client data from JSON file
     * 
     * @param Request $request
     * @return \Illuminate\Http\RedirectResponse
     */
    public function import(Request $request)
    {
        try {
            $request->validate([
                'import_file' => [
                    'required',
                    'file',
                    'max:10240', // 10MB
                    function ($attribute, $value, $fail) {
                        $ext = strtolower($value->getClientOriginalExtension());
                        if (! in_array($ext, ['json', 'csv', 'xlsx', 'xls'], true)) {
                            $fail('The file must be a JSON, CSV, or Excel file (.json, .csv, .xlsx, .xls).');
                        }
                    },
                ],
            ]);

            $file = $request->file('import_file');
            $ext = strtolower($file->getClientOriginalExtension());
            $skipDuplicates = $request->has('skip_duplicates');

            if (in_array($ext, ['csv', 'xlsx', 'xls'], true)) {
                $result = app(LeadSpreadsheetImportService::class)->importFromFile($file, $skipDuplicates);

                if ($result['success']) {
                    $message = $result['message'];
                    if (! empty($result['errors'])) {
                        $message .= ' Errors: ' . implode(' ', array_slice($result['errors'], 0, 3));
                    }

                    return redirect()->route('leads.index')->with('success', $message);
                }

                $errorMessage = $result['message'];
                if (! empty($result['errors'])) {
                    $errorMessage .= ' ' . implode(' ', array_slice($result['errors'], 0, 5));
                }

                return redirect()->back()
                    ->withErrors(['import_file' => $errorMessage])
                    ->withInput();
            }

            // Read and parse JSON file
            $jsonContent = file_get_contents($file->getRealPath());
            $importData = json_decode($jsonContent, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                return redirect()->back()
                    ->withErrors(['import_file' => 'Invalid JSON file: ' . json_last_error_msg()])
                    ->withInput();
            }

            // Validate import data structure
            if (!isset($importData['client'])) {
                return redirect()->back()
                    ->withErrors(['import_file' => 'Invalid import file format: missing lead/client data'])
                    ->withInput();
            }

            // Check if lead email is required (email is unique and NOT NULL in admins table)
            if (empty($importData['client']['email'])) {
                return redirect()->back()
                    ->withErrors(['import_file' => 'Lead email is required and cannot be empty'])
                    ->withInput();
            }

            // Check if first_name is required
            if (empty($importData['client']['first_name'])) {
                return redirect()->back()
                    ->withErrors(['import_file' => 'Lead first name is required'])
                    ->withInput();
            }

            // Import as lead (JSON may contain client data; we always create a lead)
            $importData['client']['type'] = 'lead';
            $importService = app(ClientImportService::class);
            $result = $importService->importClient($importData, $skipDuplicates);

            if ($result['success']) {
                $message = 'Lead imported successfully. Lead ID: ' . ($result['client_id_reference'] ?? '');
                return redirect()->route('leads.index')
                    ->with('success', $message);
            } else {
                return redirect()->back()
                    ->withErrors(['import_file' => $result['message']])
                    ->withInput();
            }

        } catch (\Illuminate\Validation\ValidationException $e) {
            return redirect()->back()
                ->withErrors($e->validator)
                ->withInput();
        } catch (\Exception $e) {
            Log::error('Lead import error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);

            return redirect()->back()
                ->withErrors(['import_file' => 'Failed to import lead: ' . $e->getMessage()])
                ->withInput();
        }
    }

    /**
     * Search for contact persons (clients/leads) by email, phone, name, or client ID
     * Used for company contact person selection
     * 
     * Search priority: Phone and Email are primary search fields
     */
    public function searchContactPerson(Request $request)
    {
        $query = $request->input('q', '');
        $excludeId = $request->input('exclude_id'); // Exclude current lead/client being edited
        
        if (strlen($query) < 2) {
            return response()->json(['results' => []]);
        }
        
        // Use ILIKE for PostgreSQL, LIKE for MySQL
        $likeOperator = DB::getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
        
        $results = Admin::where(function($q) use ($query, $likeOperator) {
                // Primary search: Phone and Email (as per requirement)
                $q->where('phone', $likeOperator, "%{$query}%")
                  ->orWhere('email', $likeOperator, "%{$query}%")
                  // Secondary search: Name and Client ID
                  ->orWhere('first_name', $likeOperator, "%{$query}%")
                  ->orWhere('last_name', $likeOperator, "%{$query}%")
                  ->orWhere('client_id', $likeOperator, "%{$query}%");
                
                // For PostgreSQL, use CONCAT with ILIKE
                if (DB::getDriverName() === 'pgsql') {
                    $q->orWhereRaw("CONCAT(first_name, ' ', last_name) ILIKE ?", ["%{$query}%"]);
                } else {
                    // For MySQL, use CONCAT with LIKE
                    $q->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%{$query}%"]);
                }
            })
            ->whereIn('type', ['client', 'lead'])
            ->where(function($q) {
                $q->where('type', 'client')
                  ->orWhere('type', 'lead');
            })
            ->where('is_company', false) // Exclude companies from being contact persons
            ->when($excludeId, function($q) use ($excludeId) {
                $q->where('id', '!=', $excludeId);
            })
            ->select('id', 'first_name', 'last_name', 'email', 'phone', 'client_id', 'type')
            ->tap(function ($q) {
                StaffClientVisibility::restrictAdminEloquentQuery($q);
            })
            ->limit(20)
            ->get()
            ->map(function($person) {
                $fullName = trim($person->first_name . ' ' . $person->last_name);
                // Show phone and email in display text
                $displayText = "{$fullName}";
                if ($person->email) {
                    $displayText .= " ({$person->email})";
                }
                if ($person->phone) {
                    $displayText .= " - {$person->phone}";
                }
                $displayText .= " - {$person->client_id}";
                
                return [
                    'id' => $person->id,
                    'text' => $displayText,
                    'first_name' => $person->first_name,
                    'last_name' => $person->last_name,
                    'email' => $person->email,
                    'phone' => $person->phone,
                    'client_id' => $person->client_id,
                    'type' => $person->type
                ];
            })
            ->values();
        
        return response()->json(['results' => $results]);
    }

    /**
     * Search other-party leads for matter picker (is_other_party = true).
     */
    public function searchOtherParty(Request $request)
    {
        if (! Schema::hasColumn('admins', 'is_other_party')) {
            return response()->json(['results' => []]);
        }

        $query = $request->input('q', '');
        $excludeId = $request->input('exclude_id');

        if (strlen($query) < 2) {
            return response()->json(['results' => []]);
        }

        $likeOperator = DB::getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';

        $selectColumns = ['id', 'first_name', 'last_name', 'email', 'phone', 'client_id', 'type', 'is_company'];
        if (Schema::hasColumn('admins', 'company_name')) {
            $selectColumns[] = 'company_name';
        }

        $builder = Admin::where(function ($q) use ($query, $likeOperator) {
            $q->where('phone', $likeOperator, "%{$query}%")
                ->orWhere('email', $likeOperator, "%{$query}%")
                ->orWhere('first_name', $likeOperator, "%{$query}%")
                ->orWhere('last_name', $likeOperator, "%{$query}%")
                ->orWhere('client_id', $likeOperator, "%{$query}%");

            if (Schema::hasColumn('admins', 'company_name')) {
                $q->orWhere('company_name', $likeOperator, "%{$query}%");
            } else {
                $q->orWhereHas('company', function ($cq) use ($query, $likeOperator) {
                    $cq->where('company_name', $likeOperator, "%{$query}%");
                });
            }

            if (DB::getDriverName() === 'pgsql') {
                $q->orWhereRaw("CONCAT(first_name, ' ', last_name) ILIKE ?", ["%{$query}%"]);
            } else {
                $q->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%{$query}%"]);
            }
        })
            ->whereIn('type', ['client', 'lead'])
            ->where('is_other_party', 1)
            ->where(function ($q) {
                $q->where('is_archived', 0)->orWhereNull('is_archived');
            })
            ->whereNull('is_deleted')
            ->when($excludeId, function ($q) use ($excludeId) {
                $q->where('id', '!=', $excludeId);
            })
            ->select($selectColumns);

        if (! Schema::hasColumn('admins', 'company_name')) {
            $builder->with('company:id,admin_id,company_name');
        }

        $results = $builder
            ->limit(20)
            ->get()
            ->map(function ($person) {
                $companyName = '';
                if (! empty($person->company_name)) {
                    $companyName = trim((string) $person->company_name);
                } elseif ($person->is_company && $person->relationLoaded('company') && $person->company) {
                    $companyName = trim((string) ($person->company->company_name ?? ''));
                }

                $personName = trim($person->first_name . ' ' . $person->last_name);
                if ((bool) ($person->is_company ?? false)) {
                    $fullName = $companyName !== '' ? $companyName : $personName;
                } else {
                    $fullName = $personName !== '' ? $personName : $companyName;
                }

                $displayText = $fullName !== '' ? $fullName : 'Other party';
                if ($person->email) {
                    $displayText .= " ({$person->email})";
                }
                if ($person->phone) {
                    $displayText .= " - {$person->phone}";
                }
                $displayText .= " - {$person->client_id}";

                return [
                    'id' => $person->id,
                    'text' => $displayText,
                    'first_name' => $person->first_name,
                    'last_name' => $person->last_name,
                    'company_name' => $companyName !== '' ? $companyName : null,
                    'is_company' => (bool) ($person->is_company ?? false),
                    'email' => $person->email,
                    'phone' => $person->phone,
                    'client_id' => $person->client_id,
                    'type' => $person->type,
                ];
            });

        return response()->json(['results' => $results]);
    }

    /**
     * Resolve S3 URL for the generated PDF viewer document linked to an email log.
     * Returns empty string when the Document row is missing so the reading pane does
     * not iframe a Laravel 404 page.
     */
    protected function resolveEmailPdfPreviewUrl($email, bool $verifyStorage = false): string
    {
        if (empty($email->pdf_doc_id)) {
            return '';
        }

        // List views skip remote S3 existence checks for maximum performance.
        if (! $verifyStorage) {
            return $this->emailDocumentPreviewUrl((int) $email->pdf_doc_id, embed: true);
        }

        $pdfDoc = null;
        if (is_object($email) && method_exists($email, 'relationLoaded') && $email->relationLoaded('pdfDocument')) {
            $pdfDoc = $email->pdfDocument;
        }
        if (! $pdfDoc) {
            $pdfDoc = \App\Models\Document::find((int) $email->pdf_doc_id);
        }
        if (! $pdfDoc) {
            return '';
        }

        if (! $this->documentFileExistsInStorage($pdfDoc)) {
            return '';
        }

        return $this->emailDocumentPreviewUrl((int) $email->pdf_doc_id, embed: true);
    }

    /**
     * True when the document's stored object exists on the configured S3 disk (cached).
     */
    protected function documentFileExistsInStorage(?\App\Models\Document $document): bool
    {
        if (! $document) {
            return false;
        }

        $myfile = (string) ($document->myfile ?? '');
        if ($myfile === '' || ! str_starts_with($myfile, 'http')) {
            return false;
        }

        $path = ltrim(urldecode((string) parse_url($myfile, PHP_URL_PATH)), '/');
        if ($path === '') {
            return false;
        }

        $bucket = (string) config('filesystems.disks.s3.bucket', '');
        if ($bucket !== '' && str_starts_with($path, $bucket . '/')) {
            $path = substr($path, strlen($bucket) + 1);
        }

        $cacheKey = 'doc_s3_exists_' . $document->id;
        $cached = \Illuminate\Support\Facades\Cache::get($cacheKey);
        if ($cached !== null) {
            return (bool) $cached;
        }

        try {
            $exists = Storage::disk('s3')->exists($path);
        } catch (\Throwable) {
            $exists = false;
        }

        \Illuminate\Support\Facades\Cache::put($cacheKey, $exists, $exists ? 86400 : 300);

        return $exists;
    }

    /**
     * Build an authenticated preview/download URL for an email-linked Document row.
     */
    protected function emailDocumentPreviewUrl(int $documentId, bool $embed = false, bool $download = false): string
    {
        if ($documentId <= 0) {
            return '';
        }

        $params = [];
        if ($embed) {
            $params['embed'] = '1';
        }
        if ($download) {
            $params['download'] = '1';
        }

        $url = url('/documents/preview/' . $documentId);

        return $params === [] ? $url : $url . '?' . http_build_query($params);
    }

    /**
     * Normalize email attachment payload for API responses (no direct S3 URLs).
     */
    protected function formatEmailLogAttachmentForApi(\App\Models\EmailLogAttachment $attachment): array
    {
        return [
            'id' => $attachment->id,
            'mail_report_id' => $attachment->email_log_id,
            'filename' => $attachment->filename,
            'display_name' => $attachment->display_name ?? $attachment->filename,
            'content_type' => $attachment->content_type,
            'file_size' => (int) $attachment->file_size,
            'content_id' => $attachment->content_id,
            'is_inline' => (bool) $attachment->is_inline,
            'description' => $attachment->description,
            'extension' => $attachment->extension,
            'preview_url' => url('/mail-attachments/' . $attachment->id . '/preview'),
            'download_url' => url('/mail-attachments/' . $attachment->id . '/download'),
        ];
    }

    /**
     * Resolve authenticated download URL for the original uploaded .msg document.
     */
    protected function resolveEmailMsgDownloadUrl($email): string
    {
        if (empty($email->uploaded_doc_id)) {
            return '';
        }

        return $this->emailDocumentPreviewUrl((int) $email->uploaded_doc_id, download: true);
    }

    /**
     * HTML description for activities_logs when an email_logs row is deleted from the CRM Emails tab.
     */
    protected function buildEmailLogDeletionActivityDescription(
        int $emailLogId,
        array $snapshot,
        int $attachmentCount,
        ?string $matterReference,
        ?int $matterInternalId
    ): string {
        $h = static function (?string $value): string {
            return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };

        $displaySubject = ($snapshot['subject'] ?? '') !== '' ? $snapshot['subject'] : '(no subject)';
        $direction = $this->humanizeEmailLogMailType($snapshot['mail_type'] ?? null);
        $recordType = strtolower(trim((string) ($snapshot['record_type'] ?? '')));
        $recordLabel = $recordType === 'lead' ? 'Lead' : ($recordType === 'client' ? 'Client' : '');

        $lines = [];
        $lines[] = '<p>Removed an email from the CRM Emails tab.</p>';
        $lines[] = '<p><strong>Email log ID:</strong> ' . $h((string) $emailLogId) . '</p>';

        if ($matterReference !== null && $matterReference !== '') {
            $lines[] = '<p><strong>Matter:</strong> ' . $h($matterReference) . '</p>';
        } elseif ($matterInternalId !== null && $matterInternalId > 0) {
            $lines[] = '<p><strong>Matter ID:</strong> ' . $h((string) $matterInternalId) . '</p>';
        }

        if ($recordLabel !== '') {
            $lines[] = '<p><strong>Record:</strong> ' . $h($recordLabel) . '</p>';
        }

        if ($direction !== '') {
            $lines[] = '<p><strong>Direction:</strong> ' . $h($direction) . '</p>';
        }

        if ($attachmentCount > 0) {
            $lines[] = '<p><strong>Attachments removed:</strong> ' . $h((string) $attachmentCount) . '</p>';
        }

        $lines[] = '<p><strong>Subject:</strong> ' . $h($displaySubject) . '</p>';

        if (($snapshot['from_mail'] ?? '') !== '') {
            $lines[] = '<p><strong>From:</strong> ' . $h($snapshot['from_mail']) . '</p>';
        }
        if (($snapshot['to_mail'] ?? '') !== '') {
            $lines[] = '<p><strong>To:</strong> ' . $h($snapshot['to_mail']) . '</p>';
        }

        $ccLine = $this->formatEmailLogCcForActivityDescription($snapshot['cc'] ?? null);
        if ($ccLine !== null && $ccLine !== '') {
            $maxLen = 600;
            if (strlen($ccLine) > $maxLen) {
                $ccLine = substr($ccLine, 0, $maxLen) . '…';
            }
            $lines[] = '<p><strong>CC:</strong> ' . $h($ccLine) . '</p>';
        }

        return implode('', $lines);
    }

    /**
     * @param mixed $mailType Raw mail_type from email_logs (string or int depending on source)
     */
    protected function humanizeEmailLogMailType($mailType): string
    {
        if ($mailType === null || $mailType === '') {
            return '';
        }
        $s = is_string($mailType) ? strtolower(trim($mailType)) : (string) $mailType;

        if ($s === 'sent' || $s === '1') {
            return 'Sent';
        }
        if ($s === 'inbox' || $s === 'received' || $s === '0') {
            return 'Received';
        }

        return ucfirst($s);
    }

    /**
     * Normalize CC field (string or JSON array) for activity description.
     */
    protected function formatEmailLogCcForActivityDescription($cc): ?string
    {
        if ($cc === null) {
            return null;
        }
        if (is_array($cc)) {
            $flat = [];
            array_walk_recursive($cc, function ($v) use (&$flat) {
                if (is_string($v) && trim($v) !== '') {
                    $flat[] = trim($v);
                }
            });

            return $flat !== [] ? implode(', ', $flat) : null;
        }

        $trimmed = trim((string) $cc);
        if ($trimmed === '') {
            return null;
        }

        if ($trimmed[0] === '[' || $trimmed[0] === '{') {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                return $this->formatEmailLogCcForActivityDescription($decoded);
            }
        }

        return $trimmed;
    }

    public function getEmailSenders(Request $request)
    {
        $client_id = $request->client_id;
        $client_matter_id = $request->client_matter_id;

        $this->ensureEmailAccess(
            (int) $client_id,
            $client_matter_id ? (int) $client_matter_id : null
        );

        $query = \App\Models\EmailLog::where('client_id', $client_id);
        if ($client_matter_id) {
            $query->where('client_matter_id', $client_matter_id);
        }

        $senders = $query->select('from_mail')
                         ->whereNotNull('from_mail')
                         ->where('from_mail', '!=', '')
                         ->distinct()
                         ->pluck('from_mail');

        return response()->json(['success' => true, 'senders' => $senders]);
    }

    public function getParsedEmailHtml($id)
    {
        try {
            $emailLog = \App\Models\EmailLog::findOrFail($id);
            $clientId = (int) ($emailLog->client_id ?? 0);
            if ($clientId <= 0 && ! empty($emailLog->client_matter_id)) {
                $clientId = (int) \App\Models\ClientMatter::where('id', $emailLog->client_matter_id)->value('client_id');
            }

            if ($clientId > 0) {
                $this->ensureEmailAccess(
                    $clientId,
                    ! empty($emailLog->client_matter_id) ? (int) $emailLog->client_matter_id : null
                );
            } else {
                $staff = auth('admin')->user();
                if (! ($staff instanceof \App\Models\Staff && ($staff->canViewSyncedInboxMail() || $staff->canSyncInboxEmails() || $staff->hasEffectiveSuperAdminPrivileges()))) {
                    return response()->json([
                        'success' => false,
                        'error' => 'Unauthorized access to email log'
                    ], 403);
                }
            }

            // Prefer stored body / preview so open does not re-call Python for every view.
            $storedHtml = trim((string) ($emailLog->message ?? ''));
            if ($storedHtml !== '' && ! \App\Models\EmailLog::isCalendarPayload($storedHtml)) {
                return response()->json([
                    'success' => true,
                    'html' => $storedHtml,
                    'source' => 'stored',
                ]);
            }

            $storedPreview = trim((string) ($emailLog->text_preview ?? ''));
            if ($storedPreview !== '' && ! \App\Models\EmailLog::isCalendarPayload($storedPreview)) {
                return response()->json([
                    'success' => true,
                    'html' => '<div style="padding:20px;white-space:pre-wrap;">'
                        . e($storedPreview)
                        . '</div>',
                    'source' => 'stored_preview',
                ]);
            }

            // Reuse generated PDF viewer document when available (no re-render).
            $pdfPreviewUrl = $this->resolveEmailPdfPreviewUrl($emailLog, true);
            if ($pdfPreviewUrl !== '') {
                return response()->json([
                    'success' => true,
                    'html' => '<iframe src="' . e($pdfPreviewUrl) . '" title="Email PDF" '
                        . 'style="width:100%;min-height:70vh;border:0;"></iframe>',
                    'source' => 'pdf_document',
                    'pdf_url' => $pdfPreviewUrl,
                ]);
            }

            if (!$emailLog->s3_path) {
                return response()->json(['error' => 'No S3 path found for this email'], 404);
            }

            $s3 = \Illuminate\Support\Facades\Storage::disk('s3');
            if (!$s3->exists($emailLog->s3_path)) {
                return response()->json(['error' => 'File not found in S3'], 404);
            }

            $fileContents = $s3->get($emailLog->s3_path);
            
            // Get original filename or use a default
            $filename = basename($emailLog->s3_path) ?: 'email.msg';

            $pythonServiceUrl = config('services.python.url', env('PYTHON_SERVICE_URL', 'http://127.0.0.1:5002'));
            $appTimezone = config('app.timezone', 'Australia/Melbourne');
            
            $response = null;
            $caughtException = null;

            try {
                $response = \Illuminate\Support\Facades\Http::timeout(90)
                    ->attach('file', $fileContents, $filename)
                    ->post($pythonServiceUrl . '/email/parse-render-pdf?timezone=' . urlencode($appTimezone), [
                        'timezone' => $appTimezone,
                    ]);
            } catch (\Throwable $e) {
                $caughtException = $e;
            }

            $result = null;
            if ($response && $response->successful()) {
                $result = $response->json();
            } else {
                // Try CLI fallback using a temporary file
                try {
                    $cliFallback = app(\App\Services\PythonEmailCliFallback::class);
                    if ($cliFallback->isAvailable()) {
                        $tempPath = tempnam(sys_get_temp_dir(), 'crm_msg_');
                        file_put_contents($tempPath, $fileContents);
                        $uploadedFile = new \Illuminate\Http\UploadedFile(
                            $tempPath,
                            $filename,
                            'application/vnd.ms-outlook',
                            null,
                            true
                        );
                        $cliResult = $cliFallback->parse($uploadedFile, 'parse-render-pdf', false, 90);
                        @unlink($tempPath);
                        if (is_array($cliResult) && (empty($cliResult['error']) || (! isset($cliResult['success']) || $cliResult['success']))) {
                            $result = $cliResult;
                        }
                    }
                } catch (\Throwable $cliErr) {
                    \Illuminate\Support\Facades\Log::warning('ClientsController CLI email parse fallback failed: ' . $cliErr->getMessage());
                }
            }

            if ($result) {
                $html = $result['html_content']
                    ?? $result['html_body']
                    ?? $result['text_preview']
                    ?? $result['text_body']
                    ?? '<div style="padding:20px;">Could not extract email body.</div>';

                // Persist recovered body so later opens skip Python.
                if (is_string($html) && trim($html) !== '' && trim((string) ($emailLog->message ?? '')) === '') {
                    try {
                        $emailLog->message = $html;
                        if (empty($emailLog->text_preview) && ! empty($result['text_preview'])) {
                            $emailLog->text_preview = (string) $result['text_preview'];
                        }
                        $emailLog->save();
                    } catch (\Throwable $persistError) {
                        \Illuminate\Support\Facades\Log::warning('Could not persist recovered email HTML', [
                            'email_log_id' => $emailLog->id,
                            'error' => $persistError->getMessage(),
                        ]);
                    }
                }

                return response()->json(['success' => true, 'html' => $html, 'source' => 'python_fallback']);
            }

            if ($caughtException !== null) {
                return response()->json([
                    'success' => false,
                    'error' => 'Cannot connect to the email processing service at ' . $pythonServiceUrl . '. (' . $caughtException->getMessage() . ')',
                ], 500);
            }

            return response()->json([
                'success' => false, 
                'error' => 'Failed to parse email. Python service returned: ' . ($response ? $response->status() : 'unknown error')
            ], 500);
            
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Dynamic email parse error: ' . $e->getMessage(), ['id' => $id]);
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * Show the Outlook style email interface
     */
    public function outlookEmails()
    {
        return view('crm.emails_outlook');
    }

    /**
     * Fetch all emails across the system for the Outlook view
     */
    public function fetchAllOutlookEmails(Request $request)
    {
        $folder = $request->input('folder', 'inbox'); // inbox, sent, outbox, deleted
        $clientId = $request->input('client_id');
        $clientMatterId = $request->input('client_matter_id');
        $staff = auth('admin')->user();
        $canSyncInbox = $staff instanceof \App\Models\Staff && $staff->canSyncInboxEmails();
        $canViewSyncedInbox = $staff instanceof \App\Models\Staff && $staff->canViewSyncedInboxMail();

        if (empty($clientId) && empty($clientMatterId) && in_array($folder, ['inbox', 'unassigned', 'assigned', 'review'], true) && ! $canViewSyncedInbox) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have permission to view synced inbox emails.',
                    'emails' => [],
                    'total' => 0,
                    'current_page' => 1,
                    'last_page' => 1,
                ], 403);
            }

            return redirect()->back()->with('error', 'You do not have permission to view synced inbox emails.');
        }

        if ($staff instanceof \App\Models\Staff) {
            if (! empty($clientId) && ! \App\Support\StaffClientVisibility::canAccessClientOrLead((int) $clientId, $staff)) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have access to this client or lead.',
                    'emails' => [],
                    'total' => 0,
                    'current_page' => 1,
                    'last_page' => 1,
                ], 403);
            }
            if (! empty($clientMatterId) && \App\Support\MatterScopedAccess::isEnabled()
                && ! \App\Support\MatterScopedAccess::canAccessClientMatter((int) $clientMatterId, $staff)) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have access to this matter.',
                    'emails' => [],
                    'total' => 0,
                    'current_page' => 1,
                    'last_page' => 1,
                ], 403);
            }
        }

        $search = $request->input('search');
        $labelId = $request->input('label_id');
        if (! empty($labelId)) {
            $systemFolderLabel = \App\Models\EmailLabel::query()
                ->whereKey($labelId)
                ->where('type', 'system')
                ->first(['id', 'name']);
            if ($systemFolderLabel) {
                $systemFolder = strtolower(trim((string) $systemFolderLabel->name));
                if ($systemFolder === 'inbox' || $systemFolder === 'sent') {
                    $folder = $systemFolder;
                    $labelId = null;
                }
            }
        }
        $senderFilter = $request->input('sender_filter');
        $sendStatusFilter = $request->input('send_status', '');
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');
        $allowedPerPage = [10, 20, 50, 100, 200, 500];
        $perPage = (int) $request->input('per_page', 20);
        if (! in_array($perPage, $allowedPerPage, true)) {
            $perPage = 20;
        }
        $hasSendStatus = \Illuminate\Support\Facades\Schema::hasColumn('email_logs', 'send_status');
        $isGlobalSyncedMailView = empty($clientId) && empty($clientMatterId);
        $isSyncedInboxFolder = $isGlobalSyncedMailView && in_array($folder, ['inbox', 'unassigned', 'assigned', 'review'], true);
        $hasCalendarLinksTable = $isSyncedInboxFolder
            ? false
            : \Illuminate\Support\Facades\Schema::hasTable('email_calendar_links');
        $autoAssignmentReviewItems = [];
        if ($folder === 'review' && $staff instanceof \App\Models\Staff) {
            $autoAssignmentReviewItems = app(\App\Services\EmailSync\AutoAssignmentReviewService::class)
                ->reviewItemsForStaff($staff);
        }

        $page = max(1, (int) $request->input('page', 1));
        // Synced unassigned/assigned lists: include meta on page 1 so client does not need a second roundtrip.
        $includeListMeta = $isSyncedInboxFolder
            ? ($page === 1 || $request->boolean('include_meta') || $request->boolean('meta_only'))
            : ($page === 1 || $request->boolean('include_meta'));
        $metaOnly = $isSyncedInboxFolder && $request->boolean('meta_only');
        $includeSenders = $request->boolean('include_senders');

        // Base query — synced inbox list stays lean (counts only, no attachment/calendar payloads).
        if ($isSyncedInboxFolder) {
            $query = \App\Models\EmailLog::query()
                ->select([
                    'email_logs.id',
                    'email_logs.from_mail',
                    'email_logs.to_mail',
                    'email_logs.cc',
                    'email_logs.bcc',
                    'email_logs.subject',
                    'email_logs.mail_type',
                    'email_logs.mail_body_type',
                    'email_logs.mail_is_read',
                    \Illuminate\Support\Facades\DB::raw('LEFT(email_logs.text_preview, 240) as text_preview'),
                    'email_logs.fetch_mail_sent_time',
                    'email_logs.created_at',
                    'email_logs.client_id',
                    'email_logs.client_matter_id',
                    'email_logs.synced_email_id',
                    'email_logs.sync_assignment_status',
                    'email_logs.sync_source',
                    'email_logs.mailbox_email',
                    'email_logs.uploaded_doc_id',
                    'email_logs.pdf_doc_id',
                    'email_logs.type',
                    'email_logs.send_status',
                    'email_logs.send_error',
                ])
                ->with(['client:id,first_name,last_name,client_id'])
                ->withCount([
                    'attachments as attachments_count' => function ($q) {
                        $q->where(function ($inline) {
                            $inline->where('is_inline', false)->orWhereNull('is_inline');
                        });
                    },
                ]);
        } else {
            $withRelations = [
                'attachments',
                'client:id,first_name,last_name,client_id',
                'matter:id,client_unique_matter_no',
            ];
            if ($hasCalendarLinksTable) {
                $withRelations[] = 'calendarLinks';
            }
            $query = \App\Models\EmailLog::with($withRelations);
            app(\App\Services\Email\ClientEmailListService::class)->applyLeanSelect($query, includeMessage: false);
        }

        // Apply client and matter filter if provided (skip for synced inbox queues — those are global)
        $mailScope = strtolower(trim((string) $request->input('mail_scope', '')));
        $isLeadMailScope = in_array($mailScope, ['lead', 'lead_history'], true)
            || $folder === 'lead_history';
        if (! empty($clientId) && ! $isSyncedInboxFolder) {
            $query->where('client_id', $clientId);
            if ($isLeadMailScope) {
                // Lead-stage mail (and legacy null-matter rows) stays accessible after conversion.
                $query->where(function ($q) {
                    $q->where('type', 'lead')
                        ->orWhereNull('client_matter_id')
                        ->orWhere('client_matter_id', 0);
                });
            } elseif (! empty($clientMatterId)) {
                // Matter mail for this matter, plus client-scoped rows filed without a matter
                // (Outlook add-in / uploads). Lead-stage null-matter mail stays in lead history.
                $query->where(function ($q) use ($clientMatterId) {
                    $q->where(function ($matterOnly) use ($clientMatterId) {
                        $matterOnly->where('client_matter_id', $clientMatterId)
                            ->where(function ($t) {
                                $t->whereNull('type')->orWhere('type', '!=', 'lead');
                            });
                    })->orWhere(function ($clientScoped) {
                        $clientScoped->where(function ($m) {
                            $m->whereNull('client_matter_id')->orWhere('client_matter_id', 0);
                        })->where(function ($t) {
                            $t->whereNull('type')
                                ->orWhere('type', 'client')
                                ->orWhere('type', '');
                        });
                    });
                });
            }
        } elseif (! empty($clientMatterId) && ! $isSyncedInboxFolder) {
            $query->where('client_matter_id', $clientMatterId);
        }

        $selectEmailLogId = (int) $request->input('email_log_id', 0);
        if ($selectEmailLogId > 0) {
            $query->where('email_logs.id', $selectEmailLogId);
        }

        // Apply label filter
        if (!empty($labelId)) {
            $query->whereHas('labels', function($q) use ($labelId) {
                $q->where('email_labels.id', $labelId);
            });
        }

        // Apply sender filter
        if (!empty($senderFilter)) {
            $query->where('from_mail', $senderFilter);
        }

        $mailboxFilter = $request->input('mailbox_filter');
        if (! empty($mailboxFilter) && $isSyncedInboxFolder) {
            if (! ($staff instanceof \App\Models\Staff && $staff->canViewAllSyncedInboxMail())) {
                $mailboxFilter = null;
            }
        }
        if (! empty($mailboxFilter)) {
            if ($isSyncedInboxFolder) {
                \App\Services\EmailSync\IncomingEmailSyncService::applySyncedMailboxListFilter($query, (string) $mailboxFilter);
            } elseif (\Illuminate\Support\Facades\Schema::hasColumn('email_logs', 'mailbox_email')) {
                $query->whereRaw('LOWER(mailbox_email) = ?', [strtolower(trim((string) $mailboxFilter))]);
            }
        }

        // Synced inbox queues: only Super Admin sees all mail.
        // Every other role, including Admin, must be present in To/Cc/Bcc.
        if (empty($clientId) && $isSyncedInboxFolder) {
            $staff = auth('admin')->user();
            if ($staff instanceof \App\Models\Staff) {
                \App\Services\EmailSync\IncomingEmailSyncService::applySyncedInboxVisibilityFilter($query, $staff);
            }
        } elseif (empty($clientId) && \Illuminate\Support\Facades\Schema::hasColumn('email_logs', 'mailbox_email')) {
            $staff = auth('admin')->user();
            if ($staff instanceof \App\Models\Staff) {
                $allowedMailboxes = \App\Services\EmailSync\IncomingEmailSyncService::mailboxAddressesForStaff(
                    (int) $staff->id,
                    $staff->email
                );
                if ($allowedMailboxes !== []) {
                    $query->where(function ($q) use ($allowedMailboxes) {
                        $q->whereNull('mailbox_email')
                            ->orWhereIn('mailbox_email', $allowedMailboxes);
                    });
                }
            }
        }

        // Inbox = all incoming mail (read + unread). On synced mail page, inbox = all Zoho-synced mail.
        if ($folder === 'lead_history') {
            // Lead history is a scope over the client inbox/sent set, not a separate mailbox type.
            $this->applyClientAllMailScope($query, $hasSendStatus);
        } elseif ($folder === 'all' && ! $isGlobalSyncedMailView) {
            $this->applyClientAllMailScope($query, $hasSendStatus);
        } elseif ($folder === 'inbox') {
            if ($isGlobalSyncedMailView) {
                \App\Services\EmailSync\IncomingEmailSyncService::applyAllSyncedInboxScope($query);
                \App\Services\EmailSync\IncomingEmailSyncService::applySyncedMailAvailabilityFloor($query);
            } else {
                $this->applyIncomingInboxScope($query);
            }
        } elseif ($folder === 'sent') {
            $query->where(function ($q) use ($hasSendStatus) {
                $q->where(function ($crm) use ($hasSendStatus) {
                    $crm->where('mail_type', 2);
                    if ($hasSendStatus) {
                        $crm->where(function ($status) {
                            $status->where('send_status', \App\Models\EmailLog::SEND_STATUS_SENT)
                                ->orWhereNull('send_status')
                                ->orWhere('send_status', \App\Models\EmailLog::SEND_STATUS_PENDING);
                        });
                    }
                })->orWhere(function ($sub) {
                    $sub->importedSentMail();
                });
            });
        } elseif ($folder === 'outbox') {
            $query->where('mail_type', 2);
            if ($hasSendStatus) {
                if ($sendStatusFilter === \App\Models\EmailLog::SEND_STATUS_SENT
                    || $sendStatusFilter === \App\Models\EmailLog::SEND_STATUS_FAILED) {
                    $query->where('send_status', $sendStatusFilter);
                } else {
                    $query->whereIn('send_status', [
                        \App\Models\EmailLog::SEND_STATUS_SENT,
                        \App\Models\EmailLog::SEND_STATUS_FAILED,
                        \App\Models\EmailLog::SEND_STATUS_PENDING,
                    ]);
                }
            }
            if (! empty($dateFrom)) {
                $query->whereRaw('DATE(COALESCE(sent_at, failed_at, fetch_mail_sent_time, created_at)) >= ?', [$dateFrom]);
            }
            if (! empty($dateTo)) {
                $query->whereRaw('DATE(COALESCE(sent_at, failed_at, fetch_mail_sent_time, created_at)) <= ?', [$dateTo]);
            }
        } elseif ($folder === 'unread') {
            $this->applyIncomingInboxScope($query);
            $this->applyUnreadEmailScope($query);
        } elseif ($folder === 'deleted') {
            // No easy way to fetch deleted items if they are permanently deleted
            $query->where('id', '<', 0); // Return empty for now
        } elseif ($folder === 'unassigned') {
            \App\Services\EmailSync\IncomingEmailSyncService::applyUnassignedSyncedInboxScope($query);
        } elseif ($folder === 'assigned') {
            if (\Illuminate\Support\Facades\Schema::hasColumn('email_logs', 'sync_assignment_status')) {
                $query->whereIn('sync_assignment_status', ['auto_assigned', 'manual_assigned'])
                    ->whereNotNull('client_id');
                if (\Illuminate\Support\Facades\Schema::hasColumn('email_logs', 'synced_email_id')) {
                    $query->whereNotNull('synced_email_id');
                }
                if ($isGlobalSyncedMailView) {
                    \App\Services\EmailSync\IncomingEmailSyncService::applySyncedMailboxHasZohoPasswordFilter($query);
                    \App\Services\EmailSync\IncomingEmailSyncService::applySyncedMailAvailabilityFloor($query);
                }
            } else {
                $query->where('id', '<', 0);
            }
        } elseif ($folder === 'review') {
            $reviewEmailIds = array_keys($autoAssignmentReviewItems);
            if ($reviewEmailIds === []) {
                $query->where('id', '<', 0);
            } else {
                $query->whereIn('id', $reviewEmailIds);
            }
            if ($isGlobalSyncedMailView) {
                \App\Services\EmailSync\IncomingEmailSyncService::applySyncedMailboxHasZohoPasswordFilter($query);
                \App\Services\EmailSync\IncomingEmailSyncService::applySyncedMailAvailabilityFloor($query);
            }
        }

        if ($staff instanceof \App\Models\Staff) {
            \App\Support\StaffClientVisibility::applyEmailLogLinkedClientVisibilityFilter($query, $staff);
        }

        // Calendar invites / ICS events belong on the calendar, not mail lists.
        \App\Models\EmailLog::applyExcludeCalendarInvitesFromMailLists($query);

        if ($folder === 'all' && ! $isGlobalSyncedMailView) {
            $this->applyClientAllMailDuplicateScope($query);
        }

        // Apply search filter if present
        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('subject', 'like', "%{$search}%")
                  ->orWhere('from_mail', 'like', "%{$search}%")
                  ->orWhere('to_mail', 'like', "%{$search}%")
                  ->orWhere('text_preview', 'like', "%{$search}%");
            });
        }

        // Sort by actual email sent time, user-selectable direction (default: newest first)
        $sortDirection = strtolower($request->input('sort_order', 'desc')) === 'asc' ? 'ASC' : 'DESC';
        // Unassigned/assigned queues: date-only sort (unread-first blocks indexes and slows large lists).
        if (in_array($folder, ['inbox', 'review'], true) && ! $isSyncedInboxFolder) {
            $query->orderByRaw('CASE WHEN (mail_is_read IS NULL OR mail_is_read = ?) THEN 0 ELSE 1 END ASC', [false]);
        } elseif ($folder === 'inbox' && $isSyncedInboxFolder) {
            $query->orderByRaw('CASE WHEN (mail_is_read IS NULL OR mail_is_read = ?) THEN 0 ELSE 1 END ASC', [false]);
        }
        if ($folder === 'outbox' && $hasSendStatus) {
            $query->orderByRaw('COALESCE(sent_at, failed_at, fetch_mail_sent_time, created_at) ' . $sortDirection);
        } elseif ($folder === 'all' && ! $isSyncedInboxFolder) {
            $query->orderByRaw('COALESCE(fetch_mail_sent_time, sent_at, created_at) ' . $sortDirection);
        } else {
            $query->orderByRaw('COALESCE(fetch_mail_sent_time, created_at) ' . $sortDirection);
        }

        if ($metaOnly && $isSyncedInboxFolder && $staff instanceof \App\Models\Staff) {
            $dateSummary = $this->syncedInboxDateSummary(
                $folder,
                $staff,
                ! empty($mailboxFilter) ? (string) $mailboxFilter : null,
                array_keys($autoAssignmentReviewItems)
            );
            $senders = collect();
            if ($includeSenders) {
                $senders = (clone $query)
                    ->setEagerLoads([])
                    ->reorder()
                    ->select('email_logs.from_mail')
                    ->whereNotNull('from_mail')
                    ->where('from_mail', '!=', '')
                    ->distinct()
                    ->limit(300)
                    ->pluck('from_mail');
            }
            $total = (int) ($dateSummary['total'] ?? 0);

            return response()->json([
                'status' => 'success',
                'emails' => [],
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => 1,
                'last_page' => max(1, (int) ceil($total / max(1, $perPage))),
                'has_more' => false,
                'from' => 0,
                'to' => 0,
                'senders' => $senders,
                'unread_count' => 0,
                'date_summary' => $dateSummary,
                'meta_included' => true,
                'meta_only' => true,
            ]);
        }

        // Synced folders always skip COUNT(*); client uses date_summary / has_more.
        if ($isSyncedInboxFolder || ! $includeListMeta) {
            $emails = $query->simplePaginate($perPage, ['*'], 'page', $page);
        } else {
            $emails = $query->paginate($perPage, ['*'], 'page', $page);
        }
        $calendarMergeService = app(\App\Services\Email\EmailCalendarMergeService::class);
        $leanSyncedList = $isSyncedInboxFolder;

        // Prepare preview text and map authenticated document/attachment URLs
        $emails->getCollection()->transform(function ($email) use (
            $calendarMergeService,
            $hasCalendarLinksTable,
            $autoAssignmentReviewItems,
            $staff,
            $canSyncInbox,
            $leanSyncedList
        ) {
            $storedPreview = (string) ($email->getAttributes()['text_preview'] ?? $email->text_preview ?? '');
            $calendarSource = '';
            if (\App\Models\EmailLog::isCalendarPayload($storedPreview)) {
                $calendarSource = $storedPreview;
            }

            $email->is_calendar_invite = $calendarSource !== '';
            $email->is_hearing = \App\Models\EmailLog::isHearingMailListItem($email);
            $email->body_deferred = true;
            if ($email->is_calendar_invite) {
                $inviteSummary = \App\Models\EmailLog::summarizeCalendarPayload($calendarSource);
                $email->message = $inviteSummary;
                $email->text_preview = \App\Models\EmailLog::plainTextPreview($inviteSummary, 100);
            } else {
                $email->message = '';
                $email->text_preview = \App\Models\EmailLog::plainTextPreview($storedPreview, 100);
            }

            $email->to_mail = \App\Models\EmailLog::resolveRecipientDisplay($email->to_mail ?? '', $email->type ?? null);
            $email->cc = \App\Models\EmailLog::resolveRecipientDisplay($email->cc ?? '', $email->type ?? null);
            $email->bcc = \App\Models\EmailLog::resolveRecipientDisplay($email->bcc ?? '', $email->type ?? null);
            $email->send_status = $email->send_status ?? \App\Models\EmailLog::SEND_STATUS_SENT;
            $email->send_error = $email->send_error ?? '';
            $email->sync_assignment_status = $email->sync_assignment_status ?? '';
            $email->is_read = $this->emailLogIsRead($email);
            $email->mailbox_email = $email->mailbox_email ?? '';
            $email->sync_source = $email->sync_source ?? '';
            $email->sync_source_label = \App\Models\EmailLog::syncSourceLabel($email->sync_source ?: null);
            $email->client_name = '';
            $email->client_ref = '';
            $email->client_url = '';
            $email->assignment_review = $autoAssignmentReviewItems[(int) $email->id] ?? null;
            $email->attachments_count = (int) ($email->attachments_count ?? 0);
            $email->has_attachments = $email->attachments_count > 0;

            if ($leanSyncedList) {
                // Unassigned rows have no client; skip visibility lookups and heavy attachment/calendar work.
                $email->can_unlink_synced_email = false;
                if ((int) ($email->client_id ?? 0) > 0 && ! $this->viewerMaySeeEmailClient($staff, (int) $email->client_id)) {
                    $this->concealEmailClientLink($email);
                } elseif ($email->relationLoaded('client') && $email->client) {
                    $email->client_name = trim(($email->client->first_name ?? '') . ' ' . ($email->client->last_name ?? ''));
                    $email->client_ref = (string) ($email->client->client_id ?? '');
                    $email->client_url = url('/clients/detail/' . base64_encode(convert_uuencode((string) $email->client->id)));
                    $email->can_unlink_synced_email = $canSyncInbox;
                }

                $appTimezone = config('app.timezone', 'Australia/Melbourne');
                if ($email->fetch_mail_sent_time) {
                    $email->fetch_mail_sent_time_display = $email->fetch_mail_sent_time
                        ->copy()
                        ->timezone($appTimezone)
                        ->format('d/m/Y h:i a');
                } else {
                    $email->fetch_mail_sent_time_display = null;
                }

                $email->msg_file_url = ! empty($email->uploaded_doc_id)
                    ? $this->resolveEmailMsgDownloadUrl($email)
                    : '';
                $email->msg_preview_url = ! empty($email->uploaded_doc_id)
                    ? $this->emailDocumentPreviewUrl((int) $email->uploaded_doc_id, download: false)
                    : '';
                $email->pdf_file_url = ! empty($email->pdf_doc_id)
                    ? $this->resolveEmailPdfPreviewUrl($email, false)
                    : '';
                $email->pdf_download_url = ! empty($email->pdf_doc_id)
                    ? $this->emailDocumentPreviewUrl((int) $email->pdf_doc_id, download: true)
                    : '';
                $email->pdf_preview_url = ! empty($email->is_calendar_invite) ? '' : $email->pdf_file_url;
                $email->setRelation('attachments', collect());
                $email->calendar = [
                    'has_calendar' => false,
                    'count' => 0,
                    'merged_count' => 0,
                    'pending_count' => 0,
                    'events' => [],
                ];
                $email->has_calendar = false;
                $email->calendar_event_count = 0;
                $email->has_calendar_invite = ! empty($email->is_calendar_invite);

                return $email;
            }

            $linkedClientId = (int) ($email->client_id ?? 0);
            $maySeeClient = $linkedClientId > 0 && $this->viewerMaySeeEmailClient($staff, $linkedClientId);
            $email->can_unlink_synced_email = $maySeeClient
                && $staff instanceof \App\Models\Staff
                && (
                    $canSyncInbox
                    || \App\Support\StaffClientVisibility::canAccessClientOrLead($linkedClientId, $staff)
                );

            if ($linkedClientId > 0 && ! $maySeeClient) {
                $this->concealEmailClientLink($email);
            } elseif ($email->relationLoaded('client') && $email->client) {
                $email->client_name = trim(($email->client->first_name ?? '') . ' ' . ($email->client->last_name ?? ''));
                $email->client_ref = (string) ($email->client->client_id ?? '');
                $email->client_url = url('/clients/detail/' . base64_encode(convert_uuencode((string) $email->client->id)));
            }

            $appTimezone = config('app.timezone', 'Australia/Melbourne');
            if ($email->fetch_mail_sent_time) {
                // copy() so we do not mutate the model attribute before JSON serialisation
                $email->fetch_mail_sent_time_display = $email->fetch_mail_sent_time
                    ->copy()
                    ->timezone($appTimezone)
                    ->format('d/m/Y h:i a');
            } else {
                $email->fetch_mail_sent_time_display = null;
            }

            $email->msg_file_url = $this->resolveEmailMsgDownloadUrl($email);
            $email->pdf_file_url = $this->resolveEmailPdfPreviewUrl($email, false);
            $email->pdf_download_url = ! empty($email->pdf_doc_id)
                ? $this->emailDocumentPreviewUrl((int) $email->pdf_doc_id, download: true)
                : '';
            // Calendar invites must not auto-open the ICS dump PDF in the reading pane.
            $email->pdf_preview_url = ! empty($email->is_calendar_invite) ? '' : $email->pdf_file_url;

            if ($email->relationLoaded('attachments') && $email->attachments) {
                $email->setRelation('attachments', $email->attachments->map(function ($attachment) {
                    $payload = $this->formatEmailLogAttachmentForApi($attachment);
                    foreach ($payload as $key => $value) {
                        $attachment->setAttribute($key, $value);
                    }

                    return $attachment;
                }));
            }

            if ($hasCalendarLinksTable && $email->relationLoaded('calendarLinks')) {
                $links = $email->calendarLinks;
                $count = $links->count();
                if ($count === 0) {
                    $calendarSummary = [
                        'has_calendar' => false,
                        'count' => 0,
                        'merged_count' => 0,
                        'pending_count' => 0,
                        'events' => [],
                    ];
                } else {
                    $mergedCount = $links->where(
                        'status',
                        \App\Models\EmailCalendarLink::STATUS_MERGED
                    )->count();
                    $calendarSummary = [
                        'has_calendar' => true,
                        'count' => $count,
                        'merged_count' => $mergedCount,
                        'pending_count' => $count - $mergedCount,
                        'events' => [],
                    ];
                }
            } elseif ($hasCalendarLinksTable) {
                $calendarSummary = $calendarMergeService->calendarSummaryForEmail($email);
            } else {
                $calendarSummary = [
                    'has_calendar' => false,
                    'count' => 0,
                    'merged_count' => 0,
                    'pending_count' => 0,
                    'events' => [],
                ];
            }
            $email->calendar = $calendarSummary;
            $email->has_calendar = $calendarSummary['has_calendar'];
            $email->calendar_event_count = $calendarSummary['count'];
            $email->has_calendar_invite = ! empty($email->is_calendar_invite)
                || $calendarSummary['has_calendar']
                || $this->emailHasCalendarAttachment($email);

            return $email;
        });

        $threadMatchService = app(\App\Services\EmailSync\ManualUploadThreadMatchService::class);
        if ($leanSyncedList) {
            $threadMatchService->attachMatchesToEmails($emails->getCollection());
        } elseif (! empty($clientId)) {
            $threadMatchService->attachUnassignedMatchesToClientEmails($emails->getCollection());
        }

        // Meta (senders / unread / date buckets) — synced folders load this via meta_only separately.
        $senders = collect();
        $unreadCount = 0;
        $dateSummary = null;

        if ($includeListMeta && ! $isSyncedInboxFolder) {
            $sendersQuery = \App\Models\EmailLog::where('mail_type', 1)
                ->whereNotNull('from_mail')
                ->where('from_mail', '!=', '');

            if (! empty($clientId)) {
                $sendersQuery->where('client_id', $clientId);
            }
            if (! empty($clientMatterId)) {
                $sendersQuery->where('client_matter_id', $clientMatterId);
            }
            if ($folder === 'review') {
                $sendersQuery->whereIn('id', array_keys($autoAssignmentReviewItems));
            }

            $senders = $sendersQuery->distinct()->limit(300)->pluck('from_mail');

            if (! empty($clientId)) {
                $unreadCountQuery = \App\Models\EmailLog::query();
                $this->applyIncomingInboxScope($unreadCountQuery);
                $unreadCountQuery->where('client_id', $clientId);
                $this->applyUnreadEmailScope($unreadCountQuery);
                if (! empty($clientMatterId)) {
                    $unreadCountQuery->where('client_matter_id', $clientMatterId);
                }
                \App\Models\EmailLog::applyExcludeCalendarInvitesFromMailLists($unreadCountQuery);
                $unreadCount = $unreadCountQuery->count();
            }
        }

        $total = method_exists($emails, 'total')
            ? $emails->total()
            : null;
        $lastPage = method_exists($emails, 'lastPage')
            ? $emails->lastPage()
            : null;
        $hasMore = method_exists($emails, 'hasMorePages')
            ? $emails->hasMorePages()
            : ($lastPage !== null ? $page < $lastPage : false);

        if (
            ! $metaOnly
            && $includeListMeta
            && $isSyncedInboxFolder
            && $page === 1
            && $staff instanceof \App\Models\Staff
            && in_array($folder, ['unassigned', 'assigned'], true)
        ) {
            $dateSummary = $this->syncedInboxDateSummary(
                $folder,
                $staff,
                ! empty($mailboxFilter) ? (string) $mailboxFilter : null,
                array_keys($autoAssignmentReviewItems)
            );
            if ($dateSummary !== null && isset($dateSummary['total'])) {
                $total = (int) $dateSummary['total'];
                $lastPage = max(1, (int) ceil($total / max(1, $emails->perPage())));
                $hasMore = $emails->currentPage() < $lastPage;
            }
        }

        return response()->json([
            'status' => 'success',
            'emails' => $emails->items(),
            'total' => $total,
            'per_page' => $emails->perPage(),
            'current_page' => $emails->currentPage(),
            'last_page' => $lastPage,
            'has_more' => $hasMore,
            'from' => $emails->firstItem() ?? 0,
            'to' => $emails->lastItem() ?? 0,
            'senders' => $senders,
            'unread_count' => $unreadCount,
            'date_summary' => $dateSummary,
            'meta_included' => $includeListMeta,
        ]);
    }

    /**
     * Count synced inbox emails by date bucket (today, yesterday, this week, earlier).
     */
    protected function syncedInboxDateSummary(
        string $folder,
        \App\Models\Staff $staff,
        ?string $mailboxFilter = null,
        array $reviewEmailIds = []
    ): array
    {
        $cacheKey = 'synced_inbox_date_summary_' . $folder . '_' . $staff->id . '_' . md5((string) $mailboxFilter . implode(',', $reviewEmailIds));

        return \Illuminate\Support\Facades\Cache::remember($cacheKey, 60, function () use ($folder, $staff, $mailboxFilter, $reviewEmailIds) {
            $empty = [
                'today' => 0,
                'yesterday' => 0,
                'this_week' => 0,
                'earlier' => 0,
                'total' => 0,
            ];

            $query = \App\Models\EmailLog::query();
            \App\Services\EmailSync\IncomingEmailSyncService::applySyncedInboxVisibilityFilter($query, $staff);

            if (! empty($mailboxFilter)) {
                \App\Services\EmailSync\IncomingEmailSyncService::applySyncedMailboxListFilter($query, $mailboxFilter);
            }

            if ($folder === 'unassigned') {
                \App\Services\EmailSync\IncomingEmailSyncService::applyUnassignedSyncedInboxScope($query);
            } elseif ($folder === 'inbox') {
                \App\Services\EmailSync\IncomingEmailSyncService::applyAllSyncedInboxScope($query);
                \App\Services\EmailSync\IncomingEmailSyncService::applySyncedMailAvailabilityFloor($query);
            } elseif ($folder === 'review') {
                if ($reviewEmailIds === []) {
                    return $empty;
                }
                $query->whereIn('id', $reviewEmailIds);
                \App\Services\EmailSync\IncomingEmailSyncService::applySyncedMailboxHasZohoPasswordFilter($query);
                \App\Services\EmailSync\IncomingEmailSyncService::applySyncedMailAvailabilityFloor($query);
            } elseif (\Illuminate\Support\Facades\Schema::hasColumn('email_logs', 'sync_assignment_status')) {
                $query->whereIn('sync_assignment_status', ['auto_assigned', 'manual_assigned'])
                    ->whereNotNull('client_id');
                if (\Illuminate\Support\Facades\Schema::hasColumn('email_logs', 'synced_email_id')) {
                    $query->whereNotNull('synced_email_id');
                }
                \App\Services\EmailSync\IncomingEmailSyncService::applySyncedMailboxHasZohoPasswordFilter($query);
                \App\Services\EmailSync\IncomingEmailSyncService::applySyncedMailAvailabilityFloor($query);
            } else {
                return $empty;
            }

            \App\Models\EmailLog::applyExcludeCalendarInvitesFromMailLists($query);

            $tz = config('app.timezone', 'Australia/Melbourne');
            $now = now()->timezone($tz);
            $todayStart = $now->copy()->startOfDay();
            $yesterdayStart = $todayStart->copy()->subDay();
            $weekStart = $now->copy()->startOfWeek();
            $effective = \App\Services\EmailSync\IncomingEmailSyncService::syncedMailEffectiveDateSql();

            $todayBound = $todayStart->format('Y-m-d H:i:s');
            $yesterdayBound = $yesterdayStart->format('Y-m-d H:i:s');
            $weekBound = $weekStart->format('Y-m-d H:i:s');

            $row = $query->toBase()->selectRaw(
                "COUNT(*) as total,
                SUM(CASE WHEN {$effective} >= ? THEN 1 ELSE 0 END) as today,
                SUM(CASE WHEN {$effective} >= ? AND {$effective} < ? THEN 1 ELSE 0 END) as yesterday,
                SUM(CASE WHEN {$effective} >= ? AND {$effective} < ? THEN 1 ELSE 0 END) as this_week,
                SUM(CASE WHEN {$effective} < ? THEN 1 ELSE 0 END) as earlier",
                [
                    $todayBound,
                    $yesterdayBound,
                    $todayBound,
                    $weekBound,
                    $yesterdayBound,
                    $weekBound,
                ]
            )->first();

            $summary = [
                'today' => (int) ($row->today ?? 0),
                'yesterday' => (int) ($row->yesterday ?? 0),
                'this_week' => (int) ($row->this_week ?? 0),
                'earlier' => (int) ($row->earlier ?? 0),
                'total' => (int) ($row->total ?? 0),
            ];

            if ($folder === 'unassigned') {
                $breakdown = \App\Services\EmailSync\IncomingEmailSyncService::unassignedInboxCountBreakdown(
                    $staff,
                    ! empty($mailboxFilter) ? (string) $mailboxFilter : null
                );
                $summary['unassigned_only_count'] = (int) ($breakdown['unassigned_only_count'] ?? 0);
                $summary['manual_upload_match_count'] = (int) ($breakdown['manual_upload_match_count'] ?? 0);
                $summary['total'] = (int) ($breakdown['total'] ?? $summary['total']);
            }

            return $summary;
        });
    }

    protected function applyIncomingInboxScope($query): void
    {
        $query->where('mail_type', 1)
            ->where(function ($q) {
                $q->where('mail_body_type', 'inbox')
                  ->orWhereNull('mail_body_type');
            })
            ->excludeManualSentUpload();
    }

    /**
     * Client matter mail list: incoming + sent in one folder (excludes global synced inbox).
     */
    protected function applyClientAllMailScope($query, bool $hasSendStatus): void
    {
        $query->where(function ($q) use ($hasSendStatus) {
            $q->where(function ($inbox) {
                $this->applyIncomingInboxScope($inbox);
            })->orWhere(function ($sent) use ($hasSendStatus) {
                $sent->where(function ($crm) use ($hasSendStatus) {
                    $crm->where('mail_type', 2);
                    if ($hasSendStatus) {
                        $crm->where(function ($status) {
                            $status->where('send_status', \App\Models\EmailLog::SEND_STATUS_SENT)
                                ->orWhereNull('send_status')
                                ->orWhere('send_status', \App\Models\EmailLog::SEND_STATUS_PENDING);
                        });
                    }
                })->orWhere(function ($sub) {
                    $sub->importedSentMail();
                });
            });
        });
    }

    /**
     * All-mail folder can surface the same Message-ID as both CRM sent (mail_type 2) and imported/sent copy (mail_type 1).
     * Staff manual .msg/.eml copies stay visible even when the same message is already on the matter.
     */
    protected function applyClientAllMailDuplicateScope($query): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn('email_logs', 'message_id')) {
            return;
        }

        $query->where(function ($keep) {
            $keep->where(function ($manual) {
                \App\Models\EmailLog::constrainStaffManualFileUploadOnMailLists($manual);
            })->orWhereNotExists(function ($sub) {
                $sub->selectRaw('1')
                    ->from('email_logs as el_peer')
                    ->whereColumn('el_peer.client_id', 'email_logs.client_id')
                    ->where(function ($sameMatter) {
                        $sameMatter->whereColumn('el_peer.client_matter_id', 'email_logs.client_matter_id')
                            ->orWhere(function ($bothNull) {
                                $bothNull->whereNull('el_peer.client_matter_id')
                                    ->whereNull('email_logs.client_matter_id');
                            });
                    })
                    ->whereRaw('el_peer.id <> email_logs.id')
                    ->where(function ($sameMessage) {
                        $sameMessage->where(function ($byMessageId) {
                            $byMessageId->whereNotNull('email_logs.message_id')
                                ->where('email_logs.message_id', '!=', '')
                                ->whereColumn('el_peer.message_id', 'email_logs.message_id');
                        })->orWhere(function ($byContent) {
                            $byContent->whereColumn('el_peer.from_mail', 'email_logs.from_mail')
                                ->whereColumn('el_peer.subject', 'email_logs.subject')
                                ->whereRaw(
                                    'ABS(EXTRACT(EPOCH FROM (COALESCE(el_peer.fetch_mail_sent_time, el_peer.created_at) - COALESCE(email_logs.fetch_mail_sent_time, email_logs.created_at)))) <= 120'
                                );
                        });
                    })
                    ->where(function ($peerPreferred) {
                        $peerPreferred->where(function ($sentWins) {
                            $sentWins->where(function ($elPeerIsSent) {
                                $elPeerIsSent->where('el_peer.mail_type', 2)
                                    ->orWhere('el_peer.mail_body_type', 'sent');
                            })->where(function ($elCurrentNotSent) {
                                $elCurrentNotSent->where('email_logs.mail_type', '!=', 2)
                                    ->where('email_logs.mail_body_type', '!=', 'sent');
                            });
                        })->orWhere(function ($tieBreaker) {
                            $tieBreaker->where(function ($sameSentStatus) {
                                $sameSentStatus->where(function ($bothSent) {
                                    $bothSent->where(function ($p) {
                                        $p->where('el_peer.mail_type', 2)->orWhere('el_peer.mail_body_type', 'sent');
                                    })->where(function ($c) {
                                        $c->where('email_logs.mail_type', 2)->orWhere('email_logs.mail_body_type', 'sent');
                                    });
                                })->orWhere(function ($neitherSent) {
                                    $neitherSent->where(function ($p) {
                                        $p->where('el_peer.mail_type', '!=', 2)->where('el_peer.mail_body_type', '!=', 'sent');
                                    })->where(function ($c) {
                                        $c->where('email_logs.mail_type', '!=', 2)->where('email_logs.mail_body_type', '!=', 'sent');
                                    });
                                });
                            })->whereColumn('el_peer.id', '<', 'email_logs.id');
                        });
                    })
                    ->whereNot(function ($peerManual) {
                        \App\Models\EmailLog::constrainStaffManualFileUploadOnMailLists($peerManual, 'el_peer');
                    });
            });
        });
    }

    protected function applyUnreadEmailScope($query): void
    {
        $query->where(function ($q) {
            $q->whereNull('mail_is_read')
              ->orWhere('mail_is_read', false);
        });
    }

    /**
     * Unread incoming inbox email counts keyed by client_id (for listing pages).
     *
     * @param  array<int>  $clientIds
     * @return array<int, int>
     */
    protected function getUnreadEmailCountsByClientIds(array $clientIds): array
    {
        if ($clientIds === []) {
            return [];
        }

        $query = \App\Models\EmailLog::query()
            ->select('client_id', DB::raw('COUNT(*) as unread_count'))
            ->whereIn('client_id', $clientIds);

        $this->applyIncomingInboxScope($query);
        $this->applyUnreadEmailScope($query);

        return $query->groupBy('client_id')
            ->pluck('unread_count', 'client_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /**
     * For each client, return the matter ref (client_unique_matter_no) that has the most unread inbox mail.
     *
     * @param  array<int>  $clientIds
     * @return array<int, string>
     */
    protected function getUnreadEmailMatterRefsByClientIds(array $clientIds): array
    {
        if ($clientIds === [] || ! \Illuminate\Support\Facades\Schema::hasColumn('email_logs', 'client_matter_id')) {
            return [];
        }

        $query = \App\Models\EmailLog::query()
            ->select('client_id', 'client_matter_id', DB::raw('COUNT(*) as unread_count'))
            ->whereIn('client_id', $clientIds)
            ->whereNotNull('client_matter_id');

        $this->applyIncomingInboxScope($query);
        $this->applyUnreadEmailScope($query);

        $rows = $query->groupBy('client_id', 'client_matter_id')->get();

        $bestByClient = [];
        foreach ($rows as $row) {
            $clientId = (int) $row->client_id;
            $count = (int) $row->unread_count;
            $matterId = (int) $row->client_matter_id;

            if ($matterId <= 0) {
                continue;
            }

            $current = $bestByClient[$clientId] ?? null;
            if ($current === null
                || $count > $current['count']
                || ($count === $current['count'] && $matterId > $current['matter_id'])) {
                $bestByClient[$clientId] = [
                    'count' => $count,
                    'matter_id' => $matterId,
                ];
            }
        }

        if ($bestByClient === []) {
            return [];
        }

        $matterIds = collect($bestByClient)->pluck('matter_id')->unique()->values()->all();
        $matterRefs = \App\Models\ClientMatter::query()
            ->whereIn('id', $matterIds)
            ->pluck('client_unique_matter_no', 'id');

        $result = [];
        foreach ($bestByClient as $clientId => $data) {
            $ref = $matterRefs[$data['matter_id']] ?? null;
            if ($ref !== null && $ref !== '') {
                $result[$clientId] = $ref;
            }
        }

        return $result;
    }

    protected function emailLogIsRead($email): bool
    {
        $value = $email->mail_is_read ?? null;

        if ($value === null) {
            return false;
        }

        if ($value === false || $value === 0 || $value === '0' || $value === 'f' || $value === 'false') {
            return false;
        }

        return (bool) $value;
    }

    protected function emailHasCalendarAttachment($email): bool
    {
        if (! $email->relationLoaded('attachments') || ! $email->attachments) {
            return false;
        }

        $calendarMergeService = app(\App\Services\Email\EmailCalendarMergeService::class);

        foreach ($email->attachments as $attachment) {
            if ($calendarMergeService->isCalendarAttachment(
                $attachment->filename ?? '',
                $attachment->content_type ?? '',
                $attachment->extension ?? ''
            )) {
                return true;
            }
        }

        return false;
    }

    /**
     * Change assignee for office check-in log or client/lead profile
     * GET|POST /clients/change_assignee
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function change_assignee(Request $request)
    {
        $id = $request->input('id');
        $assigneeVal = $request->input('assinee') ?? $request->input('assignee') ?? $request->input('val');
        $assigneeId = ($assigneeVal !== null && $assigneeVal !== '' && (int) $assigneeVal > 0) ? (int) $assigneeVal : null;

        if (empty($id)) {
            return response()->json([
                'status' => false,
                'message' => 'Record ID is required',
            ], 400);
        }

        $id = (int) $id;
        $type = strtolower(trim((string) $request->input('type', '')));

        try {
            // Explicit target type: client or lead profile
            if ($type === 'client' || $type === 'lead') {
                return $this->updateClientAssignee($id, $assigneeId);
            }

            // Primary: check-in log (from client detail check-in popup)
            $checkinLog = CheckinLog::find($id);
            if ($checkinLog) {
                return $this->updateCheckinLogAssignee($checkinLog, $assigneeId);
            }

            // Task note reassignment (from assignee views)
            $taskNote = Note::find($id);
            if ($taskNote) {
                return $this->updateTaskAssignee($taskNote, $assigneeId);
            }

            // Fallback: check if matching client/lead exists
            $client = Admin::find($id);
            if ($client && $client->isCrmClientOrLeadSubject()) {
                return $this->updateClientAssignee($id, $assigneeId);
            }

            return response()->json([
                'status' => false,
                'message' => 'Record not found',
            ], 404);

        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Error in change_assignee: ' . $e->getMessage(), ['exception' => $e]);

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong',
            ], 500);
        }
    }

    /**
     * Update check-in log assignee
     *
     * @param CheckinLog $checkinLog
     * @param int|null $assigneeId
     * @return \Illuminate\Http\JsonResponse
     */
    protected function updateCheckinLogAssignee(CheckinLog $checkinLog, ?int $assigneeId)
    {
        if (! CheckinLog::visibleToViewer($checkinLog)) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized access to check-in record',
            ], 403);
        }

        if ($checkinLog->client_id) {
            $this->ensureCrmRecordAccessForOptionalClientId((int) $checkinLog->client_id);
        }

        if ($assigneeId && ! Staff::where('id', $assigneeId)->exists()) {
            return response()->json([
                'status' => false,
                'message' => 'Selected staff member does not exist',
            ], 422);
        }

        $checkinLog->user_id = $assigneeId;
        $saved = $checkinLog->save();

        if ($saved) {
            if ($assigneeId && Auth::check()) {
                if ($checkinLog->status == 2) {
                    $t = 'attending';
                } elseif ($checkinLog->status == 1) {
                    $t = 'completed';
                } else {
                    $t = 'waiting';
                }

                $notif = new Notification();
                $notif->sender_id = Auth::user()->id;
                $notif->receiver_id = $assigneeId;
                $notif->module_id = $checkinLog->id;
                $notif->url = URL::to('/office-visits/' . $t);
                $notif->notification_type = 'officevisit';
                $notif->message = 'Office Visit Assigned by ' . (Auth::user()->first_name ?? '') . ' ' . (Auth::user()->last_name ?? '');
                $notif->save();
            }

            return response()->json([
                'status' => true,
                'message' => 'Assignee changed successfully',
            ]);
        }

        return response()->json([
            'status' => false,
            'message' => 'Something went wrong',
        ], 500);
    }

    /**
     * Update task note assignee
     *
     * @param Note $taskNote
     * @param int|null $assigneeId
     * @return \Illuminate\Http\JsonResponse
     */
    protected function updateTaskAssignee(Note $taskNote, ?int $assigneeId)
    {
        $user = Auth::guard('admin')->user();
        if (!$user) {
            return response()->json(['status' => false, 'message' => 'Unauthenticated.'], 401);
        }

        if ($taskNote->client_id) {
            $this->ensureCrmRecordAccess((int) $taskNote->client_id);
        }

        $taskNote->assigned_to = $assigneeId;
        $saved = $taskNote->save();

        if ($saved) {
            if ($taskNote->client_id && $assigneeId) {
                $staff = Staff::find($assigneeId);
                $staffName = $staff ? trim($staff->first_name . ' ' . $staff->last_name) : 'Staff #' . $assigneeId;
                $log = new ActivitiesLog();
                $log->client_id = $taskNote->client_id;
                $log->created_by = $user->id;
                $log->subject = "Reassigned task to {$staffName}";
                $log->description = '<p>' . e($taskNote->description ?? '') . '</p>';
                $log->use_for = $assigneeId;
                $log->followup_date = $taskNote->action_date;
                $log->task_group = $taskNote->task_group;
                $log->task_status = (int) ($taskNote->status ?? 0);
                $log->pin = 0;
                $log->activity_type = 'activity';
                $log->save();
            }

            return response()->json([
                'status' => true,
                'message' => 'Assignee changed successfully',
            ]);
        }

        return response()->json([
            'status' => false,
            'message' => 'Something went wrong',
        ], 500);
    }

    /**
     * Update client or lead profile assignee
     *
     * @param int $clientId
     * @param int|null $assigneeId
     * @return \Illuminate\Http\JsonResponse
     */
    protected function updateClientAssignee(int $clientId, ?int $assigneeId)
    {
        $this->ensureCrmRecordAccess($clientId);

        $client = Admin::find($clientId);
        if (! $client || ! $client->isCrmClientOrLeadSubject()) {
            return response()->json([
                'status' => false,
                'message' => 'Client not found',
            ], 404);
        }

        if ($assigneeId && ! Staff::where('id', $assigneeId)->exists()) {
            return response()->json([
                'status' => false,
                'message' => 'Selected staff member does not exist',
            ], 422);
        }

        $client->user_id = $assigneeId;
        $client->save();

        return response()->json([
            'status' => true,
            'message' => 'Assignee changed successfully',
        ]);
    }

    /**
     * Remove a tag from client
     * GET|POST /clients/removetag
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse|\Illuminate\Http\RedirectResponse
     */
    public function removetag(Request $request)
    {
        $clientId = (int) ($request->input('client_id') ?? $request->input('id'));
        $tagToRemove = trim((string) ($request->input('tag') ?? $request->input('tag_name') ?? $request->input('name') ?? ''));
        $tagType = strtolower(trim((string) $request->input('type', '')));
        $wantsJson = $request->ajax() || $request->wantsJson();

        if (! $clientId) {
            $msg = 'Client ID is required';
            return $wantsJson
                ? response()->json(['success' => false, 'status' => false, 'message' => $msg], 400)
                : redirect()->back()->with('error', $msg);
        }

        try {
            $this->ensureCrmRecordAccess($clientId);

            $client = Admin::find($clientId);
            if (! $client || ! $client->isCrmClientOrLeadSubject()) {
                $msg = 'Client not found';
                return $wantsJson
                    ? response()->json(['success' => false, 'status' => false, 'message' => $msg], 404)
                    : redirect()->back()->with('error', $msg);
            }

            [$normal, $red] = ClientTagStorage::decode($client->tagname);

            if ($tagToRemove === '') {
                if ($request->has('clear_all')) {
                    $normal = [];
                    $red = [];
                } else {
                    $msg = 'Tag name is required';
                    return $wantsJson
                        ? response()->json(['success' => false, 'status' => false, 'message' => $msg], 400)
                        : redirect()->back()->with('error', $msg);
                }
            } else {
                if ($tagType === 'red') {
                    $red = array_values(array_filter($red, fn($t) => strcasecmp($t, $tagToRemove) !== 0));
                } elseif ($tagType === 'normal') {
                    $normal = array_values(array_filter($normal, fn($t) => strcasecmp($t, $tagToRemove) !== 0));
                } else {
                    $normal = array_values(array_filter($normal, fn($t) => strcasecmp($t, $tagToRemove) !== 0));
                    $red = array_values(array_filter($red, fn($t) => strcasecmp($t, $tagToRemove) !== 0));
                }
            }

            $client->tagname = ClientTagStorage::encode($normal, $red);
            $client->save();

            $msg = 'Tag removed successfully';
            if ($wantsJson) {
                return response()->json([
                    'success' => true,
                    'status' => true,
                    'message' => $msg,
                    'tags' => ['normal' => $normal, 'red' => $red],
                ]);
            }

            return redirect()->back()->with('success', $msg);

        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Error removing tag: ' . $e->getMessage(), ['exception' => $e]);

            if ($wantsJson) {
                return response()->json(['success' => false, 'status' => false, 'message' => 'An error occurred while removing tag'], 500);
            }

            return redirect()->back()->with('error', 'An error occurred while removing tag');
        }
    }

    /**
     * Retag client follow-up
     * POST /clients/followup/retagfollowup
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse|\Illuminate\Http\RedirectResponse
     */
    public function retagfollowup(Request $request)
    {
        $clientId = (int) ($request->input('client_id') ?? $request->input('id'));
        $wantsJson = $request->ajax() || $request->wantsJson();

        if (! $clientId) {
            $msg = 'Client ID is required';
            return $wantsJson
                ? response()->json(['success' => false, 'status' => false, 'message' => $msg], 400)
                : redirect()->back()->with('error', $msg);
        }

        try {
            $this->ensureCrmRecordAccess($clientId);

            $client = Admin::find($clientId);
            if (! $client || ! $client->isCrmClientOrLeadSubject()) {
                $msg = 'Client not found';
                return $wantsJson
                    ? response()->json(['success' => false, 'status' => false, 'message' => $msg], 404)
                    : redirect()->back()->with('error', $msg);
            }

            $tagNormal = (array) $request->input('tag_normal', $request->input('tags', []));
            $tagRed = (array) $request->input('tag_red', []);

            [$existingNormal, $existingRed] = ClientTagStorage::decode($client->tagname);

            $mergedNormal = ClientTagStorage::normalizeList(array_merge($existingNormal, $tagNormal));
            $mergedRed = ClientTagStorage::normalizeList(array_merge($existingRed, $tagRed));

            $client->tagname = ClientTagStorage::encode($mergedNormal, $mergedRed);
            $client->save();

            $msg = 'Follow-up retagged successfully';
            if ($wantsJson) {
                return response()->json([
                    'success' => true,
                    'status' => true,
                    'message' => $msg,
                    'tags' => ['normal' => $mergedNormal, 'red' => $mergedRed],
                ]);
            }

            return redirect()->back()->with('success', $msg);

        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Error retagging follow-up: ' . $e->getMessage(), ['exception' => $e]);

            if ($wantsJson) {
                return response()->json(['success' => false, 'status' => false, 'message' => 'An error occurred while retagging follow-up'], 500);
            }

            return redirect()->back()->with('error', 'An error occurred while retagging follow-up');
        }
    }

    /**
     * Manually update email and phone verification status for a client.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function updateEmailVerified(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'client_id' => 'required|integer|exists:admins,id',
            'manual_email_phone_verified' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'success' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        try {
            $clientId = (int) $request->input('client_id');
            $this->ensureCrmRecordAccess($clientId);

            $client = Admin::findOrFail($clientId);
            $rawVerified = $request->input('manual_email_phone_verified');
            $isVerified = filter_var($rawVerified, FILTER_VALIDATE_BOOLEAN) || (int) $rawVerified === 1 || $rawVerified === '1';

            $staffId = Auth::guard('admin')->id();
            $now = Carbon::now();

            if ($isVerified) {
                // Update existing ClientEmail records
                $clientEmails = ClientEmail::where(function ($q) use ($clientId) {
                    $q->where('client_id', $clientId)->orWhere('admin_id', $clientId);
                })->get();

                if ($clientEmails->isNotEmpty()) {
                    foreach ($clientEmails as $email) {
                        $email->update([
                            'is_verified' => true,
                            'verified_at' => $now,
                            'verified_by' => $staffId,
                        ]);
                        if (class_exists(\App\Models\EmailVerification::class)) {
                            \App\Models\EmailVerification::where('client_email_id', $email->id)
                                ->where('status', \App\Models\EmailVerification::STATUS_PENDING)
                                ->update([
                                    'status' => \App\Models\EmailVerification::STATUS_VERIFIED,
                                    'is_verified' => true,
                                    'verified_at' => $now,
                                    'verified_by' => $staffId,
                                ]);
                        }
                    }
                } elseif (!empty($client->email)) {
                    // Create verified ClientEmail record if client has email on admin model
                    ClientEmail::create([
                        'client_id' => $clientId,
                        'admin_id' => $clientId,
                        'email' => $client->email,
                        'email_type' => $client->email_type ?: 'Primary',
                        'is_verified' => true,
                        'verified_at' => $now,
                        'verified_by' => $staffId,
                    ]);
                }

                // Update existing ClientContact records
                $clientContacts = ClientContact::where(function ($q) use ($clientId) {
                    $q->where('client_id', $clientId)->orWhere('admin_id', $clientId);
                })->get();

                if ($clientContacts->isNotEmpty()) {
                    foreach ($clientContacts as $contact) {
                        $contact->update([
                            'is_verified' => true,
                            'verified_at' => $now,
                            'verified_by' => $staffId,
                        ]);
                        if (class_exists(\App\Models\PhoneVerification::class)) {
                            \App\Models\PhoneVerification::where('client_contact_id', $contact->id)
                                ->where('status', \App\Models\PhoneVerification::STATUS_PENDING)
                                ->update([
                                    'status' => \App\Models\PhoneVerification::STATUS_VERIFIED,
                                    'is_verified' => true,
                                    'verified_at' => $now,
                                    'verified_by' => $staffId,
                                ]);
                        }
                    }
                } elseif (!empty($client->phone)) {
                    // Create verified ClientContact record if client has phone on admin model
                    ClientContact::create([
                        'client_id' => $clientId,
                        'admin_id' => $clientId,
                        'phone' => $client->phone,
                        'country_code' => $client->country_code ?: '+61',
                        'contact_type' => $client->contact_type ?: 'Primary',
                        'is_verified' => true,
                        'verified_at' => $now,
                        'verified_by' => $staffId,
                    ]);
                }

                if (Schema::hasColumn('admins', 'manual_email_phone_verified')) {
                    $client->manual_email_phone_verified = 1;
                    $client->save();
                }

                $this->logClientActivity(
                    $clientId,
                    'Marked email and phone as verified',
                    'Staff manually marked client email and phone contact details as verified.'
                );
            } else {
                // Revert ClientEmail records
                $clientEmails = ClientEmail::where(function ($q) use ($clientId) {
                    $q->where('client_id', $clientId)->orWhere('admin_id', $clientId);
                })->get();

                foreach ($clientEmails as $email) {
                    if (app()->bound(\App\Services\ContactVerificationService::class) || class_exists(\App\Services\ContactVerificationService::class)) {
                        app(\App\Services\ContactVerificationService::class)->invalidateEmailVerification($email);
                    } else {
                        $email->update([
                            'is_verified' => false,
                            'verified_at' => null,
                            'verified_by' => null,
                        ]);
                    }
                }

                // Revert ClientContact records
                $clientContacts = ClientContact::where(function ($q) use ($clientId) {
                    $q->where('client_id', $clientId)->orWhere('admin_id', $clientId);
                })->get();

                foreach ($clientContacts as $contact) {
                    if (app()->bound(\App\Services\ContactVerificationService::class) || class_exists(\App\Services\ContactVerificationService::class)) {
                        app(\App\Services\ContactVerificationService::class)->invalidatePhoneVerification($contact);
                    } else {
                        $contact->update([
                            'is_verified' => false,
                            'verified_at' => null,
                            'verified_by' => null,
                        ]);
                    }
                }

                if (Schema::hasColumn('admins', 'manual_email_phone_verified')) {
                    $client->manual_email_phone_verified = 0;
                    $client->save();
                }

                $this->logClientActivity(
                    $clientId,
                    'Marked email and phone as unverified',
                    'Staff manually removed verified status from client email and phone contact details.'
                );
            }

            return response()->json([
                'status' => true,
                'success' => true,
                'is_verified' => $isVerified,
                'message' => $isVerified
                    ? 'Client contact details marked as verified successfully.'
                    : 'Client contact verification status removed successfully.',
            ]);

        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Error updating email/phone verification: ' . $e->getMessage(), ['exception' => $e]);

            return response()->json([
                'status' => false,
                'success' => false,
                'message' => 'An error occurred while updating verification status.',
            ], 500);
        }
    }
}
