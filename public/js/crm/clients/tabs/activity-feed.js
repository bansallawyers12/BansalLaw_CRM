/**
 * Activity Feed Functionality
 * Handles filtering, width toggle, and activity feed interactions
 */

(function($) {
    'use strict';

    /** Match .crm-container .activity-feed .feed-item { display: grid !important } — jQuery .hide() cannot win; use this class instead. */
    var FILTER_HIDDEN_CLASS = 'feed-item--filter-hidden';

    function feedRoot() {
        return $('#activity-feed');
    }

    /** Visible summary line (progressive rows) or legacy .feed-content strong headline */
    function getActivityRowHeadlineText($item) {
        var el = $item.find('.feed-item-summary-text').first();
        var raw = el.length ? el.text() : $item.find('.feed-content strong').text();
        return (raw || '').toLowerCase();
    }

    function isLeadConvertedItem($item) {
        return $item.hasClass('activity-type-lead_converted')
            || /lead converted/i.test(getActivityRowHeadlineText($item));
    }

    /** Tasks/actions and other non-note timeline events (incl. legacy rows stored as activity_type note). */
    var TASK_ACTION_SUBJECT_RE = /\b(?:set (?:action|task) for|updated (?:action|task) for|completed (?:action|task) for|(?:action|task) completed for|new (?:action|task) assigned for|deleted(?:\s+completed)?\s+(?:action|task)|appointment created|booking appointment|converted activity to note|extended note deadline|note added to booking appointment)\b/i;

    function isTaskOrActionTimelineItem($item) {
        if ($item.hasClass('activity-type-activity')) {
            return true;
        }
        return TASK_ACTION_SUBJECT_RE.test(getActivityRowHeadlineText($item));
    }

    /** Strict: only client notes (activity_type note), not tasks mis-tagged as note. */
    function isClientNoteTimelineItem($item) {
        if (isLeadConvertedItem($item) || isTaskOrActionTimelineItem($item)) {
            return false;
        }
        var cls = $item.attr('class') || '';
        return /\bactivity-type-note(?:-|$|\s)/.test(cls);
    }

    function isTimelineActivityItem($item) {
        return $item.hasClass('activity-type-sms')
            || $item.hasClass('activity-type-stage')
            || isLeadConvertedItem($item)
            || isTaskOrActionTimelineItem($item);
    }

    var FEED_NO_RESULTS_HTML = '<li class="feed-item feed-item-no-results feed-item-no-results--show" role="status">' +
        '<span class="activity-feed-empty-icon" aria-hidden="true"><i class="fa-solid fa-inbox"></i></span>' +
        '<p class="mb-1 activity-feed-empty-title">No records found</p>' +
        '<p class="mb-0 small activity-feed-empty-text">Nothing matches this filter yet.</p>' +
        '</li>';

    var FEED_EMPTY_HTML = '<li class="feed-item feed-item--empty" role="status">' +
        '<span class="activity-feed-empty-icon" aria-hidden="true"><i class="fa-solid fa-inbox"></i></span>' +
        '<p class="mb-1 activity-feed-empty-title">No records found</p>' +
        '<p class="mb-0 small activity-feed-empty-text">Notes, tasks, documents, and stage changes will appear here.</p>' +
        '</li>';

    var FEED_LOADING_HTML = '<li class="feed-item feed-item--loading" role="status" aria-live="polite">' +
        '<span class="activity-feed-loader" aria-hidden="true">' +
        '<i class="fa-solid fa-spinner fa-spin"></i>' +
        '</span>' +
        '<p class="mb-0 small activity-feed-loader__text">Loading…</p>' +
        '</li>';

    var FEED_LOAD_SENTINEL_HTML = '<li class="feed-item feed-load-sentinel" aria-hidden="true"></li>';

    var FEED_ERROR_HTML = '<li class="feed-item feed-item--empty" role="alert">' +
        '<span class="activity-feed-empty-icon" aria-hidden="true"><i class="fa-solid fa-triangle-exclamation"></i></span>' +
        '<p class="mb-1 activity-feed-empty-title">Could not load timeline</p>' +
        '<p class="mb-0 small activity-feed-empty-text">Use Refresh to try again.</p>' +
        '</li>';

    var feedState = {
        page: 0,
        hasMore: false,
        loading: false,
        fillPasses: 0,
        requestSeq: 0
    };
    var sentinelObserver = null;
    var activeXhr = null;
    var feedHandlersBound = false;
    var clientIdRetryTimer = null;
    var clientIdRetryAttempts = 0;
    var MAX_CLIENT_ID_RETRIES = 25;

    function resolveClientId(opts) {
        opts = opts || {};
        if (opts.clientId != null && String(opts.clientId) !== '') {
            return opts.clientId;
        }
        var fromConfig = window.ClientDetailConfig && window.ClientDetailConfig.clientId;
        if (fromConfig != null && String(fromConfig) !== '') {
            return fromConfig;
        }
        return $('.crm-container').attr('data-client-id') || '';
    }

    /**
     * Load the feed once #activity-feed exists (lazy Timeline tab) and clientId is available.
     */
    function ensureActivitiesLoaded(opts) {
        opts = opts || { reset: true };
        if (clientIdRetryTimer) {
            clearTimeout(clientIdRetryTimer);
            clientIdRetryTimer = null;
        }
        var $list = $('#activity-feed .feed-list');
        if (!$list.length) {
            return;
        }
        if (!resolveClientId(opts)) {
            if (clientIdRetryAttempts >= MAX_CLIENT_ID_RETRIES) {
                clientIdRetryAttempts = 0;
                $list.html(FEED_ERROR_HTML);
                return;
            }
            clientIdRetryAttempts += 1;
            clientIdRetryTimer = setTimeout(function() {
                ensureActivitiesLoaded(opts);
            }, 80);
            return;
        }
        clientIdRetryAttempts = 0;
        loadActivities(opts);
    }

    function onTimelineDomReady() {
        ensureTimelineFiltersVisible();
        bindFeedScroll();
        updateExpandAllUi(isExpandAllActive());
        ensureActivitiesLoaded({ reset: true });
    }

    /**
     * Initialize Activity Feed functionality
     */
    function init() {
        bindDelegatedHandlers();
        onTimelineDomReady();
    }

    function isExpandAllActive() {
        return $('#activity-feed').data('expandAll') === true;
    }

    function setExpandAllActive(active) {
        $('#activity-feed').data('expandAll', !!active);
        updateExpandAllUi(!!active);
    }

    function updateExpandAllUi(expanded) {
        var $btn = $('#activity-feed-expand-all');
        if (!$btn.length) {
            return;
        }
        $btn.attr('aria-pressed', expanded ? 'true' : 'false');
        $btn.attr('title', expanded ? 'Collapse all details' : 'Expand all details');
        $btn.attr('aria-label', expanded ? 'Collapse all activity details' : 'Expand all activity details');
        $btn.toggleClass('is-active', expanded);
        $btn.find('i')
            .toggleClass('fa-angles-down', !expanded)
            .toggleClass('fa-angles-up', expanded);
        $btn.find('.activity-feed-expand-all__label').text(expanded ? 'Collapse all' : 'Expand all');
    }

    function setFeedItemExpanded($li, expand) {
        if (!$li || !$li.length || $li.hasClass('feed-item--no-expand')) {
            return;
        }
        var $btn = $li.find('.feed-item-summary[aria-controls]').first();
        var $detail = $li.find('.feed-item-detail').first();
        if (!$btn.length || !$detail.length) {
            return;
        }
        if (expand) {
            $btn.attr('aria-expanded', 'true');
            $detail.removeAttr('hidden');
            $li.addClass('feed-item--expanded');
        } else {
            $btn.attr('aria-expanded', 'false');
            $detail.attr('hidden', 'hidden');
            $li.removeClass('feed-item--expanded');
        }
    }

    function setAllFeedItemsExpanded(expand) {
        var $items = $('#activity-feed .feed-list > .feed-item.activity').not('.feed-item--filter-hidden');
        $items.each(function() {
            setFeedItemExpanded($(this), expand);
        });
        if (expand) {
            requestAnimationFrame(function() {
                if (typeof window.initActivityFeedClamps === 'function') {
                    window.initActivityFeedClamps();
                }
            });
        }
        if (typeof adjustActivityFeedHeight === 'function') {
            adjustActivityFeedHeight();
        }
    }

    function setupExpandAllToggle() {
        $(document).off('click.activityFeedExpand', '#activity-feed-expand-all')
            .on('click.activityFeedExpand', '#activity-feed-expand-all', function() {
                var next = !isExpandAllActive();
                setExpandAllActive(next);
                setAllFeedItemsExpanded(next);
            });
        updateExpandAllUi(isExpandAllActive());
    }

    function isOnActivityTab() {
        return $('#activityfeed-tab').hasClass('active')
            || $('.crm-container').hasClass('crm-container--activity-tab');
    }

    function isFilterBarCollapsed() {
        return $('#activity-feed').data('filtersCollapsed') === true;
    }

    /** Whether search/date filters should affect the feed (not the same as DOM :visible during slide animations). */
    function isExtendedFiltersActive() {
        if (isOnActivityTab()) {
            return !isFilterBarCollapsed();
        }
        return $('#activity-feed-filter-bar').is(':visible');
    }

    function setFilterBarCollapsed(collapsed) {
        $('#activity-feed').data('filtersCollapsed', collapsed);
    }

    function updateFilterToggleUi(collapsed) {
        var $toggle = $('#activity-feed-filter-toggle');
        if (!$toggle.length) {
            return;
        }
        $toggle.attr('aria-expanded', collapsed ? 'false' : 'true');
        $toggle.attr('title', collapsed ? 'Show search' : 'Hide search');
        $toggle.toggleClass('is-active', !collapsed);
    }

    function setFilterBarVisible(visible, animate) {
        var $bar = $('#activity-feed-filter-bar');
        if (!$bar.length) {
            return;
        }
        if (visible) {
            $bar.removeClass('activity-feed-filter-bar--collapsed');
            setFilterBarCollapsed(false);
            updateFilterToggleUi(false);
            if (animate) {
                $bar.stop(true, true).slideDown(200, function() {
                    afterFilterBarLayoutChange();
                });
            } else {
                $bar.show();
                afterFilterBarLayoutChange();
            }
            initActivityFeedDatepickers();
        } else {
            $bar.addClass('activity-feed-filter-bar--collapsed');
            setFilterBarCollapsed(true);
            updateFilterToggleUi(true);
            if (animate) {
                $bar.stop(true, true).slideUp(200, afterFilterBarLayoutChange);
            } else {
                $bar.hide();
                afterFilterBarLayoutChange();
            }
        }
    }

    function afterFilterBarLayoutChange() {
        if (typeof adjustActivityFeedHeight === 'function') {
            adjustActivityFeedHeight();
            setTimeout(adjustActivityFeedHeight, 150);
        }
    }

    /**
     * Timeline tab: show filter toggle (bar closed by default); other tabs: hide bar unless expand-width is checked.
     */
    function ensureTimelineFiltersVisible() {
        var $toggle = $('#activity-feed-filter-toggle');
        if (!isOnActivityTab()) {
            $toggle.attr('hidden', 'hidden');
            if (!$('#increase-activity-feed-width').is(':checked')) {
                $('#activity-feed-filter-bar').hide().removeClass('activity-feed-filter-bar--collapsed');
            }
            return;
        }
        $toggle.removeAttr('hidden');
        // First visit: keep search/date bar closed (type filters stay visible).
        if ($('#activity-feed').data('filtersCollapsed') === undefined) {
            setFilterBarCollapsed(true);
        }
        if (isFilterBarCollapsed()) {
            $('#activity-feed-filter-bar').hide().addClass('activity-feed-filter-bar--collapsed');
            updateFilterToggleUi(true);
        } else {
            setFilterBarVisible(true, false);
        }
    }

    function setupFilterBarToggle() {
        $(document).off('click.activityFeedFilterToggle', '#activity-feed-filter-toggle')
            .on('click.activityFeedFilterToggle', '#activity-feed-filter-toggle', function() {
                if (!isOnActivityTab()) {
                    return;
                }
                var expanding = isFilterBarCollapsed();
                setFilterBarVisible(expanding, true);
                if (!expanding) {
                    ensureActivitiesLoaded({ reset: true });
                }
            });
    }

    /**
     * Setup refresh button to reload activities
     */
    function setupRefreshButton() {
        $(document).off('click.activityFeedRefresh', '#activity-feed-refresh')
            .on('click.activityFeedRefresh', '#activity-feed-refresh', function() {
                var $root = feedRoot();
                if ($root.hasClass('is-loading')) {
                    return;
                }
                var $btn = $(this).find('i');
                $btn.addClass('fa-spin');
                showFeedLoadingState();
                ensureActivitiesLoaded({ reset: true });
                setTimeout(function() { $btn.removeClass('fa-spin'); }, 800);
            });
    }

    function setFeedLoadingUi(isLoading) {
        var $root = feedRoot();
        if (!$root.length) {
            return;
        }
        $root.toggleClass('is-loading', !!isLoading);
        $root.find('.activity-filter-btn').prop('disabled', !!isLoading);
        $root.attr('aria-busy', isLoading ? 'true' : 'false');
    }

    function showFeedLoadingState() {
        var $list = $('#activity-feed .feed-list');
        if ($list.length) {
            $list.html(FEED_LOADING_HTML);
        }
        setFeedLoadingUi(true);
    }

    /**
     * Setup activity filter buttons
     * Type filter works with extended filters (search, date) when they are active
     */
    function setupFilterButtons() {
        $(document).off('click.activityFeedType', '#activity-feed .activity-filter-btn')
            .on('click.activityFeedType', '#activity-feed .activity-filter-btn', function() {
                var $root = feedRoot();
                if (!$root.length || $root.hasClass('is-loading')) {
                    return;
                }
                var $btn = $(this);
                if ($btn.hasClass('active')) {
                    return;
                }
                $root.find('.activity-filter-btn').removeClass('active');
                $btn.addClass('active');
                showFeedLoadingState();
                ensureActivitiesLoaded({ reset: true });
            });
    }

    function bindDelegatedHandlers() {
        if (feedHandlersBound) {
            return;
        }
        feedHandlersBound = true;
        setupFilterButtons();
        setupWidthToggle();
        setupExtendedFilters();
        setupRefreshButton();
        setupFilterBarToggle();
        setupExpandAllToggle();
        setupAccountingSourceActions();
    }

    /**
     * Filter activities based on type
     * @param {string} filterType - The type of filter to apply (all, activity, note, document, accounting)
     */
    function filterActivities(filterType) {
        var $root = feedRoot();
        if (!$root.length) return;
        var $rows = $root.find('.feed-item.activity');

        if (filterType === 'all') {
            $rows.removeClass(FILTER_HIDDEN_CLASS);
        } else if (filterType === 'activity') {
            $rows.each(function() {
                var $item = $(this);
                $item.toggleClass(FILTER_HIDDEN_CLASS, !isTimelineActivityItem($item));
            });
        } else if (filterType === 'note') {
            $rows.each(function() {
                var $item = $(this);
                $item.toggleClass(FILTER_HIDDEN_CLASS, !isClientNoteTimelineItem($item));
            });
        } else if (filterType === 'document') {
            var documentPatterns = [
                'document',
                'added.*document',
                'updated.*document',
                'deleted.*document',
                'renamed.*document',
                'added.*migration document',
                'updated.*migration document',
                'added.*personal document',
                'updated.*personal document',
                'added.*visa document',
                'updated.*visa document',
                'added.*matter document',
                'updated.*matter document',
                'added.*personal checklist',
                'added.*visa checklist',
                'added.*matter document checklist',
                'placed signature fields on matter document',
                'placed signature fields on visa document',
                'updated.*checklist',
                'signed document',
                'signed cost agreement',
                'signed costs disclosure',
                'document.*attached',
                'document.*detached'
            ];
            $rows.each(function() {
                var $item = $(this);
                if ($item.hasClass('activity-type-document')) {
                    $item.removeClass(FILTER_HIDDEN_CLASS);
                    return;
                }
                var subjectText = getActivityRowHeadlineText($item);
                var isAccountingReceiptDoc = /(receipt document|journal receipt document|client receipt document|office receipt document)/i.test(subjectText);
                var isDocument = !isAccountingReceiptDoc && documentPatterns.some(function(pattern) {
                    return new RegExp(pattern, 'i').test(subjectText);
                });
                $item.toggleClass(FILTER_HIDDEN_CLASS, !isDocument);
            });
        } else if (filterType === 'signature') {
            $rows.each(function() {
                var $item = $(this);
                $item.toggleClass(FILTER_HIDDEN_CLASS, !$item.hasClass('activity-type-signature'));
            });
        } else if (filterType === 'accounting') {
            var accountingPatterns = [
                'invoice',
                'added invoice',
                'updated invoice',
                'deleted invoice',
                'receipt',
                'office receipt',
                'client receipt',
                'journal receipt',
                'receipt document',
                'journal receipt document',
                'client receipt document',
                'office receipt document',
                'added.*receipt',
                'updated.*receipt',
                'ledger',
                'client funds ledger',
                'fee transfer',
                'allocation',
                'allocated',
                'payment',
                'deposit',
                'withdrawal',
                'balance',
                'cost agreement',
                'account'
            ];
            $rows.each(function() {
                var $item = $(this);
                if ($item.hasClass('activity-type-financial')) {
                    $item.removeClass(FILTER_HIDDEN_CLASS);
                    return;
                }
                var subjectText = getActivityRowHeadlineText($item);
                var isAccounting = accountingPatterns.some(function(pattern) {
                    return new RegExp(pattern, 'i').test(subjectText);
                });
                $item.toggleClass(FILTER_HIDDEN_CLASS, !isAccounting);
            });
        } else {
            $rows.each(function() {
                var $item = $(this);
                $item.toggleClass(FILTER_HIDDEN_CLASS, !$item.hasClass('activity-type-' + filterType));
            });
        }

        updateEmptyState();
    }

    function reapplyFilters() {
        ensureActivitiesLoaded({ reset: true });
    }

    /**
     * Setup width toggle checkbox
     * When checked, shows extended filter bar (search, date range, apply/reset)
     */
    function setupWidthToggle() {
        $(document).off('change.activityFeedWidth', '#increase-activity-feed-width')
            .on('change.activityFeedWidth', '#increase-activity-feed-width', function() {
                if (isOnActivityTab()) {
                    return;
                }
                if ($(this).is(':checked')) {
                    $('.activity-feed').addClass('wide-mode');
                    if ($('.main-content').is(':visible')) {
                        $('.main-content').addClass('compact-mode');
                    }
                    setFilterBarVisible(true, true);
                } else {
                    setFilterBarVisible(false, true);
                    $('.activity-feed').removeClass('wide-mode');
                    $('.main-content').removeClass('compact-mode');
                }
                reapplyFilters();
            });
    }

    /**
     * Initialize Flatpickr on activity feed date inputs (when filter bar is visible)
     */
    function initActivityFeedDatepickers() {
        if (typeof flatpickr === 'undefined') return;
        var $from = $('#activity-feed-date-from');
        var $to = $('#activity-feed-date-to');
        if (!$from.length || !$to.length) return;
        if ($from.data('flatpickr')) return; // Already initialized
        flatpickr('#activity-feed-date-from', { dateFormat: 'Y-m-d', allowInput: true });
        flatpickr('#activity-feed-date-to', { dateFormat: 'Y-m-d', allowInput: true });
    }

    /**
     * Setup extended filters (search, date range, apply, reset)
     * Only active when checkbox is ticked
     */
    function setupExtendedFilters() {
        $(document).off('click.activityFeedApply', '#activity-feed-apply')
            .on('click.activityFeedApply', '#activity-feed-apply', function() {
                applyExtendedFilters();
            });
        $(document).off('click.activityFeedReset', '#activity-feed-reset')
            .on('click.activityFeedReset', '#activity-feed-reset', function() {
                $('#activity-feed-search').val('');
                $('#activity-feed-date-from').val('');
                $('#activity-feed-date-to').val('');
                applyExtendedFilters();
            });
        $(document).off('keypress.activityFeedSearch', '#activity-feed-search')
            .on('keypress.activityFeedSearch', '#activity-feed-search', function(e) {
                if (e.which === 13) { applyExtendedFilters(); }
            });
    }

    /**
     * Apply search and date filters, combined with current type filter
     */
    function applyExtendedFilters() {
        ensureActivitiesLoaded({ reset: true });
    }

    /**
     * Check if item matches the current type filter
     */
    function matchesTypeFilter($item, filterType) {
        if (filterType === 'all') return true;
        if (filterType === 'activity') {
            return isTimelineActivityItem($item);
        }
        if (filterType === 'note') {
            return isClientNoteTimelineItem($item);
        }
        if (filterType === 'document') {
            if ($item.hasClass('activity-type-document')) return true;
            var subject = getActivityRowHeadlineText($item);
            if (/(receipt document|journal receipt document|client receipt document|office receipt document)/i.test(subject)) return false;
            var docPatterns = ['document', 'added.*document', 'updated.*document', 'visa document', 'matter document', 'personal document', 'checklist', 'uploaded', 'signed document', 'placed signature fields on matter document', 'placed signature fields on visa document'];
            return docPatterns.some(function(p) { return new RegExp(p, 'i').test(subject); });
        }
        if (filterType === 'accounting') {
            if ($item.hasClass('activity-type-financial')) return true;
            var subj = getActivityRowHeadlineText($item);
            return /invoice|receipt|payment|ledger|account/.test(subj);
        }
        if (filterType === 'signature') {
            return $item.hasClass('activity-type-signature');
        }
        return true;
    }

    /**
     * Show/hide empty state when no activities match
     */
    function updateEmptyState() {
        var $root = feedRoot();
        if (!$root.length) return;
        var $list = $root.find('.feed-list');
        var $acts = $list.find('.feed-item.activity');
        var total = $acts.length;
        var visible = $acts.not('.' + FILTER_HIDDEN_CLASS).length;
        var filtered = filtersAreActive();

        $list.find('.feed-item--empty, .feed-item-no-results, .feed-item--loading').remove();

        if (visible > 0) {
            return;
        }

        // No visible rows: show empty / no-records message (server filter or client filter)
        $list.append(filtered || total > 0 ? FEED_NO_RESULTS_HTML : FEED_EMPTY_HTML);
    }

    // --- Progressive disclosure: build feed HTML (shared with client + company detail AJAX) ---

    function escapeHtml(s) {
        if (s == null) return '';
        return String(s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function escapeAttr(s) {
        if (s == null) return '';
        return String(s).replace(/&/g, '&amp;').replace(/"/g, '&quot;');
    }

    function buildAccountingSourceMenuHtml(activityId, source) {
        var menuId = 'feed-accounting-menu-' + activityId;
        var refLabel = escapeHtml((source && source.reference) || 'entry');
        var viewUrl = source && source.can_view && source.view_url ? String(source.view_url) : '';
        var viewItem = viewUrl
            ? '<a class="dropdown-item feed-item-accounting-action" href="' + escapeAttr(viewUrl) + '" target="_blank" rel="noopener" data-action="view">' +
              '<i class="fa-solid fa-eye" aria-hidden="true"></i> View invoice</a>'
            : '';
        return '<div class="dropdown feed-item-accounting-dropdown d-inline-block">' +
            '<button type="button" class="feed-item-accounting-trigger dropdown-toggle" id="' + menuId + '" data-bs-toggle="dropdown" data-bs-popper-config=\'{"strategy":"fixed"}\' aria-expanded="false" aria-haspopup="true" title="Accounting options for ' + refLabel + '" aria-label="Accounting options for ' + refLabel + '">' +
            '<i class="fa-solid fa-caret-down" aria-hidden="true"></i></button>' +
            '<div class="dropdown-menu dropdown-menu-end" aria-labelledby="' + menuId + '">' +
            viewItem +
            '<a class="dropdown-item feed-item-accounting-action" href="javascript:;" data-action="details">' +
            '<i class="fa-solid fa-list" aria-hidden="true"></i> Show complete details</a>' +
            '<a class="dropdown-item feed-item-accounting-action" href="javascript:;" data-action="source">' +
            '<i class="fa-solid fa-up-right-from-square" aria-hidden="true"></i> Open in actual source</a>' +
            '</div></div>';
    }

    function buildAccountingDetailsHtml(source) {
        var d = (source && source.details) || {};
        var rows = [];
        if (d.kind_label) {
            rows.push(['Type', d.kind_label]);
        }
        rows.push(['Reference', d.reference || (source && source.reference) || '—']);
        if (d.date) {
            rows.push(['Date', d.date]);
        }
        if (d.description) {
            rows.push(['Description', d.description]);
        }
        if (d.amount) {
            rows.push(['Amount', d.amount]);
        }
        if (d.status) {
            rows.push(['Status', d.status]);
        }
        if (!rows.length) {
            rows.push(['Reference', (source && source.reference) || '—']);
            rows.push(['Note', source && source.found === false
                ? 'Record not found on Account tab (it may have been deleted).'
                : 'No extra details available.']);
        }
        var html = '<div class="feed-item-accounting-details">';
        for (var i = 0; i < rows.length; i++) {
            var label = rows[i][0];
            var value = rows[i][1];
            var valueHtml = escapeHtml(String(value));
            if (label === 'Status' && d.status_class) {
                valueHtml = '<span class="status-badge ' + escapeAttr(d.status_class) + '">' + valueHtml + '</span>';
            }
            html += '<div class="feed-item-accounting-details__row">' +
                '<span class="feed-item-accounting-details__label">' + escapeHtml(label) + '</span>' +
                '<span class="feed-item-accounting-details__value">' + valueHtml + '</span></div>';
        }
        if (source && source.can_view && source.view_url) {
            html += '<div class="feed-item-accounting-details__actions">' +
                '<a class="btn btn-sm btn-outline-primary feed-item-accounting-view-btn" href="' + escapeAttr(String(source.view_url)) + '" target="_blank" rel="noopener">' +
                '<i class="fa-solid fa-eye" aria-hidden="true"></i> View invoice</a></div>';
        }
        html += '</div>';
        return html;
    }

    function expandFeedItem($li) {
        if (!$li || !$li.length || $li.hasClass('feed-item--no-expand')) {
            return;
        }
        setFeedItemExpanded($li, true);
        requestAnimationFrame(function() {
            initClampsInDetail($li.find('.feed-item-detail').first());
        });
    }

    function findAccountSourceRow($li) {
        var kind = String($li.attr('data-accounting-kind') || $li.data('accounting-kind') || '');
        var reference = String($li.attr('data-accounting-reference') || $li.data('accounting-reference') || '');
        var rowId = String($li.attr('data-accounting-row-id') || $li.data('accounting-row-id') || '');
        var $scope = $('#account-tab-body').length ? $('#account-tab-body') : $('#account-tab');
        var $row = $();

        if (rowId) {
            if (kind === 'invoice') {
                $row = $scope.find('#invoiceTrRow_' + rowId);
            }
            if (!$row.length) {
                $row = $scope.find('tr').filter(function() {
                    return this.id && this.id.indexOf('_' + rowId) !== -1;
                });
            }
        }
        if (!$row.length && reference) {
            if (kind === 'invoice') {
                $row = $scope.find('tr.invoiceTrRow').filter(function() {
                    return String($(this).attr('data-invoice-no') || '') === reference;
                });
            } else if (kind === 'office_receipt') {
                $row = $scope.find('tr.drow_account_office').filter(function() {
                    return String($(this).attr('data-receipt-no') || '') === reference;
                });
            }
        }
        if (!$row.length && reference) {
            $row = $scope.find('.reference-dropdown-trigger').filter(function() {
                return String(($(this).text()) ?? '').trim().indexOf(reference) !== -1;
            }).closest('tr');
        }
        return $row.first();
    }

    function highlightAccountSourceRow($row) {
        $('#account-tab tr.account-row--feed-highlight, #account-tab-body tr.account-row--feed-highlight')
            .removeClass('account-row--feed-highlight');
        if (!$row || !$row.length) {
            return;
        }
        $row.addClass('account-row--feed-highlight');
        try {
            $row[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
        } catch (e) {
            $row[0].scrollIntoView(true);
        }
        window.setTimeout(function() {
            $row.removeClass('account-row--feed-highlight');
        }, 4500);
    }

    function openAccountingSourceFromFeedItem($li) {
        var pending = {
            kind: String($li.data('accounting-kind') || ''),
            reference: String($li.data('accounting-reference') || ''),
            rowId: String($li.data('accounting-row-id') || '')
        };

        var highlighted = false;
        function afterAccountReady() {
            if (highlighted) {
                return;
            }
            var $stub = $('<li></li>')
                .attr('data-accounting-kind', pending.kind)
                .attr('data-accounting-reference', pending.reference)
                .attr('data-accounting-row-id', pending.rowId);
            var $row = findAccountSourceRow($stub);
            if ($row.length) {
                highlighted = true;
                highlightAccountSourceRow($row);
            }
        }

        if (window.SidebarTabs && typeof window.SidebarTabs.activateTab === 'function') {
            $(document).one('accountTabContentLoaded', function() {
                window.setTimeout(afterAccountReady, 50);
            });
            window.SidebarTabs.activateTab('account');
            // Already-loaded account tab may not re-fire the event.
            window.setTimeout(function() {
                var $body = $('#account-tab-body');
                if ($body.length && $body.attr('data-loaded') === '1') {
                    afterAccountReady();
                } else if ($('#account-tab .invoiceTrRow, #account-tab .drow_account_office, #account-tab .drow_account_ledger').length) {
                    afterAccountReady();
                }
            }, 300);
            return;
        }

        // Fallback: hard navigate via URL if SidebarTabs is unavailable.
        var cfg = window.ClientDetailConfig || {};
        var base = cfg.detailBaseUrl || '';
        var clientId = cfg.encodeId || '';
        var matterId = cfg.matterId || '';
        if (base && clientId) {
            var url = base + '/' + clientId + (matterId ? '/' + matterId : '') + '/account';
            window.location.href = url;
        }
    }

    function setupAccountingSourceActions() {
        $(document).off('click.activityFeedAccounting', '.feed-item-accounting-trigger, .feed-item-accounting-action')
            .on('click.activityFeedAccounting', '.feed-item-accounting-trigger', function(e) {
                // Keep Bootstrap dropdown working; only stop row expand/collapse.
                e.stopPropagation();
            })
            .on('click.activityFeedAccounting', '.feed-item-accounting-view-btn', function(e) {
                e.stopPropagation();
            })
            .on('click.activityFeedAccounting', '.feed-item-accounting-action', function(e) {
                e.stopPropagation();
                var $action = $(this);
                var action = String($action.data('action') || '');
                var $li = $action.closest('.feed-item');
                var $menu = $action.closest('.dropdown-menu');
                if ($menu.length && window.bootstrap && bootstrap.Dropdown) {
                    var toggle = $menu.prev('.dropdown-toggle')[0] || $li.find('.feed-item-accounting-trigger')[0];
                    if (toggle) {
                        var inst = bootstrap.Dropdown.getInstance(toggle);
                        if (inst) {
                            inst.hide();
                        }
                    }
                }
                if (action === 'view') {
                    // Real href + target=_blank — allow default navigation.
                    return;
                }
                e.preventDefault();
                if (action === 'details') {
                    expandFeedItem($li);
                    return;
                }
                if (action === 'source') {
                    openAccountingSourceFromFeedItem($li);
                }
            });
    }

    function stripHtmlToText(html) {
        if (html == null) return '';
        var d = document.createElement('div');
        d.innerHTML = String(html);
        return (d.textContent || d.innerText || '').trim();
    }

    function getNoteTypeClass(subject) {
        var s = (subject || '').toLowerCase();
        if (s.indexOf('call') !== -1) {
            return { li: ' activity-type-note-call', feedIcon: ' feed-icon-note-call' };
        }
        if (s.indexOf('email') !== -1) {
            return { li: ' activity-type-note-email', feedIcon: ' feed-icon-note-email' };
        }
        if (s.indexOf('in-person') !== -1) {
            return { li: ' activity-type-note-in-person', feedIcon: ' feed-icon-note-in-person' };
        }
        if (s.indexOf('attention') !== -1) {
            return { li: ' activity-type-note-attention', feedIcon: ' feed-icon-note-attention' };
        }
        if (s.indexOf('others') !== -1) {
            return { li: ' activity-type-note-others', feedIcon: ' feed-icon-note-others' };
        }
        return { li: ' activity-type-note', feedIcon: '' };
    }

    function getActivityIconElement(activityType, subject) {
        var sl = (subject || '').toLowerCase();
        if (activityType === 'sms') {
            return { html: '<i class="fa-solid fa-sms"></i>', cls: 'feed-icon-sms' };
        }
        if (activityType === 'document') {
            return { html: '<i class="fa-solid fa-file-lines"></i>', cls: '' };
        }
        if (activityType === 'signature') {
            return { html: '<i class="fa-solid fa-file-signature"></i>', cls: 'feed-icon-signature' };
        }
        if (activityType === 'financial') {
            return { html: '<i class="fa-solid fa-dollar-sign"></i>', cls: 'feed-icon-accounting' };
        }
        if (activityType === 'lead_converted' || sl.indexOf('lead converted') !== -1) {
            return { html: '<i class="fa-solid fa-user-check"></i>', cls: 'feed-icon-lead-converted' };
        }
        if (activityType === 'note') {
            var nt = getNoteTypeClass(subject);
            var ic = (subject || '').toLowerCase().indexOf('call') !== -1 ? 'fa-phone' : (sl.indexOf('email') !== -1 ? 'fa-envelope' : (sl.indexOf('in-person') !== -1 ? 'fa-user-group' : (sl.indexOf('attention') !== -1 ? 'fa-triangle-exclamation' : (sl.indexOf('others') !== -1 ? 'fa-ellipsis' : 'fa-note-sticky'))));
            return { html: '<i class="fa-solid ' + ic + '"></i>', cls: 'feed-icon-note' + nt.feedIcon };
        }
        if (activityType === 'activity') {
            return { html: '<i class="fa-solid fa-bolt"></i>', cls: 'feed-icon-activity' };
        }
        if (activityType === 'stage') {
            return { html: '<i class="fa-solid fa-list-check" aria-hidden="true"></i>', cls: 'feed-icon-stage' };
        }
        if (sl.indexOf('invoice') !== -1 || sl.indexOf('receipt') !== -1 || sl.indexOf('ledger') !== -1 || sl.indexOf('payment') !== -1 || sl.indexOf('account') !== -1) {
            return { html: '<i class="fa-solid fa-dollar-sign"></i>', cls: '' };
        }
        if (sl.indexOf('document') !== -1) {
            return { html: '<i class="fa-solid fa-file-lines"></i>', cls: '' };
        }
        return { html: '<i class="fa-solid fa-note-sticky"></i>', cls: '' };
    }

    /**
     * Returns full HTML for all activity rows (replaces .feed-list contents).
     */
    function currentTypeFilter() {
        var $root = feedRoot();
        return ($root.find('.activity-filter-btn.active').data('filter') || 'all');
    }

    function feedRequestParams(page, clientId) {
        var params = {
            id: clientId,
            page: page,
            per_page: 40,
            type: currentTypeFilter()
        };
        if (isExtendedFiltersActive()) {
            var keyword = ($('#activity-feed-search').val() || '').trim();
            var dateFrom = ($('#activity-feed-date-from').val() || '').trim();
            var dateTo = ($('#activity-feed-date-to').val() || '').trim();
            if (keyword) params.keyword = keyword;
            if (dateFrom) params.date_from = dateFrom;
            if (dateTo) params.date_to = dateTo;
        }
        return params;
    }

    function filtersAreActive() {
        if (currentTypeFilter() !== 'all') return true;
        if (!isExtendedFiltersActive()) return false;
        return !!(($('#activity-feed-search').val() || '').trim()
            || ($('#activity-feed-date-from').val() || '').trim()
            || ($('#activity-feed-date-to').val() || '').trim());
    }

    function feedScroller() {
        return document.querySelector('#activity-feed .feed-list')
            || document.querySelector('#activity-feed');
    }

    function bindFeedScroll() {
        var scroller = feedScroller();
        if (!scroller || scroller.getAttribute('data-feed-scroll-bound') === '1') {
            return;
        }
        scroller.setAttribute('data-feed-scroll-bound', '1');
        $(scroller).on('scroll.activityFeed', function() {
            if (scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 120) {
                loadActivities({ append: true });
            }
        });
    }

    function disconnectSentinel() {
        if (sentinelObserver) {
            sentinelObserver.disconnect();
            sentinelObserver = null;
        }
    }

    function observeSentinel() {
        disconnectSentinel();
        var el = document.querySelector('#activity-feed .feed-load-sentinel');
        var root = feedScroller();
        if (!el || !root || typeof IntersectionObserver === 'undefined') {
            return;
        }
        sentinelObserver = new IntersectionObserver(function(entries) {
            if (entries.some(function(e) { return e.isIntersecting; })) {
                loadActivities({ append: true });
            }
        }, { root: root, rootMargin: '120px', threshold: 0 });
        sentinelObserver.observe(el);
    }

    function fillViewportIfNeeded() {
        if (!feedState.hasMore || feedState.loading || feedState.fillPasses >= 8) {
            return;
        }
        var scroller = feedScroller();
        var list = document.querySelector('#activity-feed .feed-list');
        if (!scroller || !list) return;
        if (scroller.scrollHeight <= scroller.clientHeight + 40) {
            feedState.fillPasses += 1;
            loadActivities({ append: true });
        }
    }

    function afterFeedRender() {
        if (isExpandAllActive()) {
            setAllFeedItemsExpanded(true);
        }
        if (typeof window.initActivityFeedClamps === 'function') {
            window.initActivityFeedClamps();
        }
        if (typeof adjustActivityFeedHeight === 'function') {
            adjustActivityFeedHeight();
        }
        updateEmptyState();
        observeSentinel();
        fillViewportIfNeeded();
    }

    function loadActivities(opts) {
        opts = opts || {};
        var append = !!opts.append;
        var $list = $('#activity-feed .feed-list');
        if (!$list.length) {
            return;
        }
        var clientId = resolveClientId(opts);
        var url = (window.ClientDetailConfig && window.ClientDetailConfig.urls && window.ClientDetailConfig.urls.getActivities)
            || (typeof site_url !== 'undefined' ? site_url + '/get-activities' : '/get-activities');
        if (!clientId) {
            if (!append) {
                ensureActivitiesLoaded($.extend({}, opts, { reset: true }));
            }
            return;
        }
        if (append) {
            if (feedState.loading || !feedState.hasMore) {
                return;
            }
        } else {
            feedState.requestSeq += 1;
            feedState.hasMore = false;
            feedState.fillPasses = 0;
            disconnectSentinel();
            if (activeXhr && typeof activeXhr.abort === 'function') {
                activeXhr.abort();
            }
            // Show loader for filter/tab changes and full refresh (not infinite-scroll append)
            if (!$list.find('.feed-item--loading').length) {
                showFeedLoadingState();
            } else {
                setFeedLoadingUi(true);
            }
        }

        var requestSeq = feedState.requestSeq;
        var page = append ? (feedState.page + 1) : 1;
        feedState.loading = true;

        activeXhr = $.ajax({
            url: url,
            type: 'GET',
            dataType: 'json',
            data: feedRequestParams(page, clientId),
            success: function(response) {
                if (requestSeq !== feedState.requestSeq) {
                    return;
                }
                feedState.loading = false;
                activeXhr = null;
                if (!append) {
                    setFeedLoadingUi(false);
                }
                if (!response || !response.status) {
                    if (!append) {
                        $list.html(FEED_ERROR_HTML);
                    }
                    return;
                }
                if (response.data === undefined || response.data === null) {
                    if (!append) {
                        $list.html(FEED_EMPTY_HTML);
                    }
                    return;
                }
                var data = response.data || [];
                feedState.page = response.page || page;
                feedState.hasMore = !!response.has_more;
                if (append) {
                    $list.find('.feed-load-sentinel').remove();
                    if (data.length) {
                        $list.append(window.buildActivityFeedListHtml(data, {
                            has_more: feedState.hasMore,
                            filtered: false
                        }));
                    } else if (feedState.hasMore) {
                        $list.append(FEED_LOAD_SENTINEL_HTML);
                    }
                } else {
                    $list.html(window.buildActivityFeedListHtml(data, {
                        has_more: feedState.hasMore,
                        filtered: filtersAreActive()
                    }));
                }
                afterFeedRender();
            },
            error: function(xhr, status) {
                if (requestSeq !== feedState.requestSeq) {
                    return;
                }
                feedState.loading = false;
                activeXhr = null;
                if (status === 'abort') {
                    return;
                }
                if (!append) {
                    setFeedLoadingUi(false);
                    $list.html(FEED_ERROR_HTML);
                }
            }
        });
    }

    window.loadActivities = loadActivities;
    window.getallactivities = function(clientId) {
        ensureActivitiesLoaded({ reset: true, clientId: clientId });
    };

    window.buildActivityFeedListHtml = function (data, options) {
        options = options || {};
        if (!data || !data.length) {
            return options.filtered ? FEED_NO_RESULTS_HTML : FEED_EMPTY_HTML;
        }
        var html = '';
        for (var k = 0; k < data.length; k++) {
            var v = data[k];
            if (v.activity_id == null) {
                continue;
            }
            var activityType = v.activity_type || 'activity';
            var subject = v.subject || '';
            var sl = subject.toLowerCase();
            if (activityType !== 'lead_converted' && sl.indexOf('lead converted') !== -1) {
                activityType = 'lead_converted';
            }
            var icon = getActivityIconElement(activityType, subject);
            var noteAdd = (activityType === 'note' ? getNoteTypeClass(subject) : { li: '', feedIcon: '' });
            var messageHtml = v.message != null && v.message !== undefined ? String(v.message) : '';
            var taskGroup = v.task_group || '';
            var followupDate = (v.followup_date_display && String(v.followup_date_display)) || v.followup_date || '';
            var date = v.date || '';
            var fullName = (v.name || 'Staff').trim() || 'Staff';
            var createdAtYmd = v.created_at_ymd || '';
            var id = v.activity_id;
            var subjectOnly = v.subject_without_staff_prefix === true;
            var activityTypeClass = ' activity-type-' + activityType;
            if (activityType === 'note') {
                activityTypeClass += noteAdd.li;
            }
            var feedItemClass = activityType === 'stage' ? 'feed-item--stage' : 'feed-item--email';

            var bodyPlain = stripHtmlToText(messageHtml);
            var canConvert = /added a note|updated a note/i.test(String(subject));
            var isStage = activityType === 'stage';
            var accountingSource = v.accounting_source && typeof v.accounting_source === 'object' ? v.accounting_source : null;
            var hasAccountingSource = !!accountingSource;
            var isExpandable;
            if (isStage) {
                isExpandable = stripHtmlToText(messageHtml) !== '';
            } else {
                isExpandable = bodyPlain !== '' || !!(taskGroup && String(taskGroup).length) || !!(followupDate && String(followupDate).length) || canConvert || hasAccountingSource;
            }

            var noExpandClass = isExpandable ? '' : ' feed-item--no-expand';
            var summaryTitle;
            var summaryMeta;
            if (isStage) {
                summaryTitle = 'Stage updated';
                summaryMeta = fullName + ' · ' + date;
            } else if (subjectOnly) {
                summaryTitle = subject;
                summaryMeta = fullName + ' · ' + date;
            } else {
                summaryTitle = subject;
                summaryMeta = fullName + ' · ' + date;
            }
            var detailId = 'feed-detail-js-' + id;
            var headline = subjectOnly ? escapeHtml(subject) : (escapeHtml(fullName) + '  ' + escapeHtml(subject));
            var accountingMenuHtml = hasAccountingSource ? buildAccountingSourceMenuHtml(id, accountingSource) : '';
            var accountingDetailsHtml = hasAccountingSource ? buildAccountingDetailsHtml(accountingSource) : '';

            var summaryInner = '<span class="feed-item-summary-main">' +
                '<span class="feed-item-summary-text">' + escapeHtml(summaryTitle) + '</span>' +
                '<span class="feed-item-summary-meta">' + escapeHtml(summaryMeta) + '</span>' +
                '</span>';

            var sourceAttrs = hasAccountingSource
                ? ' data-accounting-kind="' + escapeAttr(accountingSource.kind || '') + '"' +
                  ' data-accounting-reference="' + escapeAttr(accountingSource.reference || '') + '"' +
                  ' data-accounting-row-id="' + escapeAttr(accountingSource.row_id != null ? accountingSource.row_id : '') + '"' +
                  ' data-accounting-receipt-id="' + escapeAttr(accountingSource.receipt_id != null ? accountingSource.receipt_id : '') + '"' +
                  ' data-accounting-view-url="' + escapeAttr(accountingSource.view_url || '') + '"'
                : '';

            var liOpen = '<li class="feed-item ' + feedItemClass + ' activity' + activityTypeClass + noExpandClass + (hasAccountingSource ? ' feed-item--accounting-source' : '') + '" id="activity_' + id + '" data-created-at="' + escapeAttr(createdAtYmd) + '"' + sourceAttrs + '>' +
                '<span class="feed-icon ' + (icon.cls || '') + '">' + icon.html + '</span>' +
                '<div class="feed-content">';

            if (isExpandable) {
                if (isStage) {
                    liOpen += '<button type="button" class="feed-item-summary" data-feed-toggle aria-expanded="false" aria-controls="' + detailId + '" aria-label="Show or hide full activity content">' +
                        summaryInner +
                        '<span class="feed-item-summary-chevron" aria-hidden="true"><i class="fa-solid fa-chevron-down"></i></span></button>' +
                        '<div class="feed-item-detail" id="' + detailId + '" hidden>' +
                        '<div class="feed-item-body-outer" data-clampable="1">' +
                        '<div class="feed-item-body-chunk">' + (messageHtml || '') + '</div>' +
                        '<button type="button" class="feed-item-body-more btn btn-link btn-sm p-0" hidden>Show more</button></div></div>';
                } else {
                    liOpen += '<div class="feed-item-summary-row">' +
                        '<button type="button" class="feed-item-summary" data-feed-toggle aria-expanded="false" aria-controls="' + detailId + '" aria-label="Show or hide full activity content">' +
                        summaryInner +
                        '<span class="feed-item-summary-chevron" aria-hidden="true"><i class="fa-solid fa-chevron-down"></i></span></button>' +
                        accountingMenuHtml +
                        '</div>' +
                        '<div class="feed-item-detail" id="' + detailId + '" hidden>' +
                        '<p class="feed-item-full-headline mb-0"><strong>' + headline + '</strong>' +
                        (canConvert
                            ? '<i class="fa-solid fa-ellipsis-vertical convert-activity-to-note" style="margin-left: 5px; cursor: pointer;" title="Convert to Note" data-activity-id="' + id + '" data-activity-subject="' + escapeAttr(subject) + '" data-activity-description="' + escapeAttr(v.raw_description != null ? v.raw_description : '') + '" data-activity-created-by="' + escapeAttr(v.created_by) + '" data-activity-created-at="' + escapeAttr(v.raw_created_at != null ? v.raw_created_at : '') + '" data-client-id="' + escapeAttr((window.ClientDetailConfig && window.ClientDetailConfig.clientId) || '') + '"></i>'
                            : '') + '</p>';
                    if (accountingDetailsHtml) {
                        liOpen += accountingDetailsHtml;
                    }
                    if (messageHtml) {
                        liOpen += '<div class="feed-item-body-outer" data-clampable="1">' +
                            '<div class="feed-item-body-chunk">' + messageHtml + '</div>' +
                            '<button type="button" class="feed-item-body-more btn btn-link btn-sm p-0" hidden>Show more</button></div>';
                    }
                    if (taskGroup) {
                        liOpen += '<p class="mb-0 small">' + escapeHtml(String(taskGroup)) + '</p>';
                    }
                    if (followupDate) {
                        liOpen += '<p class="mb-0 small text-muted">' + escapeHtml(String(followupDate)) + '</p>';
                    }
                    liOpen += '</div>';
                }
            } else {
                liOpen += '<div class="feed-item-summary-row">' +
                    '<div class="feed-item-summary feed-item-summary--static" role="none">' +
                    summaryInner + '</div>' +
                    accountingMenuHtml +
                    '</div>';
            }

            liOpen += '</div></li>';
            html += liOpen;
        }
        if (!html) {
            return options.filtered ? FEED_NO_RESULTS_HTML : FEED_EMPTY_HTML;
        }
        if (options.has_more) {
            html += FEED_LOAD_SENTINEL_HTML;
        }
        return html;
    };

    function updateClampButtonForChunk($chunk) {
        var el = $chunk[0];
        if (!el) return;
        if (el.classList.contains('feed-item-body-chunk--expanded')) {
            return;
        }
        var $more = $chunk.closest('.feed-item-body-outer').find('.feed-item-body-more');
        if (el.offsetParent === null) {
            $more.attr('hidden', 'hidden');
            return;
        }
        if (el.scrollHeight > el.clientHeight + 1) {
            $more.removeAttr('hidden');
        } else {
            $more.attr('hidden', 'hidden');
        }
    }

    function initClampsInDetail($detail) {
        if (!$detail || !$detail.length) return;
        $detail.find('.feed-item-body-chunk').each(function() {
            var $c = $(this);
            if (!$c.data('ro')) {
                $c.data('ro', true);
                if (window.ResizeObserver) {
                    new window.ResizeObserver(function() { updateClampButtonForChunk($c); }).observe(this);
                }
            }
            updateClampButtonForChunk($c);
        });
    }

    window.initActivityFeedClamps = function() {
        $('#activity-feed .feed-item--expanded .feed-item-detail:visible .feed-item-body-chunk').each(function() {
            updateClampButtonForChunk($(this));
        });
    };

    function setupProgressiveDisclosure() {
        $(document).on('click', '.activity-feed .feed-item-summary[aria-controls]', function(e) {
            var $btn = $(this);
            var $li = $btn.closest('.feed-item');
            var $detail = $li.find('.feed-item-detail');
            var expanded = $btn.attr('aria-expanded') === 'true';
            if (expanded) {
                $btn.attr('aria-expanded', 'false');
                if ($detail.length) {
                    $detail.attr('hidden', 'hidden');
                }
                $li.removeClass('feed-item--expanded');
                if (isExpandAllActive()) {
                    setExpandAllActive(false);
                }
            } else {
                $btn.attr('aria-expanded', 'true');
                if ($detail.length) {
                    $detail.removeAttr('hidden');
                }
                $li.addClass('feed-item--expanded');
                requestAnimationFrame(function() {
                    initClampsInDetail($li.find('.feed-item-detail').first());
                });
            }
        });

        $(document).on('click', '.activity-feed .feed-item-body-more', function(e) {
            e.preventDefault();
            e.stopPropagation();
            var $btn = $(this);
            var $outer = $btn.closest('.feed-item-body-outer');
            var $chunk = $outer.find('.feed-item-body-chunk');
            if ($chunk.length === 0) {
                return;
            }
            if ($chunk.hasClass('feed-item-body-chunk--expanded')) {
                $chunk.removeClass('feed-item-body-chunk--expanded');
                $btn.text('Show more');
            } else {
                $chunk.addClass('feed-item-body-chunk--expanded');
                $btn.text('Show less');
            }
            if (!$chunk.hasClass('feed-item-body-chunk--expanded')) {
                requestAnimationFrame(function() { updateClampButtonForChunk($chunk); });
            } else {
                $btn.removeAttr('hidden');
            }
        });
    }

    // Initialize when DOM is ready
    $(document).ready(function() {
        init();
        setupProgressiveDisclosure();
    });

    $(document).on('clientTabContentLoaded', function(e, tabId) {
        if (String(tabId || '').toLowerCase() !== 'activityfeed') {
            return;
        }
        onTimelineDomReady();
    });

    // Expose public API
    window.ActivityFeed = {
        init: init,
        filterActivities: filterActivities,
        reapplyFilters: reapplyFilters,
        ensureTimelineFiltersVisible: ensureTimelineFiltersVisible,
        ensureActivitiesLoaded: ensureActivitiesLoaded,
        loadActivities: loadActivities,
        expandAll: function() {
            setExpandAllActive(true);
            setAllFeedItemsExpanded(true);
        },
        collapseAll: function() {
            setExpandAllActive(false);
            setAllFeedItemsExpanded(false);
        }
    };

})(jQuery);

