/**
 * CRM-only Ajay leave blackout helpers for Schedule Appointment + reschedule UIs.
 * Config: window.AjayBookingBlackout = { enabled, consultant_id, calendar_type, from, to, message }
 */
(function (global) {
    'use strict';

    function cfg() {
        return global.AjayBookingBlackout || {};
    }

    function parseYmd(value) {
        if (!value || typeof value !== 'string') return null;
        var parts = value.split('-');
        if (parts.length !== 3) return null;
        var y = parseInt(parts[0], 10);
        var m = parseInt(parts[1], 10) - 1;
        var d = parseInt(parts[2], 10);
        if (isNaN(y) || isNaN(m) || isNaN(d)) return null;
        return new Date(y, m, d);
    }

    function startOfLocalDay(date) {
        return new Date(date.getFullYear(), date.getMonth(), date.getDate());
    }

    function isEnabled() {
        var c = cfg();
        return !!(c.enabled && c.from && c.to);
    }

    function message() {
        return (cfg().message || 'Ajay is unavailable for the selected date. Please choose another date or consultant.');
    }

    function isAjayConsultantId(consultantId) {
        if (consultantId == null || consultantId === '') return false;
        var id = parseInt(consultantId, 10);
        if (!id) return false;
        var configured = parseInt(cfg().consultant_id, 10);
        return !!(configured && id === configured);
    }

    function isAjayCalendarType(calendarType) {
        return String(calendarType || '').toLowerCase() === 'ajay';
    }

    function dateIsBlocked(dateOrYmd) {
        if (!isEnabled()) return false;
        var day = null;
        if (dateOrYmd instanceof Date && !isNaN(dateOrYmd.getTime())) {
            day = startOfLocalDay(dateOrYmd);
        } else if (typeof dateOrYmd === 'string') {
            if (/^\d{4}-\d{2}-\d{2}$/.test(dateOrYmd)) {
                day = parseYmd(dateOrYmd);
            } else if (/^\d{2}\/\d{2}\/\d{4}$/.test(dateOrYmd)) {
                var p = dateOrYmd.split('/');
                day = new Date(parseInt(p[2], 10), parseInt(p[1], 10) - 1, parseInt(p[0], 10));
            }
        }
        if (!day || isNaN(day.getTime())) return false;
        var from = parseYmd(cfg().from);
        var to = parseYmd(cfg().to);
        if (!from || !to) return false;
        return day.getTime() >= from.getTime() && day.getTime() <= to.getTime();
    }

    function blocksConsultantOnDate(consultantId, dateOrYmd, calendarType) {
        if (!isEnabled()) return false;
        var isAjay = isAjayConsultantId(consultantId) || isAjayCalendarType(calendarType);
        return isAjay && dateIsBlocked(dateOrYmd);
    }

    /** Flatpickr disable callback — only when Ajay is selected. */
    function flatpickrDisableFn(getConsultantId) {
        return function (date) {
            var id = typeof getConsultantId === 'function' ? getConsultantId() : getConsultantId;
            return blocksConsultantOnDate(id, date);
        };
    }

    global.AjayBookingBlackoutUtil = {
        isEnabled: isEnabled,
        message: message,
        isAjayConsultantId: isAjayConsultantId,
        dateIsBlocked: dateIsBlocked,
        blocksConsultantOnDate: blocksConsultantOnDate,
        flatpickrDisableFn: flatpickrDisableFn,
    };
})(typeof window !== 'undefined' ? window : this);
