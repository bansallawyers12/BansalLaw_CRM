<?php

namespace App\Http\Controllers\CRM;

use App\Http\Controllers\Controller;
use App\Models\BookingAppointment;
use App\Models\AppointmentConsultant;
use App\Models\Admin;
use App\Models\Staff;
use App\Models\ClientMatter;
use App\Models\AppointmentSyncLog;
use App\Models\ActivitiesLog;
use App\Exceptions\BansalExternalAppointmentCreateSkippedException;
use App\Services\BansalAppointmentSync\AppointmentSyncService;
use App\Services\BansalAppointmentSync\BansalApiClient;
use App\Services\Booking\BookingCalendarExternalFeed;
use App\Services\Booking\StaffCalendarFeedService;
use App\Services\StaffPersonalCalendarFeedService;
use App\Models\StaffCalendarEvent;
use App\Models\Note;
use App\Services\ClientMatterTaskSyncService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Exception;
use Carbon\Carbon;
use App\Support\StaffClientVisibility;
use Illuminate\Support\Str;

class BookingAppointmentsController extends Controller
{
    protected AppointmentSyncService $syncService;
    protected BansalApiClient $bansalApiClient;
    protected BookingCalendarExternalFeed $calendarExternalFeed;

    protected StaffCalendarFeedService $staffCalendarFeed;

    protected StaffPersonalCalendarFeedService $personalCalendarFeed;

    public function __construct(
        AppointmentSyncService $syncService,
        BansalApiClient $bansalApiClient,
        BookingCalendarExternalFeed $calendarExternalFeed,
        StaffCalendarFeedService $staffCalendarFeed,
        StaffPersonalCalendarFeedService $personalCalendarFeed
    ) {
        $this->middleware('auth:admin');
        $this->syncService = $syncService;
        $this->bansalApiClient = $bansalApiClient;
        $this->calendarExternalFeed = $calendarExternalFeed;
        $this->staffCalendarFeed = $staffCalendarFeed;
        $this->personalCalendarFeed = $personalCalendarFeed;
    }

    protected function assertBookingAppointmentAccess(BookingAppointment $appointment): void
    {
        StaffClientVisibility::abortUnlessMayAccessBookingAppointment($appointment);
    }

    /**
     * Reminder/other events are personal — only the creator may update or delete them.
     */
    protected function abortUnlessMayManagePersonalStaffEvent(StaffCalendarEvent $event, Staff $user): void
    {
        if (! in_array((string) $event->event_type, ['reminder', 'other'], true)) {
            return;
        }

        if ((int) ($event->created_by_staff_id ?? 0) === (int) $user->id) {
            return;
        }

        if ($user->hasEffectiveSuperAdminPrivileges()) {
            return;
        }

        // Follow-up-backed reminders: assignee / creator of the source task may manage them.
        if (! empty($event->source_note_id)) {
            $note = Note::query()->find((int) $event->source_note_id);
            if ($note) {
                $uid = (int) $user->id;
                if ((int) $note->assigned_to === $uid || (int) $note->user_id === $uid) {
                    return;
                }
            }
        }

        abort(403, 'Only the person who added this reminder can change it.');
    }

    protected function abortUnlessMayManageFollowUpNote(Note $note, Staff $user): void
    {
        if ($user->hasEffectiveSuperAdminPrivileges()) {
            return;
        }

        $uid = (int) $user->id;
        if ((int) $note->assigned_to === $uid || (int) $note->user_id === $uid) {
            if ($note->client_id && ! StaffClientVisibility::canAccessClientOrLead((int) $note->client_id, $user)) {
                abort(403, 'You do not have access to this follow-up.');
            }

            return;
        }

        abort(403, 'You do not have access to this follow-up.');
    }

    /**
     * Keep the source task Note aligned when a follow-up-backed calendar event changes.
     *
     * @param  array<string, mixed>  $validated
     */
    protected function syncFollowUpNoteFromCalendarEvent(StaffCalendarEvent $event, array $validated): void
    {
        if (empty($event->source_note_id) || ! Schema::hasColumn('staff_calendar_events', 'source_note_id')) {
            return;
        }

        $note = Note::query()->find((int) $event->source_note_id);
        if (! $note || ! (int) $note->is_action) {
            return;
        }

        $noteUpdates = [];

        if (array_key_exists('starts_at', $validated) && $validated['starts_at']) {
            $noteUpdates['action_date'] = Carbon::parse($validated['starts_at'], config('app.timezone'));
        }

        if (array_key_exists('notes', $validated)) {
            $noteUpdates['description'] = $validated['notes'];
        }

        if (array_key_exists('status', $validated)) {
            $status = (string) $validated['status'];
            if (in_array($status, ['completed', 'cancelled'], true)) {
                $noteUpdates['status'] = '1';
            } elseif (in_array($status, ['scheduled', 'confirmed'], true)) {
                $noteUpdates['status'] = '0';
            }
        }

        if ($noteUpdates === []) {
            return;
        }

        $note->update($noteUpdates);

        if (array_key_exists('status', $noteUpdates)) {
            app(ClientMatterTaskSyncService::class)->syncCompletionFromNote(
                $note->fresh() ?? $note,
                (string) $noteUpdates['status'] === '1'
            );
        }
    }

    /**
     * ?status= value for the public /appointments API (null means omit the parameter).
     */
    protected function calendarApiStatusQueryValue(): int|string|null
    {
        $raw = config('booking_calendar.external.api_status_filter', 1);
        if ($raw === '' || $raw === null) {
            return null;
        }

        return $raw;
    }

    protected function calendarIncludePastInVisibleRange(): bool
    {
        return (bool) config('booking_calendar.include_past_in_visible_range', false);
    }

    protected function viewerMayOpenBookingCalendarType(string $type): bool
    {
        $viewer = Auth::guard('admin')->user();
        if (! $viewer instanceof Staff) {
            return false;
        }

        return $this->personalCalendarFeed->canViewBookingCalendarType($viewer, $type);
    }

    /**
     * When set, this calendar type uses only CRM rows with the given consultant_id (no public API).
     */
    protected function calendarLocalConsultantIdForType(?string $type): ?int
    {
        if ($type === null || $type === '') {
            return null;
        }
        $map = config('booking_calendar.local_consultant_id_by_calendar_type', []);
        if (! array_key_exists($type, $map)) {
            return null;
        }
        $id = (int) $map[$type];

        return $id > 0 ? $id : null;
    }

    protected function calendarTypeUsesLocalDbOnly(?string $type): bool
    {
        return $this->calendarLocalConsultantIdForType($type) !== null;
    }

    protected function applyBookingCalendarTypeScope(Builder $query, string $type): void
    {
        $localId = $this->calendarLocalConsultantIdForType($type);
        if ($localId !== null) {
            $query->where('consultant_id', $localId);

            return;
        }
        $query->whereHas('consultant', function ($q) use ($type) {
            $q->where('calendar_type', $type);
        });
    }

    /**
     * When BOOKING_CALENDAR_INCLUDE_PAST_IN_RANGE is true: restrict to FullCalendar’s [start, end) window.
     */
    protected function applyCalendarVisibleDatetimeWindow(Builder $query, Request $request, Carbon $startOfToday): void
    {
        if ($request->filled('start') && $request->filled('end')) {
            try {
                $rangeStart = Carbon::parse($request->get('start'));
                $rangeEnd = Carbon::parse($request->get('end'));
                $query->where('appointment_datetime', '>=', $rangeStart)
                    ->where('appointment_datetime', '<', $rangeEnd);

                return;
            } catch (Exception) {
                // fall through
            }
        }
        $query->where('appointment_datetime', '>=', $startOfToday);
    }

    /**
     * @param  list<array<string, mixed>>  $normalized
     * @return list<array<string, mixed>>
     */
    protected function filterNormalizedRowsForCalendarVisibleRange(Request $request, array $normalized, Carbon $startOfToday): array
    {
        return array_values(array_filter($normalized, function (array $row) use ($request, $startOfToday) {
            if (empty($row['appointment_datetime'])) {
                return false;
            }
            try {
                $dt = Carbon::parse($row['appointment_datetime'], config('app.timezone'));
            } catch (Exception) {
                return false;
            }
            if ($dt->gte($startOfToday)) {
                return true;
            }
            if ($request->filled('start') && $request->filled('end')) {
                try {
                    $rangeStart = Carbon::parse($request->get('start'));
                    $rangeEnd = Carbon::parse($request->get('end'));

                    return $dt->gte($rangeStart) && $dt->lt($rangeEnd);
                } catch (Exception) {
                    return false;
                }
            }

            return false;
        }));
    }

    /**
     * FullCalendar JSON: local DB, external Bansal public API, or both (see config/booking_calendar.php).
     *
     * @param  Builder<BookingAppointment>  $query  Pre-filtered (e.g. by calendar type)
     * @return array{success: bool, data: array<int, array<string, mixed>>, message?: string}
     */
    /**
     * @param  array{success: bool, data: array<int, array<string, mixed>>, message?: string}  $response
     * @return array{success: bool, data: array<int, array<string, mixed>>, message?: string}
     */
    protected function mergeImportantEventsIntoCalendarFeed(array $response, Request $request): array
    {
        if (! ($response['success'] ?? false)) {
            return $response;
        }

        try {
            $extra = $this->staffCalendarFeed->eventsForCalendarRequest($request);
            $followUpStaff = $this->resolveCalendarFeedOwnerStaff($request);
            if ($followUpStaff) {
                // Personal calendars: followUpsForStaff keeps only notes this staff created (user_id).
                // Booking calendars: follow-ups assigned to the logged-in staff.
                // Deadlines match the dashboard feed for the same owner.
                $extra = array_merge(
                    $extra,
                    $this->personalCalendarFeed->followUpsForStaff($followUpStaff, $request),
                    $this->personalCalendarFeed->deadlinesForStaff($followUpStaff, $request)
                );
            }
            // Collapse note follow-ups that also exist as personal reminders (same client + day + title).
            $extra = $this->personalCalendarFeed->deduplicateBookingFeedEvents($extra);
            $response['data'] = array_merge($response['data'] ?? [], $extra);
        } catch (Exception $e) {
            Log::warning('Important calendar events merge failed', ['error' => $e->getMessage()]);
        }

        return $response;
    }

    /**
     * Owner for personal reminder/follow-up rows on a booking calendar feed.
     */
    protected function resolveCalendarFeedOwnerStaff(Request $request): ?Staff
    {
        if ((string) $request->get('type') === 'personal') {
            $id = (int) $request->get('staff_id', 0);
            if ($id < 1) {
                return null;
            }
            $staff = Staff::query()->where('id', $id)->where('status', 1)->first();
            if (! $staff || ! $staff->canAccessPersonalCalendar()) {
                return null;
            }

            $viewer = Auth::guard('admin')->user();
            if (
                ! $viewer instanceof Staff
                || ! $this->personalCalendarFeed->canViewPersonalCalendarOf($viewer, $staff)
            ) {
                return null;
            }

            return $staff;
        }

        $user = Auth::guard('admin')->user();

        return $user instanceof Staff ? $user : null;
    }

