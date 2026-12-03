<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Calendar event source
    |--------------------------------------------------------------------------
    |
    | local  — booking_appointments only (default)
    | external — Bansal public appointment API (APPOINTMENT_API_* in services.php)
    | merge — local rows plus API rows not yet stored in CRM (by bansal_appointment_id)
    |
    */
    'data_source' => env('BOOKING_CALENDAR_DATA_SOURCE', 'local'),

    /*
    | Calendar types that always load from booking_appointments only (never external API / merge extras).
    | Value = consultant_id on booking_appointments (e.g. Ajay row in appointment_consultants).
    */
    'local_consultant_id_by_calendar_type' => [
        'ajay' => (int) env('BOOKING_CALENDAR_AJAY_CONSULTANT_ID', 2),
        'kunal' => (int) env('BOOKING_CALENDAR_KUNAL_CONSULTANT_ID', 1),
    ],

    /*
    | Default calendar for website → CRM sync when immigration-style routing does not match.
    | Legal CRM calendars are ajay / kunal only.
    */
    'default_website_calendar_type' => env('BOOKING_CALENDAR_DEFAULT_WEBSITE_TYPE', 'ajay'),

    /*
    |--------------------------------------------------------------------------
    | Temporary Ajay CRM booking blackout (no website API)
    |--------------------------------------------------------------------------
    |
    | Blocks Schedule Appointment + reschedule/assign-to-Ajay in Legal CRM only
    | for the inclusive Melbourne date range below. Other consultants are unaffected.
    |
    */
    'ajay_booking_blackout' => [
        'enabled' => filter_var(env('BOOKING_AJAY_BLACKOUT_ENABLED', true), FILTER_VALIDATE_BOOL),
        'from' => env('BOOKING_AJAY_BLACKOUT_FROM', '2026-12-04'),
        'to' => env('BOOKING_AJAY_BLACKOUT_TO', '2027-01-03'),
        'message' => env(
            'BOOKING_AJAY_BLACKOUT_MESSAGE',
            'Ajay is unavailable from 4 Dec 2026 to 3 Jan 2027. Please choose another date or consultant.'
        ),
    ],

    /**
     * When true, the calendar JSON feed includes appointments in FullCalendar’s visible [start, end) window
     * even if they are before “today” (e.g. earlier days in the current month). When false (default),
     * only today and future appointments are returned.
     */
    'include_past_in_visible_range' => filter_var(
        env('BOOKING_CALENDAR_INCLUDE_PAST_IN_RANGE', false),
        FILTER_VALIDATE_BOOL
    ),

    /**
     * Merge staff calendar events and client court hearings into the booking calendar feed.
     */
    'include_important_events' => filter_var(
        env('BOOKING_CALENDAR_INCLUDE_IMPORTANT_EVENTS', true),
        FILTER_VALIDATE_BOOL
    ),

    /**
     * Global "Upcoming reminders" modal on CRM pages.
     * Off for every staff member until BOOKING_CALENDAR_REMINDER_POPUP=true.
     */
    'reminder_popup_enabled' => filter_var(
        env('BOOKING_CALENDAR_REMINDER_POPUP', false),
        FILTER_VALIDATE_BOOL
    ),

    'external' => [
        'default_service_id' => (int) env('BOOKING_CALENDAR_SERVICE_ID', 1),
        'service_ids_by_type' => [
            'ajay' => env('BOOKING_CALENDAR_AJAY_SERVICE_ID'),
            'kunal' => env('BOOKING_CALENDAR_KUNAL_SERVICE_ID'),
        ],
        /** Query parameter sent to /appointments (e.g. active flag on the booking site API). */
        'api_status_filter' => env('BOOKING_CALENDAR_EXTERNAL_STATUS', 1),
        /** Send FullCalendar range as extra query params (names configurable). */
        'pass_calendar_range' => filter_var(env('BOOKING_CALENDAR_EXTERNAL_PASS_RANGE', true), FILTER_VALIDATE_BOOL),
        'range_param_start' => env('BOOKING_CALENDAR_EXTERNAL_RANGE_START', 'start_date'),
        'range_param_end' => env('BOOKING_CALENDAR_EXTERNAL_RANGE_END', 'end_date'),
        /**
         * If true, summary-card stats requests omit the API "status" query param (some sites return [] when it is set).
         * Calendar events still use BOOKING_CALENDAR_EXTERNAL_STATUS.
         */
        'stats_omit_status_param' => filter_var(env('BOOKING_CALENDAR_STATS_OMIT_STATUS', false), FILTER_VALIDATE_BOOL),
    ],

    /*
    |--------------------------------------------------------------------------
    | Website bookings admin list (GET /booking/appointments)
    |--------------------------------------------------------------------------
    |
    | Rows are loaded from the public booking API (APPOINTMENT_API_URL + /appointments).
    | When WEBSITE_BOOKINGS_API_SERVICE_ID is set, that service_id is sent on every request
    | (some APIs require it). Leave unset to omit service_id and request all services.
    |
    */
    'website_bookings_list' => [
        'api_service_id' => env('WEBSITE_BOOKINGS_API_SERVICE_ID'),
        /** Primary query names for the public /appointments API (mirrors are also sent). */
        'api_date_param_from' => env('WEBSITE_BOOKINGS_API_DATE_FROM_PARAM', 'date_from'),
        'api_date_param_to' => env('WEBSITE_BOOKINGS_API_DATE_TO_PARAM', 'date_to'),
        /**
         * When a from/to date is set, fetch multiple API pages (up to max), filter by date in PHP,
         * then paginate — fixes APIs that ignore date params or use different names.
         */
        'aggregate_when_date_filtered' => filter_var(
            env('WEBSITE_BOOKINGS_AGGREGATE_ON_DATE', true),
            FILTER_VALIDATE_BOOL
        ),
        'aggregated_fetch_max_api_pages' => (int) env('WEBSITE_BOOKINGS_AGGREGATE_MAX_API_PAGES', 40),
        'api_per_chunk' => (int) env('WEBSITE_BOOKINGS_API_PER_CHUNK', 100),
        /** Primary query param for text search (mirrors like q, keyword are also sent). */
        'api_search_param' => env('WEBSITE_BOOKINGS_API_SEARCH_PARAM', 'search'),
        /**
         * When the search box is used, scan multiple API pages then filter in PHP by client + description
         * (many /appointments APIs ignore search or use a different param name).
         */
        'aggregate_when_search_filtered' => filter_var(
            env('WEBSITE_BOOKINGS_AGGREGATE_ON_SEARCH', true),
            FILTER_VALIDATE_BOOL
        ),
        /** Seconds to cache KPI counts on /booking/appointments (0 = fetch every request). */
        'kpi_cache_ttl_seconds' => (int) env('WEBSITE_BOOKINGS_KPI_CACHE_SECONDS', 90),
    ],

    /*
    |--------------------------------------------------------------------------
    | Personal calendar feed resets (per staff)
    |--------------------------------------------------------------------------
    |
    | On that staff member's personal booking calendar only, hide staff events
    | and note follow-ups created before cleared_at. New items still appear.
    | Matching requires staff_id plus first/last name (safety against id drift).
    |
    */
    'personal_calendar_cleared' => [
        [
            'staff_id' => (int) env('BOOKING_PERSONAL_CAL_CLEAR_STAFF_ID', 39),
            'first_name' => env('BOOKING_PERSONAL_CAL_CLEAR_FIRST', 'Khushi'),
            'last_name' => env('BOOKING_PERSONAL_CAL_CLEAR_LAST', 'Sangroya'),
            'cleared_at' => env('BOOKING_PERSONAL_CAL_CLEAR_AT', '2026-09-09 19:30:00'),
        ],
    ],

];