    protected function buildCalendarFeedResponse(Request $request, Builder $query): array
    {
        $source = config('booking_calendar.data_source', 'local');
        $reqType = (string) $request->get('type', '');
        if ($reqType !== '' && $this->calendarTypeUsesLocalDbOnly($reqType)) {
            $source = 'local';
        }
        $startOfToday = Carbon::today(config('app.timezone'));
        $currentDateTime = Carbon::now(config('app.timezone'));
        $includePast = $this->calendarIncludePastInVisibleRange();

        // Calendar grids never show cancelled / no-show (lists still do).
        $query->whereNotIn('status', ['cancelled', 'no_show']);

        if ($source === 'local') {
            if ($includePast) {
                $this->applyCalendarVisibleDatetimeWindow($query, $request, $startOfToday);
            } else {
                $query->where('appointment_datetime', '>=', $startOfToday);
            }
            $appointments = $query->get();

            Log::info('Calendar API Request - Showing Today and Future Appointments (local)', [
                'type' => $request->get('type'),
                'start' => $request->get('start'),
                'end' => $request->get('end'),
                'start_of_today_filter' => $startOfToday->toDateTimeString(),
                'current_datetime' => $currentDateTime->toDateTimeString(),
                'timezone' => $startOfToday->timezone->getName(),
                'appointments_count_after_filter' => $appointments->count(),
            ]);

            return $this->mergeImportantEventsIntoCalendarFeed([
                'success' => true,
                'data' => $appointments
                    ->map(fn(BookingAppointment $a) => $this->calendarExternalFeed->calendarPayloadFromModel($a))
                    ->values()
                    ->all(),
            ], $request);
        }

        if ($source === 'merge') {
            try {
                return $this->mergeImportantEventsIntoCalendarFeed([
                    'success' => true,
                    'data' => $this->excludeCancelledFromCalendarRows(
                        $this->mergeCalendarLocalAndExternal($request, $query, $startOfToday)
                    ),
                ], $request);
            } catch (Exception $e) {
                Log::error('Calendar merge (external) failed; using local only', ['error' => $e->getMessage()]);
                if ($this->calendarIncludePastInVisibleRange()) {
                    $this->applyCalendarVisibleDatetimeWindow($query, $request, $startOfToday);
                } else {
                    $query->where('appointment_datetime', '>=', $startOfToday);
                }
                $appointments = $query->get();

                return $this->mergeImportantEventsIntoCalendarFeed([
                    'success' => true,
                    'data' => $appointments
                        ->map(fn(BookingAppointment $a) => $this->calendarExternalFeed->calendarPayloadFromModel($a))
                        ->values()
                        ->all(),
                ], $request);
            }
        }

        // external
        $type = (string) $request->get('type', 'ajay');
        $apiStatus = $this->calendarApiStatusQueryValue();
        $serviceId = $this->calendarExternalFeed->resolveServiceIdForCalendarType($type);

        try {
            // Synthetic bansal_appointment_id must match stats: API rows often omit id — without this, KPIs show data but events are empty.
            $normalized = $this->calendarExternalFeed->fetchAppointmentsNormalized(
                $serviceId,
                $apiStatus,
                $request->get('start'),
                $request->get('end'),
                true
            );
            if ($normalized === [] && ($request->filled('start') || $request->filled('end'))) {
                $normalized = $this->calendarExternalFeed->fetchAppointmentsNormalized(
                    $serviceId,
                    $apiStatus,
                    null,
                    null,
                    true
                );
            }
        } catch (Exception $e) {
            Log::error('Calendar external API failed', ['error' => $e->getMessage()]);

            return [
                'success' => false,
                'message' => $e->getMessage(),
                'data' => [],
            ];
        }

        if ($this->calendarIncludePastInVisibleRange()) {
            $normalized = $this->filterNormalizedRowsForCalendarVisibleRange($request, $normalized, $startOfToday);
        } else {
            $normalized = array_values(array_filter($normalized, function (array $row) use ($startOfToday) {
                if (empty($row['appointment_datetime'])) {
                    return false;
                }
                try {
                    return Carbon::parse($row['appointment_datetime'], config('app.timezone'))->gte($startOfToday);
                } catch (Exception) {
                    return false;
                }
            }));
        }

        $data = $this->calendarExternalFeed->resolveWithLocalCrmRows($normalized);
        $data = $this->excludeCancelledFromCalendarRows($data);

        Log::info('Calendar API Request - external Bansal appointment API', [
            'type' => $type,
            'service_id' => $serviceId,
            'rows' => count($data),
        ]);

        return $this->mergeImportantEventsIntoCalendarFeed(['success' => true, 'data' => $data], $request);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    protected function excludeCancelledFromCalendarRows(array $rows): array
    {
        return array_values(array_filter($rows, function (array $row) {
            $status = strtolower((string) ($row['status'] ?? ''));

            return ! in_array($status, ['cancelled', 'canceled', 'no_show'], true);
        }));
    }

    /**
     * Create a staff calendar event (court, meeting, deadline, etc.) shown on the booking calendar.
     */
    public function storeCalendarEvent(Request $request)
    {
        $user = Auth::guard('admin')->user();
        if (! $user instanceof Staff || ! $user->canAccessPersonalCalendar()) {
            return response()->json([
                'success' => false,
                'message' => 'Personal calendar access has not been granted. Ask a Super Admin to enable it on your staff profile.',
            ], 403);
        }

        $validated = $request->validate([
            'title'            => 'required|string|max:255',
            'event_type'       => 'required|in:' . implode(',', StaffCalendarEvent::TYPES),
            'starts_at'        => 'required|date',
            'ends_at'          => 'nullable|date|after_or_equal:starts_at',
            'is_all_day'       => 'sometimes|boolean',
            'calendar_type'    => 'nullable|in:' . implode(',', \App\Services\StaffPersonalCalendarFeedService::calendarTypeKeys()),
            'client_id'        => 'nullable|integer|exists:admins,id',
            'client_matter_id' => 'nullable|integer|exists:client_matters,id',
            'location'         => 'nullable|string|max:255',
            'notes'            => 'nullable|string|max:5000',
            'reminder_minutes' => 'nullable|integer|min:0|max:20160',
        ]);

        if (! empty($validated['client_id']) && ! StaffClientVisibility::canAccessClientOrLead((int) $validated['client_id'])) {
            return response()->json(['success' => false, 'message' => 'You do not have access to this client.'], 403);
        }

        $isAllDay = (bool) ($validated['is_all_day'] ?? false);
        [$startsAt, $endsAt] = $this->normalizeStaffCalendarEventWindow(
            Carbon::parse($validated['starts_at'], config('app.timezone')),
            ! empty($validated['ends_at'])
                ? Carbon::parse($validated['ends_at'], config('app.timezone'))
                : null,
            $isAllDay
        );

        if ($error = \App\Support\CalendarScheduleConstraints::pastDateMessageIfAny($startsAt)) {
            return response()->json(['success' => false, 'message' => $error], 422);
        }

        if ($error = $this->staffCalendarEventOutsideBusinessHoursMessage($startsAt, $endsAt, $isAllDay)) {
            return response()->json(['success' => false, 'message' => $error], 422);
        }

        $eventType = (string) $validated['event_type'];
        if ((string) $request->get('type') === 'personal'
            && ! in_array($eventType, ['reminder', 'other'], true)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Personal calendars only accept reminders and other items you add yourself.',
            ], 422);
        }

        $calendarType = $validated['calendar_type'] ?? null;
        // Reminder/other are personal — always tag to the calendar being viewed when possible.
        if (in_array($eventType, ['reminder', 'other'], true) && ($calendarType === null || $calendarType === '')) {
            $reqType = (string) $request->get('type', '');
            if (\App\Services\StaffPersonalCalendarFeedService::isValidCalendarType($reqType)) {
                $calendarType = $reqType;
            }
        }
        if ((string) $request->get('type') === 'personal') {
            $calendarType = null;
        }

        $createdByStaffId = (int) $user->id;
        if ((string) $request->get('type') === 'personal') {
            $ownerId = (int) $request->get('staff_id', 0);
            if (
                $ownerId > 0
                && $ownerId !== $createdByStaffId
                && $user->hasEffectiveSuperAdminPrivileges()
            ) {
                $owner = Staff::query()->where('id', $ownerId)->where('status', 1)->first();
                if ($owner && $owner->canAccessPersonalCalendar()) {
                    $createdByStaffId = $ownerId;
                }
            }
        }

        $event = StaffCalendarEvent::create([
            'title'            => $validated['title'],
            'event_type'       => $eventType,
            'status'           => 'scheduled',
            'starts_at'        => $startsAt,
            'ends_at'          => $endsAt,
            'is_all_day'       => $isAllDay,
            'calendar_type'    => $calendarType,
            'client_id'        => $validated['client_id'] ?? null,
            'client_matter_id' => $validated['client_matter_id'] ?? null,
            'location'         => $validated['location'] ?? null,
            'notes'            => $validated['notes'] ?? null,
            'reminder_minutes' => isset($validated['reminder_minutes'])
                ? (int) $validated['reminder_minutes']
                : (in_array($eventType, ['reminder', 'other'], true) ? 15 : null),
            'created_by_staff_id' => $createdByStaffId,
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->staffCalendarFeed->payloadFromStaffEvent($event->fresh(['client'])),
        ]);
    }

    public function updateCalendarEvent(Request $request, int $id)
    {
        $user = Auth::guard('admin')->user();
        if (! $user instanceof Staff || ! $user->canAccessPersonalCalendar()) {
            return response()->json([
                'success' => false,
                'message' => 'Personal calendar access has not been granted. Ask a Super Admin to enable it on your staff profile.',
            ], 403);
        }

        $event = StaffCalendarEvent::findOrFail($id);
        $this->staffCalendarFeed->abortUnlessMayAccessStaffCalendarEvent($event);
        $this->abortUnlessMayManagePersonalStaffEvent($event, $user);

        $validated = $request->validate([
            'title'            => 'sometimes|required|string|max:255',
            'event_type'       => 'sometimes|required|in:' . implode(',', StaffCalendarEvent::TYPES),
            'status'           => 'sometimes|required|in:' . implode(',', StaffCalendarEvent::STATUSES),
            'starts_at'        => 'sometimes|required|date',
            'ends_at'          => 'nullable|date',
            'is_all_day'       => 'sometimes|boolean',
            'calendar_type'    => 'nullable|in:' . implode(',', \App\Services\StaffPersonalCalendarFeedService::calendarTypeKeys()),
            'client_id'        => 'nullable|integer|exists:admins,id',
            'client_matter_id' => 'nullable|integer|exists:client_matters,id',
            'location'         => 'nullable|string|max:255',
            'notes'            => 'nullable|string|max:5000',
            'reminder_minutes' => 'nullable|integer|min:0|max:20160',
        ]);

        if (
            (string) $request->get('type') === 'personal'
            && array_key_exists('event_type', $validated)
            && ! in_array((string) $validated['event_type'], ['reminder', 'other'], true)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Personal calendars only accept reminders and other items you add yourself.',
            ], 422);
        }

        if (
            array_key_exists('client_id', $validated) && ! empty($validated['client_id'])
            && ! StaffClientVisibility::canAccessClientOrLead((int) $validated['client_id'])
        ) {
            return response()->json(['success' => false, 'message' => 'You do not have access to this client.'], 403);
        }

        // Status-only updates should not re-validate the existing date window.
        $statusOnly = array_keys($validated) === ['status']
            || (count($validated) === 1 && array_key_exists('status', $validated));

        if ($statusOnly) {
            $event->update(['status' => $validated['status']]);
            $this->syncFollowUpNoteFromCalendarEvent($event, $validated);

            return response()->json([
                'success' => true,
                'data' => $this->staffCalendarFeed->payloadFromStaffEvent($event->fresh(['client'])),
            ]);
        }

        $isAllDay = array_key_exists('is_all_day', $validated)
            ? (bool) $validated['is_all_day']
            : (bool) $event->is_all_day;

        $startsAt = isset($validated['starts_at'])
            ? Carbon::parse($validated['starts_at'], config('app.timezone'))
            : Carbon::parse($event->starts_at, config('app.timezone'));
        $endsAt = array_key_exists('ends_at', $validated) && $validated['ends_at'] !== null
            ? Carbon::parse($validated['ends_at'], config('app.timezone'))
            : ($event->ends_at ? Carbon::parse($event->ends_at, config('app.timezone')) : null);

        [$startsAt, $endsAt] = $this->normalizeStaffCalendarEventWindow($startsAt, $endsAt, $isAllDay);

        if (array_key_exists('starts_at', $validated)) {
            if ($error = \App\Support\CalendarScheduleConstraints::pastDateMessageIfAny($startsAt)) {
                return response()->json(['success' => false, 'message' => $error], 422);
            }
        }

        if ($error = $this->staffCalendarEventOutsideBusinessHoursMessage($startsAt, $endsAt, $isAllDay)) {
            return response()->json(['success' => false, 'message' => $error], 422);
        }

        $validated['starts_at'] = $startsAt;
        $validated['ends_at'] = $endsAt;
        $validated['is_all_day'] = $isAllDay;

        $event->update($validated);
        $this->syncFollowUpNoteFromCalendarEvent($event, $validated);

        return response()->json([
            'success' => true,
            'data' => $this->staffCalendarFeed->payloadFromStaffEvent($event->fresh(['client'])),
        ]);
    }

    /**
     * Create (or return) a staff calendar event linked to a task follow-up Note.
     */
    public function ensureCalendarEventFromFollowUp(Request $request, int $noteId)
    {
        $user = Auth::guard('admin')->user();
        if (! $user instanceof Staff || ! $user->canAccessPersonalCalendar()) {
            return response()->json([
                'success' => false,
                'message' => 'Personal calendar access has not been granted. Ask a Super Admin to enable it on your staff profile.',
            ], 403);
        }

        $note = Note::query()
            ->with(['client'])
            ->whereKey($noteId)
            ->where('is_action', 1)
            ->whereNotNull('action_date')
            ->first();

        if (! $note) {
            return response()->json([
                'success' => false,
                'message' => 'Follow-up not found.',
            ], 404);
        }

        $this->abortUnlessMayManageFollowUpNote($note, $user);

        try {
            $event = $this->staffCalendarFeed->ensureStaffCalendarEventFromFollowUpNote($note, $user);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage() ?: 'Could not prepare follow-up for calendar management.',
            ], 422);
        }

        $payload = $this->staffCalendarFeed->payloadFromStaffEvent($event);
        $payload['event_kind'] = 'follow_up';
        $payload['note_id'] = (int) $note->id;
        $payload['id'] = 'followup-' . $note->id;
        $payload['status_label'] = $payload['status_label'] ?? 'Follow-up';
        $payload['action_url'] = route('assignee.tasks');
        if ($note->client_id) {
            $payload['client_detail_url'] = $note->clientDetailUrl();
        }

        return response()->json([
            'success' => true,
            'data' => $payload,
        ]);
    }

    /**
     * Clamp all-day events to 9:00–18:00 and ensure timed events have an end.
     *
     * @return array{0: \Carbon\Carbon, 1: \Carbon\Carbon}
     */
    protected function normalizeStaffCalendarEventWindow(Carbon $startsAt, ?Carbon $endsAt, bool $isAllDay): array
    {
        if ($isAllDay) {
            $day = $startsAt->copy()->timezone(config('app.timezone'))->startOfDay();

            return [$day->copy()->setTime(9, 0), $day->copy()->setTime(18, 0)];
        }

        $endsAt = $endsAt ?: $startsAt->copy()->addHour();

        return [$startsAt, $endsAt];
    }

    /**
     * Timed personal/staff events must stay within Mon–Fri 9:00 AM – 6:00 PM.
     * All-day events are still blocked on weekends.
     */
    protected function staffCalendarEventOutsideBusinessHoursMessage(Carbon $startsAt, Carbon $endsAt, bool $isAllDay): ?string
    {
        return \App\Support\CalendarScheduleConstraints::staffEventMessage($startsAt, $endsAt, $isAllDay);
    }

    public function destroyCalendarEvent(int $id)
    {
        $user = Auth::guard('admin')->user();
        if (! $user instanceof Staff || ! $user->canAccessPersonalCalendar()) {
            return response()->json([
                'success' => false,
                'message' => 'Personal calendar access has not been granted. Ask a Super Admin to enable it on your staff profile.',
            ], 403);
        }

        $event = StaffCalendarEvent::findOrFail($id);
        $this->staffCalendarFeed->abortUnlessMayAccessStaffCalendarEvent($event);
        $this->abortUnlessMayManagePersonalStaffEvent($event, $user);
        $event->delete();

        return response()->json(['success' => true]);
    }

    /**
     * Returns upcoming / overdue staff events that need attention (reminder window open
     * or event start passed without completion). Called by JS polling.
     */
    public function pendingReminders()
    {
        if (! config('booking_calendar.reminder_popup_enabled')) {
            return response()->json([
                'success' => true,
                'data' => [],
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => $this->staffCalendarFeed->pendingReminderPayloads(),
        ]);
    }

    /**
     * @param  Builder<BookingAppointment>  $query
     * @return list<array<string, mixed>>
     */
    protected function mergeCalendarLocalAndExternal(Request $request, Builder $query, Carbon $startOfToday): array
    {
        $localQuery = clone $query;
        if ($this->calendarIncludePastInVisibleRange()) {
            $this->applyCalendarVisibleDatetimeWindow($localQuery, $request, $startOfToday);
        } else {
            $localQuery->where('appointment_datetime', '>=', $startOfToday);
        }
        $localModels = $localQuery->get();

        $localPayloads = $localModels
            ->map(fn(BookingAppointment $a) => $this->calendarExternalFeed->calendarPayloadFromModel($a))
            ->values()
            ->all();

        $localBansalKeys = $localModels->pluck('bansal_appointment_id')
            ->filter()
            ->map(fn($id) => (int) $id)
            ->flip()
            ->all();

        $type = (string) $request->get('type', 'ajay');
        $apiStatus = $this->calendarApiStatusQueryValue();
        $serviceId = $this->calendarExternalFeed->resolveServiceIdForCalendarType($type);

        $normalized = $this->calendarExternalFeed->fetchAppointmentsNormalized(
            $serviceId,
            $apiStatus,
            $request->get('start'),
            $request->get('end'),
            true
        );
        if ($normalized === [] && ($request->filled('start') || $request->filled('end'))) {
            $normalized = $this->calendarExternalFeed->fetchAppointmentsNormalized(
                $serviceId,
                $apiStatus,
                null,
                null,
                true
            );
        }

        if ($this->calendarIncludePastInVisibleRange()) {
            $normalized = $this->filterNormalizedRowsForCalendarVisibleRange($request, $normalized, $startOfToday);
        } else {
            $normalized = array_values(array_filter($normalized, function (array $row) use ($startOfToday) {
                if (empty($row['appointment_datetime'])) {
                    return false;
                }
                try {
                    return Carbon::parse($row['appointment_datetime'], config('app.timezone'))->gte($startOfToday);
                } catch (Exception) {
                    return false;
                }
            }));
        }

        $extras = [];
        foreach ($normalized as $row) {
            $bid = $row['bansal_appointment_id'] ?? null;
            if ($bid && isset($localBansalKeys[(int) $bid])) {
                continue;
            }
            $extras[] = $this->calendarExternalFeed->toReadOnlyCalendarPayload($row);
        }

        return array_merge($localPayloads, $extras);
    }

    /**
     * Display appointment list (table rows load from CRM DB via POST /booking/api/appointments format=list).
     * view=ajay → "Ajay Appointments" lists booking_appointments (website-synced + CRM-created) for Ajay.
     */
    public function index()
    {
        $consultants = AppointmentConsultant::active()->get();

        $isAjayAppointmentsView = strtolower((string) request('view', '')) === 'ajay';
        // Always CRM DB for this page — website live API kept only if list_source=website is posted explicitly.
        $bookingsListSource = $isAjayAppointmentsView ? 'ajay' : 'crm';
        $bookingsPageTitle = $isAjayAppointmentsView ? 'Ajay Appointments' : 'Bookings';
        $bookingsPageSubtitle = $isAjayAppointmentsView
            ? '(From booking_appointments — website sync + Legal CRM)'
            : '(Leads & clients, appointments, and consultants from CRM)';

        $ajayConsultantId = (int) config('booking_calendar.local_consultant_id_by_calendar_type.ajay', 2);

        $statsBase = BookingAppointment::query();
        StaffClientVisibility::restrictBookingAppointmentEloquentQuery($statsBase);
        if ($isAjayAppointmentsView && $ajayConsultantId > 0) {
            $statsBase->where('consultant_id', $ajayConsultantId);
        }

        $stats = [
            'pending' => (clone $statsBase)->where('status', 'pending')->where('is_paid', 1)->count(),
            'paid' => (clone $statsBase)->where('status', 'paid')->where('is_paid', 1)->count(),
            'confirmed' => (clone $statsBase)->where('status', 'confirmed')->count(),
            'today' => (clone $statsBase)->whereDate('appointment_datetime', today())->count(),
            'total' => (clone $statsBase)->count(),
        ];

        $bookingListStatusForSelect = $this->calendarExternalFeed->crmBookingsListStatusFilterResolvedSlug(request('status'));

        return view('crm.booking.appointments.index', compact(
            'consultants',
            'stats',
            'bookingListStatusForSelect',
            'bookingsListSource',
            'bookingsPageTitle',
            'bookingsPageSubtitle',
            'ajayConsultantId',
            'isAjayAppointmentsView'
        ));
    }

    /**
     * Website bookings table JSON: proxies https://www.bansallawyers.com.au/api/appointments (see APPOINTMENT_API_URL).
     */
    protected function websiteBookingsListFromPublicApi(Request $request): \Illuminate\Http\JsonResponse
    {
        $bearer = config('services.appointment_api.bearer_token');
        $service = config('services.appointment_api.service_token');
        if (empty($bearer) && empty($service)) {
            return response()->json([
                'message' => 'Appointment API is not configured. Set APPOINTMENT_API_BEARER_TOKEN or APPOINTMENT_API_SERVICE_TOKEN in .env.',
            ], 503);
        }

        try {
            $bundle = $this->calendarExternalFeed->fetchWebsiteBookingsListFromPublicApi($request);
        } catch (\Throwable $e) {
            Log::error('Website bookings list: public API failed', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Could not load appointments from the website API: ' . $e->getMessage(),
            ], 502);
        }

        $rows = $bundle['rows'];
        $meta = $bundle['meta'];

        $bansalIds = collect($rows)->pluck('bansal_appointment_id')->filter()->map(fn($id) => (int) $id)->unique()->values()->all();
        $locals = collect();
        if ($bansalIds !== []) {
            $locals = BookingAppointment::with(['client', 'consultant'])
                ->whereIn('bansal_appointment_id', $bansalIds)
                ->get()
                ->keyBy(fn(BookingAppointment $m) => (int) $m->bansal_appointment_id);
        }

        $clientIds = $locals->pluck('client_id')->filter()->unique();
        $clientMatterRefs = [];
        if ($clientIds->isNotEmpty()) {
            $clientMatterRefs = ClientMatter::whereIn('client_id', $clientIds)
                ->select('client_id', 'client_unique_matter_no')
                ->orderByDesc('id')
                ->get()
                ->unique('client_id')
                ->pluck('client_unique_matter_no', 'client_id')
                ->toArray();
        }

        $data = [];
        foreach ($rows as $norm) {
            $bid = $norm['bansal_appointment_id'] ?? null;
            $local = $bid !== null ? ($locals[(int) $bid] ?? null) : null;

            if ($local) {
                $visibilityQuery = BookingAppointment::query()->whereKey($local->getKey());
                StaffClientVisibility::restrictBookingAppointmentEloquentQuery($visibilityQuery);
                if (! $visibilityQuery->exists()) {
                    continue;
                }
            }

            $data[] = $this->serializeWebsiteApiRowForBookingTable($norm, $local, $clientMatterRefs);
        }

        return response()->json([
            'data' => $data,
            'meta' => $meta,
        ]);
    }

    /**
     * Paginated bookings list for /booking/appointments — reads booking_appointments with client (admins) and consultants.
     */
    protected function crmBookingsListFromDatabase(Request $request): \Illuminate\Http\JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->input('per_page', 20)));
        $page = max(1, (int) $request->input('page', 1));

        $query = BookingAppointment::query()->with(['client', 'consultant']);
        StaffClientVisibility::restrictBookingAppointmentEloquentQuery($query);

        // format=list never applied calendar type. Callers that omit format used to,
        // via the old DataTables query.
        if ($request->filled('type') && $request->get('format') !== 'list') {
            $this->applyBookingCalendarTypeScope($query, (string) $request->type);
        }

        $listStatusFilter = $this->calendarExternalFeed->crmBookingsListStatusFilterResolvedSlug($request->input('status'));
        if ($listStatusFilter !== '') {
            $query->where('status', $listStatusFilter);
        }
        if ($request->filled('consultant_id')) {
            $query->where('consultant_id', $request->consultant_id);
        }
        if ($request->filled('date_from')) {
            $query->whereDate('appointment_datetime', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('appointment_datetime', '<=', $request->date_to);
        }
        if ($request->filled('search') && trim((string) $request->search) !== '') {
            $raw = trim((string) $request->search);
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $raw) . '%';
            $query->where(function (Builder $q) use ($like, $raw) {
                $q->where('client_name', 'like', $like)
                    ->orWhere('client_email', 'like', $like)
                    ->orWhere('client_phone', 'like', $like)
                    ->orWhere('enquiry_details', 'like', $like)
                    ->orWhere('service_type', 'like', $like);
                if (ctype_digit($raw)) {
                    $id = (int) $raw;
                    $q->orWhere('id', $id)
                        ->orWhere('bansal_appointment_id', $id);
                }
            });
        }

        $query->orderByDesc('appointment_datetime');

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        $clientIds = $paginator->getCollection()->pluck('client_id')->filter()->unique();
        $clientMatterRefs = [];
        if ($clientIds->isNotEmpty()) {
            $clientMatterRefs = ClientMatter::whereIn('client_id', $clientIds)
                ->select('client_id', 'client_unique_matter_no')
                ->orderByDesc('id')
                ->get()
                ->unique('client_id')
                ->pluck('client_unique_matter_no', 'client_id')
                ->toArray();
        }

        $data = [];
        foreach ($paginator->items() as $appointment) {
            $norm = $this->bookingAppointmentToNormArrayForList($appointment);
            $data[] = $this->serializeWebsiteApiRowForBookingTable($norm, $appointment, $clientMatterRefs);
        }

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function bookingAppointmentToNormArrayForList(BookingAppointment $a): array
    {
        $dt = $a->appointment_datetime;

        $norm = [
            'appointment_datetime' => $dt ? $dt->toIso8601String() : now()->toIso8601String(),
            'status' => $a->status,
            'status_label' => BookingCalendarExternalFeed::crmCalendarLegendStatusLabel((string) $a->status),
            'is_paid' => (bool) $a->is_paid,
            'final_amount' => $a->final_amount,
            'client_name' => $a->client_name,
            'client_email' => $a->client_email,
            'client_phone' => $a->client_phone,
            'enquiry_details' => $a->enquiry_details,
            'service_type' => $a->service_type,
            'enquiry_type' => $a->enquiry_type,
            'timeslot_full' => $a->timeslot_full,
            'location' => $a->location,
            'bansal_appointment_id' => $a->bansal_appointment_id,
            'payment_method' => $a->payment_method,
            'consultant' => $a->consultant ? ['name' => $a->consultant->name] : null,
        ];

        $websiteCode = $a->website_status_code;
        if (
            $websiteCode === null
            && $a->status === 'paid'
            && $a->is_paid
            && ($a->payment_status ?? null) === 'completed'
        ) {
            $websiteCode = 10;
        }

        if ($websiteCode !== null) {
            $norm['website_status_code'] = (int) $websiteCode;
        }

        return $norm;
    }

    /**
     * @param  array<string, mixed>  $norm
     * @param  array<int, string>  $clientMatterRefs
     * @return array<string, mixed>
     */
    protected function serializeWebsiteApiRowForBookingTable(array $norm, ?BookingAppointment $local, array $clientMatterRefs): array
    {
        $dt = Carbon::parse($norm['appointment_datetime']);

        $clientDetailUrl = null;
        $clientReference = null;
        if ($local && $local->client_id) {
            $encodedClientId = base64_encode(convert_uuencode($local->client_id));
            $latestMatterRef = $clientMatterRefs[$local->client_id] ?? null;
            $clientDetailUrl = $latestMatterRef
                ? route('clients.detail', [$encodedClientId, $latestMatterRef])
                : route('clients.detail', [$encodedClientId]);
            $clientReference = $local->client?->client_id;
        }

        $crmStatusSlug = (string) ($norm['status'] ?? 'pending');
        /** Badge class: match calendar-v7 getStatusClass() (not Bootstrap “primary” for paid). */
        $statusBadge = match ($crmStatusSlug) {
            'pending' => 'warning',
            'paid' => 'info',
            'confirmed' => 'success',
            'completed' => 'info',
            'cancelled' => 'danger',
            'no_show' => 'dark',
            'rescheduled' => 'primary',
            default => 'secondary',
        };

        /** Same text as calendar popup (calendarPayloadFromModel → statusLabelForCalendar → crmCalendarLegendStatusLabel). */
        $statusLabel = BookingCalendarExternalFeed::crmCalendarLegendStatusLabel($crmStatusSlug);

        $consultantName = null;
        if ($local && $local->consultant) {
            $consultantName = $local->consultant->name;
        } elseif (! empty($norm['consultant']) && is_array($norm['consultant'])) {
            $consultantName = $norm['consultant']['name'] ?? null;
        }

        $isPaid = (bool) ($norm['is_paid'] ?? false);
        $finalAmount = $norm['final_amount'] ?? 0;
        $paymentMethod = $local?->payment_method ?? ($norm['payment_method'] ?? null);
        $paymentStatusLabel = BookingCalendarExternalFeed::calendarPaymentDisplayLabel(
            $paymentMethod !== null ? (string) $paymentMethod : null,
            $isPaid
        );
        $paymentBadgeClass = $isPaid ? 'success' : 'secondary';

        $enquiryDetails = $norm['enquiry_details'] ?? null;
        $enquiryDetailsShort = $enquiryDetails ? Str::limit((string) $enquiryDetails, 100) : null;

        $serviceType = $norm['service_type'] ?? null;
        $enquiryType = $norm['enquiry_type'] ?? null;

        $timeslotFull = $norm['timeslot_full'] ?? null;
        if (! is_string($timeslotFull) || trim($timeslotFull) === '') {
            $timeslotFull = null;
        }

        $location = $norm['location'] ?? null;

        $crmId = $local?->id;
        $websiteId = $norm['bansal_appointment_id'] ?? null;
        $displayId = $crmId ?? $websiteId;

        $showUrl = $local ? route('booking.appointments.show', $local->id) : null;
        $editUrl = $local ? route('booking.appointments.edit', $local->id) : null;

        return [
            'id' => $displayId,
            'crm_appointment_id' => $crmId,
            'website_appointment_id' => $websiteId,
            'website_status_code' => $norm['website_status_code'] ?? $local?->website_status_code,
            'client_name' => $local ? $local->client_name : ($norm['client_name'] ?? ''),
            'client_email' => $local ? $local->client_email : ($norm['client_email'] ?? ''),
            'client_phone' => $local ? $local->client_phone : ($norm['client_phone'] ?? ''),
            'client_id' => $local?->client_id,
            'client_reference' => $clientReference,
            'client_detail_url' => $clientDetailUrl,
            'appointment_date_label' => $dt->format('d M Y'),
            'appointment_time_label' => $dt->format('h:i A'),
            'timeslot_full' => $timeslotFull,
            'location' => $location,
            'service_type' => $serviceType ?: null,
            'enquiry_type' => $enquiryType,
            'enquiry_details' => $enquiryDetails,
            'enquiry_details_short' => $enquiryDetailsShort,
            'consultant_name' => $consultantName,
            'crm_status' => $crmStatusSlug,
            'status' => $statusLabel,
            'status_label' => $statusLabel,
            'status_badge_class' => $statusBadge,
            'is_paid' => $isPaid,
            'payment_status' => $paymentStatusLabel,
            'payment_badge_class' => $paymentBadgeClass,
            'final_amount' => $finalAmount,
            'show_url' => $showUrl,
            'edit_url' => $editUrl,
        ];
    }

    /**
     * Get appointments for DataTables
     */
    public function getAppointments(Request $request)
    {
        if ($request->get('format') === 'list') {
            $listSource = strtolower((string) $request->input('list_source', 'crm'));

            // Explicit live website proxy (legacy / optional) — not used by Ajay Appointments nav.
            if ($listSource === 'website') {
                return $this->websiteBookingsListFromPublicApi($request);
            }

            // Ajay Appointments: booking_appointments only (website-synced + Legal CRM).
            if ($listSource === 'ajay') {
                $ajayId = (int) config('booking_calendar.local_consultant_id_by_calendar_type.ajay', 2);
                // Default to Ajay only when consultant_id is omitted (e.g. non-JS). Empty string = All Consultants.
                if ($ajayId > 0 && ! $request->exists('consultant_id')) {
                    $request->merge(['consultant_id' => $ajayId]);
                }

                return $this->crmBookingsListFromDatabase($request);
            }

            return $this->crmBookingsListFromDatabase($request);
        }

        // Personal staff calendar: no website bookings — only that staff member's events / follow-ups.
        if ($request->get('format') === 'calendar' && (string) $request->get('type') === 'personal') {
            $owner = $this->resolveCalendarFeedOwnerStaff($request);
            if (! $owner) {
                return response()->json(['success' => false, 'message' => 'Staff calendar not found.'], 404);
            }

            return response()->json($this->mergeImportantEventsIntoCalendarFeed([
                'success' => true,
                'data' => [],
            ], $request));
        }

        if ($request->get('format') === 'calendar') {
            $feedType = strtolower(trim((string) $request->get('type', '')));
            if ($feedType === 'michael') {
                $feedType = 'kunal';
            }
            if (\App\Services\StaffPersonalCalendarFeedService::isValidCalendarType($feedType)
                && ! $this->viewerMayOpenBookingCalendarType($feedType)) {
                return response()->json(['success' => false, 'message' => 'You can only view your own calendar.'], 403);
            }

            $query = BookingAppointment::with(['client', 'consultant']);
            StaffClientVisibility::restrictBookingAppointmentEloquentQuery($query);

            // Filter by calendar type (consultant type), or explicit consultant_id for local-only calendars (e.g. ajay → id 2)
            if ($request->filled('type')) {
                $this->applyBookingCalendarTypeScope($query, (string) $request->type);
            }

            // Filter by status
            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            // Filter by consultant
            if ($request->filled('consultant_id')) {
                $query->where('consultant_id', $request->consultant_id);
            }

            // Filter by date range
            if ($request->filled('date_from')) {
                $query->whereDate('appointment_datetime', '>=', $request->date_from);
            }
            if ($request->filled('date_to')) {
                $query->whereDate('appointment_datetime', '<=', $request->date_to);
            }

            return response()->json($this->buildCalendarFeedResponse($request, $query));
        }

        // Same JSON as format=list. The appointments page always sends format=list;
        // this covers callers that omit it.
        return $this->crmBookingsListFromDatabase($request);
    }

    /**
     * Show appointment detail
     */
    public function show($id)
    {
        $appointment = BookingAppointment::with(['client', 'consultant', 'assignedBy'])->findOrFail($id);
        $this->assertBookingAppointmentAccess($appointment);
        $consultants = AppointmentConsultant::active()->get();
        $latestClientMatter = null;

        if ($appointment->client_id) {
            $latestClientMatter = ClientMatter::where('client_id', $appointment->client_id)
                ->orderByDesc('id')
                ->first();
        }

        return view('crm.booking.appointments.show', compact('appointment', 'consultants', 'latestClientMatter'));
    }

    /**
     * Show edit appointment form (date & time only).
     */
    public function edit($id)
    {
        $appointment = BookingAppointment::with(['client', 'consultant'])->findOrFail($id);
        $this->assertBookingAppointmentAccess($appointment);
        return view('crm.booking.appointments.edit', compact('appointment'));
    }

    /**
     * KPI header cards for the booking calendar (shared with JSON refresh for first-load reliability).
     *
     * @return array{this_month: int, today: int, upcoming: int, pending: int, paid: int, no_show: int}
     */
    protected function calendarHeaderStatsForType(string $type): array
    {
        $calendarStatsBase = function () use ($type) {
            $q = BookingAppointment::query();
            $this->applyBookingCalendarTypeScope($q, $type);
            StaffClientVisibility::restrictBookingAppointmentEloquentQuery($q);

            return $q;
        };

        $calendarSource = config('booking_calendar.data_source', 'local');
        if ($this->calendarTypeUsesLocalDbOnly($type)) {
            $calendarSource = 'local';
        }
        $apiStatus = $this->calendarApiStatusQueryValue();

        if ($calendarSource === 'external') {
            return $this->calendarExternalFeed->computeStats($type, $apiStatus);
        }

        if ($calendarSource === 'merge') {
            $localStats = [
                'this_month' => (clone $calendarStatsBase())->whereMonth('appointment_datetime', now()->month)->count(),
                'today' => (clone $calendarStatsBase())->whereDate('appointment_datetime', today())->count(),
                'upcoming' => (clone $calendarStatsBase())->where('appointment_datetime', '>', now())->count(),
                'pending' => (clone $calendarStatsBase())->where('status', 'pending')->where('is_paid', 1)->count(),
                'paid' => (clone $calendarStatsBase())->where('status', 'paid')->where('is_paid', 1)->count(),
                'no_show' => (clone $calendarStatsBase())->where('status', 'no_show')->count(),
            ];

            return $this->calendarExternalFeed->computeMergeStatsWithLocal($type, $apiStatus, $localStats);
        }

        return [
            'this_month' => (clone $calendarStatsBase())->whereMonth('appointment_datetime', now()->month)->count(),
            'today' => (clone $calendarStatsBase())->whereDate('appointment_datetime', today())->count(),
            'upcoming' => (clone $calendarStatsBase())->where('appointment_datetime', '>', now())->count(),
            'pending' => (clone $calendarStatsBase())->where('status', 'pending')->where('is_paid', 1)->count(),
            'paid' => (clone $calendarStatsBase())->where('status', 'paid')->where('is_paid', 1)->count(),
            'no_show' => (clone $calendarStatsBase())->where('status', 'no_show')->count(),
        ];
    }

    /**
     * JSON stats for calendar header cards (retried client-side when SSR/API is cold).
     */
    public function calendarStatsJson(?string $type = null)
    {
        $type = $type !== null ? trim($type) : '';
        $typeLower = strtolower($type);
        if ($typeLower === 'michael') {
            $typeLower = 'kunal';
        }
        $validTypes = \App\Services\StaffPersonalCalendarFeedService::calendarTypeKeys();
        if ($typeLower === '' || ! in_array($typeLower, $validTypes, true)) {
            $typeLower = \App\Services\StaffPersonalCalendarFeedService::FALLBACK_CALENDAR_TYPE;
        }

        if (! $this->viewerMayOpenBookingCalendarType($typeLower)) {
            return response()->json(['success' => false, 'message' => 'You can only view your own calendar.'], 403);
        }

        try {
            $stats = $this->calendarHeaderStatsForType($typeLower);
        } catch (Exception $e) {
            Log::error('calendarStatsJson failed', ['type' => $typeLower, 'error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }

        return response()->json(['success' => true, 'data' => $stats]);
    }

    public function calendarStatsJsonForStaff(int $staff)
    {
        $target = $this->findPersonalCalendarStaffOrAbort($staff);
        $viewer = Auth::guard('admin')->user();
        if (
            ! $viewer instanceof Staff
            || ! $this->personalCalendarFeed->canViewPersonalCalendarOf($viewer, $target)
        ) {
            abort(403, 'You can only view your own personal calendar.');
        }

        try {
            $stats = $this->personalCalendarHeaderStatsForStaff($target);
        } catch (Exception $e) {
            Log::error('calendarStatsJsonForStaff failed', ['staff' => $staff, 'error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }

        return response()->json(['success' => true, 'data' => $stats]);
    }

    /**
     * Default calendar view (Ajay)
     */
    public function calendarDefault()
    {
        return $this->calendar(\App\Services\StaffPersonalCalendarFeedService::FALLBACK_CALENDAR_TYPE);
    }

    /**
     * Calendar view by type
     */
    public function calendar(?string $type = null)
    {
        if ($type === null || trim($type) === '') {
            $type = \App\Services\StaffPersonalCalendarFeedService::FALLBACK_CALENDAR_TYPE;
        }

        $typeLower = strtolower(trim((string) $type));
        if ($typeLower === 'michael') {
            return redirect()->route('booking.appointments.calendar', ['type' => 'kunal']);
        }

        $validTypes = \App\Services\StaffPersonalCalendarFeedService::calendarTypeKeys();

        if (! in_array($typeLower, $validTypes, true)) {
            return redirect()->route('booking.appointments.calendar', [
                'type' => \App\Services\StaffPersonalCalendarFeedService::FALLBACK_CALENDAR_TYPE,
            ]);
        }

        $type = $typeLower;

        if (! $this->viewerMayOpenBookingCalendarType($type)) {
            abort(403, 'You can only view your own calendar.');
        }

        $localConsultantId = $this->calendarLocalConsultantIdForType($type);
        $appointmentsQuery = BookingAppointment::with(['client', 'consultant']);
        if ($localConsultantId !== null) {
            $appointmentsQuery->where('consultant_id', $localConsultantId);
        } else {
            $appointmentsQuery->where(function ($query) use ($type) {
                $query->whereHas('consultant', function ($q) use ($type) {
                    $q->where('calendar_type', $type);
                })->orWhereNull('consultant_id');
            });
        }
        $appointmentsQuery
            ->where('appointment_datetime', '>', Carbon::now(config('app.timezone')))
            ->orderBy('appointment_datetime');
        StaffClientVisibility::restrictBookingAppointmentEloquentQuery($appointmentsQuery);
        $appointments = $appointmentsQuery->get();

        $calendarTitle = \App\Services\StaffPersonalCalendarFeedService::labelForCalendarType($type);

        $stats = $this->calendarHeaderStatsForType($type);

        $consultants = AppointmentConsultant::active()->get();
        $calendarMode = 'booking';
        $calendarStaffId = null;
        $canManagePersonalEvents = true;

        // Use FullCalendar v7 version
        return view('crm.booking.appointments.calendar-v7', compact(
            'type',
            'appointments',
            'calendarTitle',
            'stats',
            'consultants',
            'calendarMode',
            'calendarStaffId',
            'canManagePersonalEvents'
        ));
    }

    /**
     * Personal calendar for a staff member with calendar access (reminders / follow-ups / other).
     */
    public function calendarForStaff(int $staff)
    {
        $target = $this->findPersonalCalendarStaffOrAbort($staff);
        $viewer = Auth::guard('admin')->user();
        if (! $viewer instanceof Staff || ! $viewer->canAccessPersonalCalendar()) {
            abort(403, 'Personal calendar access has not been granted.');
        }
        if (! $this->personalCalendarFeed->canViewPersonalCalendarOf($viewer, $target)) {
            abort(403, 'You can only view your own personal calendar.');
        }

        $type = 'personal';
        $calendarMode = 'personal';
        $calendarStaffId = (int) $target->id;
        $calendarTitle = trim(($target->first_name ?? '') . ' ' . ($target->last_name ?? '')) ?: ('Staff #' . $target->id);
        $stats = $this->personalCalendarHeaderStatsForStaff($target);
        $appointments = collect();
        $consultants = AppointmentConsultant::active()->get();
        $canManagePersonalEvents = (int) $viewer->id === (int) $target->id
            || $viewer->hasEffectiveSuperAdminPrivileges();

        return view('crm.booking.appointments.calendar-v7', compact(
            'type',
            'appointments',
            'calendarTitle',
            'stats',
            'consultants',
            'calendarMode',
            'calendarStaffId',
            'canManagePersonalEvents'
        ));
    }

    protected function findPersonalCalendarStaffOrAbort(int $staffId): Staff
    {
        $target = Staff::query()->where('id', $staffId)->where('status', 1)->first();
        if (! $target || ! $target->canAccessPersonalCalendar()) {
            abort(404, 'Staff calendar not found.');
        }

        return $target;
    }

    /**
     * @return array{this_month: int, today: int, upcoming: int, pending: int, paid: int, no_show: int}
     */
    protected function personalCalendarHeaderStatsForStaff(Staff $staff): array
    {
        $tz = config('app.timezone');
        $today = Carbon::today($tz);
        $monthStart = $today->copy()->startOfMonth();
        $monthEnd = $today->copy()->endOfMonth()->addDay();
        $now = Carbon::now($tz);

        $base = Request::create('/', 'GET', [
            'type' => 'personal',
            'staff_id' => $staff->id,
            'start' => $monthStart->toIso8601String(),
            'end' => $monthEnd->toIso8601String(),
        ]);
        $monthEvents = $this->staffCalendarFeed->eventsForCalendarRequest($base);
        $monthFollowUps = $this->personalCalendarFeed->followUpsForStaff($staff, $base);
        $monthRows = $this->personalCalendarFeed->deduplicateBookingFeedEvents(
            array_merge($monthEvents, $monthFollowUps)
        );

        $todayCount = 0;
        $upcomingCount = 0;
        foreach ($monthRows as $row) {
            $start = $row['starts_at'] ?? $row['appointment_datetime'] ?? null;
            if (! $start) {
                continue;
            }
            try {
                $dt = Carbon::parse($start, $tz);
            } catch (Exception) {
                continue;
            }
            if ($dt->isSameDay($today)) {
                $todayCount++;
            }
            if ($dt->gte($now)) {
                $upcomingCount++;
            }
        }

        return [
            'this_month' => count($monthRows),
            'today' => $todayCount,
            'upcoming' => $upcomingCount,
            'pending' => 0,
            'paid' => 0,
            'no_show' => 0,
        ];
    }

    /**
     * Update appointment status
     */
    public function updateStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:pending,paid,confirmed,completed,cancelled,no_show,rescheduled',
            'cancellation_reason' => 'required_if:status,cancelled|nullable|string|max:500'
        ]);

        $currentUser = Auth::guard('admin')->user() ?? Auth::user();
        if ($request->status === 'completed' && $currentUser && ($currentUser instanceof Admin || (isset($currentUser->type) && $currentUser->type === 'client'))) {
            return response()->json([
                'status' => false,
                'success' => false,
                'message' => 'Clients cannot complete appointments. Appointment completion must be confirmed by staff.',
            ], 403);
        }

        $appointment = BookingAppointment::findOrFail($id);
        $this->assertBookingAppointmentAccess($appointment);

        $oldStatus = $appointment->status;
        $appointment->status = $request->status;

        // Set timestamp based on status
        switch ($request->status) {
            case 'confirmed':
                $appointment->confirmed_at = now();
                break;
            case 'completed':
                $appointment->completed_at = now();
                break;
            case 'cancelled':
                $appointment->cancelled_at = now();
                $appointment->cancellation_reason = $request->cancellation_reason ?? null;
                if (\Illuminate\Support\Facades\Schema::hasColumn('booking_appointments', 'website_status_code')) {
                    $appointment->website_status_code = 3;
                }
                break;
        }

        $appointment->save();

        $syncError = null;
        $hasWebsiteId = ! empty($appointment->bansal_appointment_id);
        $shouldSyncStatus = in_array($request->status, ['cancelled', 'completed', 'confirmed'], true);

        if ($shouldSyncStatus) {
            if ($hasWebsiteId) {
                try {
                    $this->syncService->pushStatusUpdate(
                        $appointment,
                        $request->status,
                        $request->status === 'cancelled' ? $request->cancellation_reason : null
                    );

                    $appointment->forceFill([
                        'last_synced_at' => now(),
                        'sync_status' => 'synced',
                        'sync_error' => null,
                    ])->save();
                } catch (Exception $e) {
                    $syncError = $e->getMessage();

                    Log::error('Failed to sync appointment status with Bansal API', [
                        'appointment_id' => $appointment->id,
                        'bansal_appointment_id' => $appointment->bansal_appointment_id,
                        'status' => $request->status,
                        'error' => $syncError,
                    ]);

                    $appointment->forceFill([
                        'sync_status' => 'error',
                        'sync_error' => $syncError,
                    ])->save();
                }
            } else {
                Log::info('Skipping Bansal sync because appointment is missing bansal_appointment_id', [
                    'appointment_id' => $appointment->id,
                    'status' => $request->status,
                ]);
            }
        }

        // Log activity using existing codebase pattern (only if client exists)
        if ($appointment->client_id) {
            $activityLog = new ActivitiesLog;
            $activityLog->client_id = $appointment->client_id;
            $activityLog->created_by = Auth::id();
            $activityLog->subject = 'Booking appointment status updated';
            $activityLog->description = '<p><strong>Status changed:</strong> ' . ucfirst($oldStatus) . ' → ' . ucfirst($request->status) . '</p>' .
                ($request->cancellation_reason ? '<p><strong>Reason:</strong> ' . e($request->cancellation_reason) . '</p>' : '');
            $activityLog->task_status = 0;
            $activityLog->pin = 0;
            $activityLog->activity_type = 'activity';
            $activityLog->save();
        }

        // Send cancellation confirmation email to client if requested
        if ($request->status === 'cancelled' && $request->boolean('send_cancellation_confirmation')) {
            try {
                $notificationService = app(\App\Services\BansalAppointmentSync\NotificationService::class);
                $notificationService->sendCancellationConfirmationEmail(
                    $appointment->fresh(),
                    $request->cancellation_reason
                );
            } catch (Exception $e) {
                Log::error('Failed to send appointment cancellation confirmation email', [
                    'appointment_id' => $appointment->id,
                    'client_email' => $appointment->client_email,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        }

        if ($request->status === 'cancelled') {
            if ($syncError) {
                $message = 'Cancelled in CRM, but the Bansal Lawyers website was not updated: ' . $syncError;
            } elseif ($hasWebsiteId) {
                $message = 'Booking cancelled in CRM and on the Bansal Lawyers website.';
            } else {
                $message = 'Booking cancelled in CRM.';
            }
        } else {
            $message = $syncError
                ? 'Status updated locally. Sync with website failed: ' . $syncError
                : 'Status updated successfully';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'sync_error' => $syncError
        ]);
    }

    /**
     * Mark a free booking as paid after an offline payment.
     */
    public function markManualPayment($id)
    {
        $appointment = BookingAppointment::findOrFail($id);
        $this->assertBookingAppointmentAccess($appointment);

        if ($appointment->is_paid && $appointment->payment_status === 'completed') {
            return response()->json([
                'success' => false,
                'message' => 'This appointment is already marked as Paid.',
            ], 422);
        }

        $amount = 150.00;
        $appointment->forceFill([
            'status' => 'paid',
            'is_paid' => true,
            'payment_status' => 'completed',
            'payment_method' => 'manual',
            'paid_at' => now(),
            'amount' => $amount,
            'final_amount' => $amount,
        ])->save();

        if ($appointment->client_id) {
            $activityLog = new ActivitiesLog;
            $activityLog->client_id = $appointment->client_id;
            $activityLog->created_by = Auth::id();
            $activityLog->subject = 'Booking appointment payment marked paid';
            $activityLog->description = '<p><strong>Payment:</strong> Free → Paid (received manually, $150)</p>';
            $activityLog->task_status = 0;
            $activityLog->pin = 0;
            $activityLog->activity_type = 'activity';
            $activityLog->save();
        }

        return response()->json([
            'success' => true,
            'message' => 'Payment type updated from Free to Paid.',
            'is_paid' => true,
            'status' => $appointment->status,
        ]);
    }

    /**
     * Mark a free booking as a $150 pending payment. Does not email a payment link.
     */
    public function requestPayment($id)
    {
        $appointment = BookingAppointment::findOrFail($id);
        $this->assertBookingAppointmentAccess($appointment);

        if ($appointment->is_paid && $appointment->payment_status === 'completed') {
            return response()->json([
                'success' => false,
                'message' => 'This appointment is already marked as Paid.',
            ], 422);
        }

        if (in_array($appointment->status, ['cancelled', 'completed'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Payment cannot be requested for a cancelled or completed appointment.',
            ], 422);
        }

        $amount = 150.00;
        $appointment->forceFill([
            'amount' => $amount,
            'final_amount' => $amount,
            'payment_status' => 'pending',
            'is_paid' => false,
        ])->save();

        if ($appointment->client_id) {
            $activityLog = new ActivitiesLog;
            $activityLog->client_id = $appointment->client_id;
            $activityLog->created_by = Auth::id();
            $activityLog->subject = 'Booking appointment payment requested';
            $activityLog->description = '<p><strong>Payment:</strong> $150 payment requested. No payment-link email was sent from the calendar.</p>';
            $activityLog->task_status = 0;
            $activityLog->pin = 0;
            $activityLog->activity_type = 'activity';
            $activityLog->save();
        }

        return response()->json([
            'success' => true,
            'message' => 'Appointment marked as a $150 pending payment. No payment-link email was sent.',
            'is_paid' => false,
            'status' => $appointment->status,
        ]);
    }

    /**
     * Update consultant assignment
     */
    public function updateConsultant(Request $request, $id)
    {
        try {
            $appointment = BookingAppointment::findOrFail($id);
            $this->assertBookingAppointmentAccess($appointment);

            $request->validate([
                'consultant_id' => 'required|exists:appointment_consultants,id'
            ]);

            if (\App\Support\AjayBookingBlackout::blocksConsultantId(
                $request->consultant_id,
                $appointment->appointment_datetime
            )) {
                return response()->json([
                    'success' => false,
                    'message' => \App\Support\AjayBookingBlackout::message(),
                ], 422);
            }

            $oldConsultantId = $appointment->consultant_id;
            $appointment->consultant_id = $request->consultant_id;

            // assigned_by_admin_id stores CRM staff id (admin guard uses staff provider)
            $staffId = Auth::id();
            if ($staffId && Staff::where('id', $staffId)->exists()) {
                $appointment->assigned_by_admin_id = $staffId;
            }

            $appointment->save();

            // Log activity using existing codebase pattern (only if client exists)
            if ($appointment->client_id) {
                $consultant = AppointmentConsultant::find($request->consultant_id);
                $activityLog = new ActivitiesLog;
                $activityLog->client_id = $appointment->client_id;
                $activityLog->created_by = Auth::id();
                $activityLog->subject = 'Booking appointment consultant reassigned';
                $activityLog->description = '<p><strong>Consultant assigned:</strong> ' . ($consultant ? e($consultant->name) : 'N/A') . '</p>';
                $activityLog->task_status = 0;
                $activityLog->pin = 0;
                $activityLog->activity_type = 'activity';
                $activityLog->save();
            }

            return response()->json([
                'success' => true,
                'message' => 'Consultant assigned successfully'
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Return JSON for validation errors
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            // Return JSON for not found errors
            return response()->json([
                'success' => false,
                'message' => 'Appointment not found'
            ], 404);
        } catch (\Illuminate\Database\QueryException $e) {
            // Log database-specific errors with more details
            $errorCode = $e->getCode();
            $errorMessage = $e->getMessage();

            Log::error('Database error updating consultant', [
                'appointment_id' => $id,
                'error_code' => $errorCode,
                'error_message' => $errorMessage,
                'sql_state' => $e->errorInfo[0] ?? null,
                'sql_code' => $e->errorInfo[1] ?? null,
                'sql_message' => $e->errorInfo[2] ?? null,
                'trace' => $e->getTraceAsString()
            ]);

            // Check for specific database errors
            if (strpos($errorMessage, 'assigned_by_admin_id') !== false) {
                return response()->json([
                    'success' => false,
                    'message' => 'Error: assigned_by_admin_id column issue. Please check database schema.'
                ], 500);
            }

            if (strpos($errorMessage, 'foreign key constraint') !== false || strpos($errorMessage, 'a foreign key constraint fails') !== false) {
                return response()->json([
                    'success' => false,
                    'message' => 'Foreign key constraint violation. The admin user may not exist in the system.'
                ], 500);
            }

            if (strpos($errorMessage, "doesn't exist") !== false || strpos($errorMessage, 'Unknown column') !== false) {
                return response()->json([
                    'success' => false,
                    'message' => 'Database column missing. Please run migrations on production server.'
                ], 500);
            }

            // Return JSON for any other database errors
            return response()->json([
                'success' => false,
                'message' => 'Database error occurred while updating consultant. Please check server logs.'
            ], 500);
        } catch (\Exception $e) {
            // Log the error
            Log::error('Error updating consultant', [
                'appointment_id' => $id,
                'error' => $e->getMessage(),
                'error_code' => $e->getCode(),
                'trace' => $e->getTraceAsString()
            ]);

            // Return JSON for any other errors
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while updating consultant. Please try again.'
            ], 500);
        }
    }

    /**
     * Update meeting type
     */
    public function updateMeetingType(Request $request, $id)
    {
        try {
            $appointment = BookingAppointment::findOrFail($id);
            $this->assertBookingAppointmentAccess($appointment);

            $request->validate([
                'meeting_type' => 'required|in:in_person,phone,video'
            ]);

            // Validate: Video meeting type is only allowed for paid appointments
            if ($request->meeting_type === 'video' && !$appointment->is_paid) {
                return response()->json([
                    'success' => false,
                    'message' => 'Video meeting type is only available for paid appointments.'
                ], 422);
            }

            $oldMeetingType = $appointment->meeting_type;
            $appointment->meeting_type = $request->meeting_type;
            $appointment->save();

            // Log activity using existing codebase pattern (only if client exists)
            if ($appointment->client_id) {
                $oldDisplay = ucfirst(str_replace('_', ' ', $oldMeetingType));
                $newDisplay = ucfirst(str_replace('_', ' ', $request->meeting_type));

                $activityLog = new ActivitiesLog;
                $activityLog->client_id = $appointment->client_id;
                $activityLog->created_by = Auth::id();
                $activityLog->subject = 'Booking appointment meeting type updated';
                $activityLog->description = '<p><strong>Meeting type changed:</strong> ' . $oldDisplay . ' → ' . $newDisplay . '</p>';
                $activityLog->task_status = 0;
                $activityLog->pin = 0;
                $activityLog->activity_type = 'activity';
                $activityLog->save();
            }

            return response()->json([
                'success' => true,
                'message' => 'Meeting type updated successfully',
                'meeting_type' => $appointment->meeting_type
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Appointment not found'
            ], 404);
        } catch (\Exception $e) {
            Log::error('Error updating meeting type', [
                'appointment_id' => $id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while updating meeting type. Please try again.'
            ], 500);
        }
    }

    /**
     * Update appointment date and time only (list modal / AJAX).
     * Preserves meeting type and preferred language from the existing record,
     * then delegates to update() for validation, slot checks, and Bansal sync.
     */
    public function updateDatetime(Request $request, $id)
    {
        $appointment = BookingAppointment::findOrFail($id);
        $this->assertBookingAppointmentAccess($appointment);

        $request->validate([
            'appointment_date' => 'required|date',
            'appointment_time' => 'required|date_format:H:i',
        ]);

        $request->merge([
            'meeting_type' => $appointment->meeting_type ?: 'in_person',
            'preferred_language' => $appointment->preferred_language ?: 'English',
        ]);

        return $this->update($request, $id);
    }

    /**
     * Update appointment date/time, meeting type, and preferred language (full edit form).
     */
    public function update(Request $request, $id)
    {
        $appointment = BookingAppointment::findOrFail($id);
        $this->assertBookingAppointmentAccess($appointment);

        $request->validate([
            'appointment_date' => 'required|date',
            'appointment_time' => 'required|date_format:H:i',
            'meeting_type' => 'required|in:in_person,phone,video',
            'preferred_language' => 'required|string|in:English,Hindi,Punjabi',
        ]);

        // Validate: Video meeting type is only allowed for paid appointments
        if ($request->meeting_type === 'video' && !$appointment->is_paid) {
            return $this->handleUpdateError($request, 'Video meeting type is only available for paid appointments.', 422);
        }

        $oldDatetime = $appointment->appointment_datetime;
        $oldMeetingType = $appointment->meeting_type;
        $oldPreferredLanguage = $appointment->preferred_language ?? 'English';

        try {
            $newDatetime = Carbon::createFromFormat(
                'Y-m-d H:i',
                $request->appointment_date . ' ' . $request->appointment_time,
                config('app.timezone')
            );
        } catch (Exception $e) {
            return $this->handleUpdateError($request, 'Invalid date or time provided.', 422, $e->getMessage());
        }

        // Check if anything has changed
        $datetimeChanged = !$oldDatetime || !$oldDatetime->equalTo($newDatetime);
        $meetingTypeChanged = $oldMeetingType !== $request->meeting_type;
        $preferredLanguageChanged = $oldPreferredLanguage !== $request->preferred_language;

        if (!$datetimeChanged && !$meetingTypeChanged && !$preferredLanguageChanged) {
            $message = 'No changes detected. Appointment details remain unchanged.';

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => $message,
                ]);
            }

            return redirect()
                ->back()
                ->with('success', $message);
        }

        if ($datetimeChanged) {
            if (\App\Support\AjayBookingBlackout::blocksConsultantId(
                $appointment->consultant_id,
                $newDatetime
            )) {
                return $this->handleUpdateError(
                    $request,
                    \App\Support\AjayBookingBlackout::message(),
                    422
                );
            }

            $slotStart = $newDatetime->copy()->startOfMinute();
            $slotEnd = $slotStart->copy()->addMinute();
            $sameTimeExists = BookingAppointment::query()
                ->where('id', '!=', $appointment->id)
                ->whereNotIn('status', ['cancelled', 'no_show', 'rescheduled'])
                ->where('appointment_datetime', '>=', $slotStart)
                ->where('appointment_datetime', '<', $slotEnd)
                ->exists();

            if ($sameTimeExists) {
                return $this->handleUpdateError(
                    $request,
                    'Booking of same time is already exist . Pls chose other slot.',
                    422
                );
            }
        }

        // Update appointment fields in local database FIRST (always update locally)
        if ($datetimeChanged) {
            $appointment->appointment_datetime = $newDatetime;
            $appointment->timeslot_full = $newDatetime->format('h:i A');
        }

        if ($meetingTypeChanged) {
            $appointment->meeting_type = $request->meeting_type;
        }

        if ($preferredLanguageChanged) {
            $appointment->preferred_language = $request->preferred_language;
        }

        // Try to sync with Bansal API if any field changed AND bansal_appointment_id exists
        $syncError = null;
        $apiSynced = false;
        $newBansalAppointmentId = null;

        if (($datetimeChanged || $meetingTypeChanged || $preferredLanguageChanged) && !empty($appointment->bansal_appointment_id)) {
            try {
                // Determine which fields to send to API
                // Always send date and time (use new values if changed, otherwise current values)
                $apiDate = $datetimeChanged ? $request->appointment_date : $appointment->appointment_datetime->format('Y-m-d');
                $apiTime = $datetimeChanged ? $request->appointment_time : $appointment->appointment_datetime->format('H:i');

                // Always send meeting_type - use new value if changed, otherwise current appointment value
                // API requires meeting_type when preferred_language is sent, so always send it
                $apiMeetingType = $meetingTypeChanged ? $request->meeting_type : ($appointment->meeting_type ?? 'in_person');

                // Always send preferred_language - use new value if changed, otherwise current appointment value
                // API requires preferred_language when meeting_type is sent, so always send it
                $apiPreferredLanguage = $preferredLanguageChanged ? $request->preferred_language : ($appointment->preferred_language ?? 'English');

                $apiResponse = $this->bansalApiClient->rescheduleAppointment(
                    (int) $appointment->bansal_appointment_id,
                    $apiDate,
                    $apiTime,
                    $apiMeetingType,
                    $apiPreferredLanguage
                );

                if ($apiResponse['success'] ?? false) {
                    $apiSynced = true;
                    $appointment->last_synced_at = now();
                    $appointment->sync_status = 'synced';
                    $appointment->sync_error = null;
                } else {
                    $errorMessage = $apiResponse['message'] ?? 'Failed to update appointment on website.';
                    $errors = $apiResponse['errors'] ?? [];

                    // Check if error is "invalid appointment id" - if so, try to create new appointment
                    if (
                        strpos(strtolower($errorMessage), 'appointment id is invalid') !== false ||
                        (isset($errors['appointment_id']) && strpos(strtolower(implode(' ', $errors['appointment_id'])), 'invalid') !== false)
                    ) {

                        // Try to create new appointment via API
                        try {
                            $newBansalAppointmentId = $this->createAppointmentViaApi($appointment, $request, $datetimeChanged, $meetingTypeChanged, $preferredLanguageChanged);

                            if ($newBansalAppointmentId) {
                                // Update appointment with new bansal_appointment_id
                                $appointment->bansal_appointment_id = $newBansalAppointmentId;
                                $appointment->last_synced_at = now();
                                $appointment->sync_status = 'synced';
                                $appointment->sync_error = null;
                                $apiSynced = true;
                            } else {
                                $syncError = 'Failed to create appointment on website. Original error: ' . $errorMessage;
                                $appointment->sync_status = 'error';
                                $appointment->sync_error = $syncError;
                            }
                        } catch (Exception $createException) {
                            $syncError = 'Failed to create appointment on website: ' . $createException->getMessage();
                            $appointment->sync_status = 'error';
                            $appointment->sync_error = $syncError;

                            Log::warning('Failed to create appointment via API after invalid ID error', [
                                'appointment_id' => $appointment->id,
                                'old_bansal_appointment_id' => $appointment->bansal_appointment_id,
                                'error' => $createException->getMessage(),
                            ]);
                        }
                    } else {
                        // Other API error (not invalid ID)
                        $syncError = $errorMessage;
                        $appointment->sync_status = 'error';
                        $appointment->sync_error = $syncError;
                    }
                }
            } catch (Exception $e) {
                $syncError = $e->getMessage();

                // Check if error is "invalid appointment id" - if so, try to create new appointment
                if (strpos(strtolower($syncError), 'appointment id is invalid') !== false) {
                    // Try to create new appointment via API
                    try {
                        $newBansalAppointmentId = $this->createAppointmentViaApi($appointment, $request, $datetimeChanged, $meetingTypeChanged, $preferredLanguageChanged);

                        if ($newBansalAppointmentId) {
                            // Update appointment with new bansal_appointment_id
                            $appointment->bansal_appointment_id = $newBansalAppointmentId;
                            $appointment->last_synced_at = now();
                            $appointment->sync_status = 'synced';
                            $appointment->sync_error = null;
                            $apiSynced = true;
                            $syncError = null; // Clear error since we successfully created new appointment
                        } else {
                            $syncError = 'Failed to create appointment on website. Original error: ' . $syncError;
                            $appointment->sync_status = 'error';
                            $appointment->sync_error = $syncError;
                        }
                    } catch (Exception $createException) {
                        $createErrorMessage = $createException->getMessage();

                        // Provide user-friendly error messages based on error type
                        if (
                            stripos($createErrorMessage, 'time is outside of available booking hours') !== false ||
                            stripos($createErrorMessage, 'outside of available booking hours') !== false
                        ) {
                            $syncError = 'The selected appointment time is not available for booking. Please choose a different time slot.';
                        } elseif (
                            stripos($createErrorMessage, 'time slot') !== false ||
                            stripos($createErrorMessage, 'slot') !== false
                        ) {
                            $syncError = 'The selected time slot is not available. Please choose a different time.';
                        } else {
                            $syncError = 'Failed to create appointment on website: ' . $createErrorMessage;
                        }

                        $appointment->sync_status = 'error';
                        $appointment->sync_error = $syncError;

                        Log::warning('Failed to create appointment via API after invalid ID error', [
                            'appointment_id' => $appointment->id,
                            'old_bansal_appointment_id' => $appointment->bansal_appointment_id,
                            'error' => $createErrorMessage,
                            'appointment_date' => $appointment->appointment_datetime->format('Y-m-d'),
                            'appointment_time' => $appointment->appointment_datetime->format('H:i'),
                        ]);
                    }
                } else {
                    // Other exception (not invalid ID)
                    $appointment->sync_status = 'error';
                    $appointment->sync_error = $syncError;

                    // Log other exceptions (not invalid ID errors)
                    Log::warning('Failed to sync appointment update with Bansal API', [
                        'appointment_id' => $appointment->id,
                        'bansal_appointment_id' => $appointment->bansal_appointment_id,
                        'error' => $syncError,
                    ]);
                }

                // Note: We don't log here if it was an "invalid ID" error because:
                // - If creation succeeded: $syncError is null, so no log needed
                // - If creation failed: Already logged in the inner catch block above
            }
        } else {
            // No bansal_appointment_id, so just update locally
            if ($datetimeChanged || $meetingTypeChanged || $preferredLanguageChanged) {
                $appointment->sync_status = 'new';
                $appointment->sync_error = null;
            }
        }

        $appointment->save();

        // Log activity if client exists
        if ($appointment->client_id) {
            $activityLog = new ActivitiesLog;
            $activityLog->client_id = $appointment->client_id;
            $activityLog->created_by = Auth::id();
            $activityLog->task_status = 0;
            $activityLog->pin = 0;
            $activityLog->activity_type = 'activity';

            $descriptionParts = [];

            if ($datetimeChanged) {
                $from = $oldDatetime ? $oldDatetime->format('d M Y, h:i A') : 'N/A';
                $to = $newDatetime->format('d M Y, h:i A');
                $descriptionParts[] = sprintf(
                    '<p><strong>Appointment rescheduled:</strong> %s → %s</p>',
                    e($from),
                    e($to)
                );
            }

            if ($meetingTypeChanged) {
                $oldDisplay = ucfirst(str_replace('_', ' ', $oldMeetingType));
                $newDisplay = ucfirst(str_replace('_', ' ', $request->meeting_type));
                $descriptionParts[] = sprintf(
                    '<p><strong>Meeting type changed:</strong> %s → %s</p>',
                    e($oldDisplay),
                    e($newDisplay)
                );
            }

            if ($preferredLanguageChanged) {
                $descriptionParts[] = sprintf(
                    '<p><strong>Preferred language changed:</strong> %s → %s</p>',
                    e($oldPreferredLanguage),
                    e($request->preferred_language)
                );
            }

            if (!empty($descriptionParts)) {
                $activityLog->subject = 'Booking appointment updated';
                $activityLog->description = implode('', $descriptionParts);
                $activityLog->save();
            }
        }

        // Build success message
        $messageParts = [];
        if ($datetimeChanged) {
            $messageParts[] = 'date and time';
        }
        if ($meetingTypeChanged) {
            $messageParts[] = 'meeting type';
        }
        if ($preferredLanguageChanged) {
            $messageParts[] = 'preferred language';
        }

        $message = 'Appointment ' . implode(', ', $messageParts) . ' updated successfully.';

        // Add warning if API sync failed
        if ($syncError) {
            $message .= ' However, sync with website failed: ' . $syncError;
        } elseif ($newBansalAppointmentId) {
            $message .= ' Note: A new appointment was created on the website (previous appointment ID was invalid).';
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'appointment_datetime' => $appointment->appointment_datetime->toIso8601String(),
            ]);
        }

        return redirect()
            ->route('booking.appointments.show', $appointment->id)
            ->with('success', $message);
    }

    /**
     * Create appointment via Bansal API when update fails due to invalid appointment ID
     */
    protected function createAppointmentViaApi(BookingAppointment $appointment, Request $request, bool $datetimeChanged, bool $meetingTypeChanged, bool $preferredLanguageChanged): ?int
    {
        try {
            // Use updated values from appointment object (already updated locally but not saved yet)
            // Map meeting_type from database format to API format
            $currentMeetingType = $meetingTypeChanged ? $request->meeting_type : ($appointment->meeting_type ?? 'in_person');
            $meetingTypeForApi = match ($currentMeetingType) {
                'video' => 'video-call',
                'in_person' => 'in-person',
                'phone' => 'phone',
                default => 'in-person'
            };

            // Get updated datetime
            $appointmentDatetime = $datetimeChanged ? $appointment->appointment_datetime : $appointment->appointment_datetime;

            // Get updated preferred language
            $currentPreferredLanguage = $preferredLanguageChanged ? $request->preferred_language : ($appointment->preferred_language ?? 'English');

            // Determine specific_service from enquiry_type or service_type
            $specificService = $this->determineSpecificService($appointment);

            // Build payload for createAppointment API
            $payload = [
                'full_name' => $appointment->client_name,
                'email' => $appointment->client_email,
                'phone' => $appointment->client_phone ?? '',
                'appointment_date' => $appointmentDatetime->format('Y-m-d'),
                'appointment_time' => $appointmentDatetime->format('H:i'),
                'appointment_datetime' => $appointmentDatetime->format('Y-m-d H:i:s'),
                'duration_minutes' => $appointment->duration_minutes ?? 15,
                'location' => $appointment->location ?? 'melbourne',
                'meeting_type' => $meetingTypeForApi,
                'preferred_language' => $currentPreferredLanguage,
                'specific_service' => $specificService,
                'enquiry_type' => $appointment->enquiry_type ?? 'pr_complex',
                'service_type' => $appointment->service_type ?? 'Permanent Residency',
                'enquiry_details' => $appointment->enquiry_details ?? '',
                'is_paid' => $appointment->is_paid ?? false,
                'amount' => $appointment->amount ?? 0,
                'final_amount' => $appointment->final_amount ?? 0,
                'payment_status' => $appointment->payment_status ?? ($appointment->is_paid ? 'pending' : null),
                'slot_overwrite' => 0,
            ];

            $apiResponse = $this->bansalApiClient->createAppointment($payload);

            if ($apiResponse['success'] ?? false) {
                // Extract new bansal_appointment_id from response
                if (isset($apiResponse['data']['id'])) {
                    return (int) $apiResponse['data']['id'];
                } elseif (isset($apiResponse['data']['appointment_id'])) {
                    return (int) $apiResponse['data']['appointment_id'];
                } elseif (isset($apiResponse['appointment_id'])) {
                    return (int) $apiResponse['appointment_id'];
                }
            }

            Log::warning('Bansal API createAppointment returned success but no appointment ID', [
                'appointment_id' => $appointment->id,
                'response' => $apiResponse,
            ]);

            return null;
        } catch (BansalExternalAppointmentCreateSkippedException) {
            if (! empty($appointment->bansal_appointment_id)) {
                return (int) $appointment->bansal_appointment_id;
            }

            return BansalApiClient::allocateLocalAppointmentId();
        } catch (Exception $e) {
            $errorMessage = $e->getMessage();

            // Log as WARNING instead of ERROR since this is expected in some cases
            // (e.g., when time slot is not available)
            Log::warning('Failed to create appointment via API', [
                'appointment_id' => $appointment->id,
                'error' => $errorMessage,
                'appointment_date' => $appointment->appointment_datetime->format('Y-m-d'),
                'appointment_time' => $appointment->appointment_datetime->format('H:i'),
            ]);

            // Re-throw the exception so it can be handled by the caller
            throw $e;
        }
    }

    /**
     * Determine specific_service for API based on appointment data
     */
    protected function determineSpecificService(BookingAppointment $appointment): string
    {
        $product = \App\Support\BookingCatalogue::productByDbServiceId((int) ($appointment->service_id ?? 0));
        if ($product) {
            return (string) $product['specific_service'];
        }

        if ($appointment->enquiry_type) {
            $enquiryType = strtolower($appointment->enquiry_type);
            if (strpos($enquiryType, 'overseas') !== false || $enquiryType === 'international') {
                return 'overseas-enquiry';
            }
        }

        return $appointment->is_paid ? 'paid-consultation' : 'consultation';
    }

    protected function handleUpdateError(Request $request, string $message, int $status = 422, $context = null)
    {
        if ($context) {
            Log::warning('Booking appointment update failed', [
                'message' => $message,
                'context' => $context,
            ]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => false,
                'message' => $message,
            ], $status);
        }

        return redirect()
            ->back()
            ->withInput()
            ->with('error', $message);
    }

    /**
     * Add admin note
     */
    public function addNote(Request $request, $id)
    {
        $appointment = BookingAppointment::findOrFail($id);
        $this->assertBookingAppointmentAccess($appointment);

        $request->validate([
            'note' => 'required|string|max:2000'
        ]);

        $timestamp = now()->format('Y-m-d H:i');
        $adminName = Auth::user()->first_name . ' ' . Auth::user()->last_name;
        $newNote = "[{$timestamp} - {$adminName}]\n" . $request->note;

        $appointment->admin_notes = $appointment->admin_notes
            ? $appointment->admin_notes . "\n\n" . $newNote
            : $newNote;

        $appointment->save();

        // Log activity using existing codebase pattern
        if ($appointment->client_id) {
            $activityLog = new ActivitiesLog;
            $activityLog->client_id = $appointment->client_id;
            $activityLog->created_by = Auth::id();
            $activityLog->subject = 'Note added to booking appointment';
            $activityLog->description = '<p>' . e($request->note) . '</p>';
            $activityLog->task_status = 0;
            $activityLog->pin = 0;
            $activityLog->activity_type = 'activity';
            $activityLog->save();
        }

        return response()->json([
            'success' => true,
            'message' => 'Note added successfully',
            'notes' => $appointment->admin_notes
        ]);
    }

    /**
     * Sync dashboard
     */
    public function syncDashboard()
    {
        // Get sync logs with pagination
        $syncLogs = AppointmentSyncLog::orderBy('created_at', 'desc')->paginate(20);

        // Get last successful sync
        $lastSync = AppointmentSyncLog::where('status', 'success')
            ->latest('created_at')
            ->first();

        $pollingEnabled = filter_var(config('services.bansal_api.polling_enabled', false), FILTER_VALIDATE_BOOLEAN);
        $scheduledPolling = filter_var(config('services.bansal_api.scheduled_polling_enabled', false), FILTER_VALIDATE_BOOLEAN);
        $pollingApiUrl = rtrim((string) config('services.bansal_api.url'), '/') . '/appointments/recent';

        // Determine system status
        $lastLog = AppointmentSyncLog::latest('created_at')->first();
        $systemStatus = [
            'status' => 'success',
            'message' => 'All systems operational',
        ];

        if (! $pollingEnabled) {
            $systemStatus = [
                'status' => 'warning',
                'message' => 'Website polling is disabled. Use website POST to CRM or enable BANSAL_APPOINTMENT_POLLING_ENABLED with BANSAL_API_URL pointing at the site poll API (local: http://127.0.0.1:3000/api/crm).',
            ];
        } elseif ($lastLog) {
            if ($lastLog->status === 'failed') {
                $errorMessage = (string) ($lastLog->error_message ?? 'Unknown error');
                if (str_contains($errorMessage, 'status code 404')) {
                    $errorMessage .= ' — verify BANSAL_API_BASE_URL and that GET /appointments/recent exists on the API host.';
                }
                $systemStatus = [
                    'status' => 'error',
                    'message' => 'Last sync failed: ' . $errorMessage,
                ];
            } elseif ($lastLog->status === 'running') {
                $systemStatus = [
                    'status' => 'running',
                    'message' => 'Sync currently in progress',
                ];
            }
        }

        $nextSync = $scheduledPolling
            ? ($lastSync ? $lastSync->created_at->copy()->addMinutes(10)->diffForHumans() : 'Within 10 minutes')
            : 'Not scheduled (polling disabled in application)';

        // Calculate statistics
        $totalSyncs = AppointmentSyncLog::where('status', 'success')->count();
        $failedSyncs = AppointmentSyncLog::where('status', 'failed')->count();
        $totalAttempts = $totalSyncs + $failedSyncs;
        $successRate = $totalAttempts > 0 ? round(($totalSyncs / $totalAttempts) * 100) : 100;

        $syncStatsApptBase = BookingAppointment::query();
        StaffClientVisibility::restrictBookingAppointmentEloquentQuery($syncStatsApptBase);

        $stats = [
            'total_synced' => (clone $syncStatsApptBase)->count(),
            'today' => AppointmentSyncLog::whereDate('created_at', today())->count(),
            'failed' => $failedSyncs,
            'success_rate' => $successRate,
        ];

        return view('crm.booking.sync.dashboard', compact(
            'syncLogs',
            'systemStatus',
            'lastSync',
            'nextSync',
            'stats',
            'pollingEnabled',
            'scheduledPolling',
        ));
    }

    /**
     * Manual sync trigger (admin only)
     */
    public function manualSync(Request $request)
    {
        // Check authorization using Gate
        if (!Gate::allows('trigger-manual-sync')) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized access'
            ], 403);
        }

        if (! $this->syncService->isPollingEnabled()) {
            return response()->json([
                'success' => false,
                'message' => 'Website appointment polling is disabled. Enable BANSAL_APPOINTMENT_POLLING_ENABLED only when GET /appointments/recent is available on the configured API host.',
            ], 422);
        }

        try {
            $minutes = max(1, (int) $request->input('minutes', 1440));
            $stats = $this->syncService->syncRecentAppointments($minutes);

            // Log activity - no need to log this as it's already logged in AppointmentSyncLog

            return response()->json([
                'success' => true,
                'message' => 'Sync completed successfully',
                'stats' => $stats
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Sync failed: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Test Bansal / website poll API (GET .../appointments/recent).
     */
    public function syncTestConnection()
    {
        if (! Gate::allows('trigger-manual-sync')) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized access',
            ], 403);
        }

        if (! $this->syncService->isPollingEnabled()) {
            return response()->json([
                'success' => false,
                'message' => 'Website appointment polling is disabled. Set BANSAL_APPOINTMENT_POLLING_ENABLED=true and BANSAL_API_URL to the website poll base (e.g. http://127.0.0.1:3000/api/crm).',
            ], 422);
        }

        if (! $this->bansalApiClient->isConfigured()) {
            return response()->json([
                'success' => false,
                'message' => 'API token not configured. Set APPOINTMENT_API_BEARER_TOKEN (or BANSAL_API_TOKEN) to match BOOKING_SHARED_SECRET on the website.',
            ], 422);
        }

        $ok = $this->bansalApiClient->testConnection();

        return response()->json([
            'success' => $ok,
            'message' => $ok
                ? 'Connection successful. Poll URL: ' . rtrim((string) config('services.bansal_api.url'), '/') . '/appointments/recent'
                : 'Connection failed. Ensure the website is running (npm run dev) and GET /api/crm/appointments/recent accepts your bearer token.',
        ], $ok ? 200 : 502);
    }

    /**
     * Get appointment details as JSON (for modal/AJAX)
     */
    public function getAppointmentJson($id)
    {
        $appointment = BookingAppointment::with(['client', 'consultant', 'assignedBy'])->findOrFail($id);
        $this->assertBookingAppointmentAccess($appointment);
        $clientFile = $this->calendarExternalFeed->enrichClientFileLink([
            'client_id' => $appointment->client_id,
            'client_email' => $appointment->client_email,
            'client_phone' => $appointment->client_phone,
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $appointment->id,
                'bansal_appointment_id' => $appointment->bansal_appointment_id,
                'client_id' => $clientFile['client_id'] ?? $appointment->client_id,
                'client_id_encoded' => $clientFile['client_id_encoded'] ?? null,
                'client_detail_url' => $clientFile['client_detail_url'] ?? null,
                'client_name' => $appointment->client_name,
                'client_email' => $appointment->client_email,
                'client_phone' => $appointment->client_phone,
                'appointment_datetime' => $appointment->appointment_datetime,
                'formatted_date' => $appointment->formatted_date,
                'formatted_time' => $appointment->formatted_time,
                'timeslot_full' => $appointment->timeslot_full,
                'location' => $appointment->location,
                'location_display' => $appointment->location_display,
                'full_address' => $appointment->full_address,
                'service_type' => $appointment->service_type,
                'enquiry_type' => $appointment->enquiry_type,
                'enquiry_details' => $appointment->enquiry_details,
                'meeting_type' => $appointment->meeting_type,
                'preferred_language' => $appointment->preferred_language ?: 'English',
                'duration_minutes' => (int) ($appointment->duration_minutes ?: 15),
                'status' => $appointment->status,
                'status_badge' => $appointment->status_badge,
                'is_paid' => $appointment->is_paid,
                'final_amount' => $appointment->final_amount,
                'payment_status' => $appointment->payment_status,
                'payment_method' => $appointment->payment_method,
                'paid_at' => $appointment->paid_at?->format('d/m/Y h:i A'),
                'promo_code' => $appointment->promo_code,
                'admin_notes' => $appointment->admin_notes,
                'consultant' => $appointment->consultant ? [
                    'id' => $appointment->consultant->id,
                    'name' => $appointment->consultant->name,
                    'calendar_type' => $appointment->consultant->calendar_type,
                ] : null,
                'synced_from_bansal_at' => $appointment->synced_from_bansal_at?->format('d/m/Y h:i A'),
                'updated_at' => $appointment->updated_at?->format('d/m/Y h:i A'),
            ]
        ]);
    }

    /**
     * Send reminder manually
     */
    public function sendReminder(Request $request, $id)
    {
        $appointment = BookingAppointment::findOrFail($id);
        $this->assertBookingAppointmentAccess($appointment);

        $notificationService = app(\App\Services\BansalAppointmentSync\NotificationService::class);

        $request->validate([
            'type' => 'required|in:email,sms,both'
        ]);

        $results = [
            'email' => null,
            'sms' => null
        ];

        if (in_array($request->type, ['email', 'both'])) {
            $results['email'] = $notificationService->sendDetailedConfirmationEmail($appointment);
        }

        if (in_array($request->type, ['sms', 'both'])) {
            $results['sms'] = $notificationService->sendReminderSms($appointment);
        }

        $success = ($results['email'] !== false && $results['sms'] !== false);

        return response()->json([
            'success' => $success,
            'message' => $success ? 'Reminder sent successfully' : 'Failed to send reminder',
            'results' => $results
        ]);
    }

    /**
     * Get sync statistics
     */
    public function syncStats()
    {
        $appt24 = BookingAppointment::query()->where('created_at', '>=', now()->subDay());
        StaffClientVisibility::restrictBookingAppointmentEloquentQuery($appt24);

        $stats = [
            'today' => [
                'syncs' => AppointmentSyncLog::today()->count(),
                'successful' => AppointmentSyncLog::today()->success()->count(),
                'failed' => AppointmentSyncLog::today()->failed()->count(),
                'appointments_synced' => AppointmentSyncLog::today()->sum('appointments_new'),
            ],
            'last_24h' => [
                'appointments' => (clone $appt24)->count(),
                'pending' => (clone $appt24)->where('status', 'pending')->count(),
            ],
            'last_sync' => AppointmentSyncLog::latest('started_at')->first(),
        ];

        return response()->json([
            'success' => true,
            'stats' => $stats
        ]);
    }

    /**
     * Export appointments to CSV
     */
    public function export(Request $request)
    {
        $query = BookingAppointment::with(['client', 'consultant']);
        StaffClientVisibility::restrictBookingAppointmentEloquentQuery($query);

        // Apply same filters as index
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('consultant_id')) {
            $query->where('consultant_id', $request->consultant_id);
        }
        if ($request->filled('date_from')) {
            $query->whereDate('appointment_datetime', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('appointment_datetime', '<=', $request->date_to);
        }

        $appointments = $query->orderBy('appointment_datetime', 'desc')->get();

        $filename = 'booking_appointments_' . now()->format('Y-m-d_His') . '.csv';

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"$filename\"",
        ];

        $callback = function () use ($appointments) {
            $file = fopen('php://output', 'w');

            // Headers
            fputcsv($file, [
                'ID',
                'Website booking ID',
                'Client Name',
                'Email',
                'Phone',
                'Appointment Date',
                'Time',
                'Location',
                'Service Type',
                'Consultant',
                'Status',
                'Payment Status',
                'Amount',
                'Synced At'
            ], escape: '\\');

            // Data
            foreach ($appointments as $apt) {
                fputcsv($file, [
                    $apt->id,
                    $apt->bansal_appointment_id,
                    $apt->client_name,
                    $apt->client_email,
                    $apt->client_phone,
                    $apt->appointment_datetime->format('d/m/Y'),
                    $apt->timeslot_full ?? $apt->appointment_datetime->format('h:i A'),
                    $apt->location,
                    $apt->service_type,
                    $apt->consultant?->name ?? 'Unassigned',
                    $apt->status,
                    $apt->is_paid ? 'Paid' : 'Free',
                    $apt->is_paid ? $apt->final_amount : '0.00',
                    $apt->synced_from_bansal_at?->format('d/m/Y h:i A')
                ], escape: '\\');
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Bulk update status
     */
    public function bulkUpdateStatus(Request $request)
    {
        $request->validate([
            'appointment_ids' => 'required|array',
            'appointment_ids.*' => 'exists:booking_appointments,id',
            'status' => 'required|in:pending,confirmed,completed,cancelled,no_show'
        ]);

        $updated = 0;

        foreach ($request->appointment_ids as $id) {
            $appointment = BookingAppointment::find($id);
            if ($appointment) {
                $this->assertBookingAppointmentAccess($appointment);
                $appointment->status = $request->status;

                if ($request->status === 'confirmed') {
                    $appointment->confirmed_at = now();
                } elseif ($request->status === 'completed') {
                    $appointment->completed_at = now();
                } elseif ($request->status === 'cancelled') {
                    $appointment->cancelled_at = now();
                }

                $appointment->save();
                $updated++;
            }
        }

        return response()->json([
            'success' => true,
            'message' => "Updated {$updated} appointments"
        ]);
    }
}
