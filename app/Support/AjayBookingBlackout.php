<?php

namespace App\Support;

use App\Models\AppointmentConsultant;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Config;

/**
 * CRM-only temporary leave window for Ajay (Schedule Appointment + reschedule).
 * Does not call the public website booking API.
 */
final class AjayBookingBlackout
{
    public static function enabled(): bool
    {
        return (bool) Config::get('booking_calendar.ajay_booking_blackout.enabled', false);
    }

    public static function message(): string
    {
        return (string) Config::get(
            'booking_calendar.ajay_booking_blackout.message',
            'Ajay is unavailable for the selected date. Please choose another date or consultant.'
        );
    }

    public static function ajayConsultantId(): int
    {
        return (int) Config::get('booking_calendar.local_consultant_id_by_calendar_type.ajay', 2);
    }

    public static function fromDate(): ?Carbon
    {
        return self::parseConfigDate(Config::get('booking_calendar.ajay_booking_blackout.from'));
    }

    public static function toDate(): ?Carbon
    {
        return self::parseConfigDate(Config::get('booking_calendar.ajay_booking_blackout.to'));
    }

    /**
     * Config payload for Schedule Appointment / calendar JS.
     *
     * @return array{enabled: bool, consultant_id: int, calendar_type: string, from: string|null, to: string|null, message: string}
     */
    public static function clientConfig(): array
    {
        $from = self::fromDate();
        $to = self::toDate();

        return [
            'enabled' => self::enabled() && $from && $to,
            'consultant_id' => self::ajayConsultantId(),
            'calendar_type' => 'ajay',
            'from' => $from?->toDateString(),
            'to' => $to?->toDateString(),
            'message' => self::message(),
        ];
    }

    public static function isAjayConsultant(?AppointmentConsultant $consultant): bool
    {
        if (! $consultant) {
            return false;
        }

        if (strcasecmp((string) $consultant->calendar_type, 'ajay') === 0) {
            return true;
        }

        $configuredId = self::ajayConsultantId();
        if ($configuredId > 0 && (int) $consultant->id === $configuredId) {
            return true;
        }

        return stripos((string) $consultant->name, 'Ajay') !== false;
    }

    public static function isAjayConsultantId(null|int|string $consultantId): bool
    {
        if ($consultantId === null || $consultantId === '') {
            return false;
        }

        $id = (int) $consultantId;
        if ($id <= 0) {
            return false;
        }

        if ($id === self::ajayConsultantId()) {
            return true;
        }

        $consultant = AppointmentConsultant::query()->find($id);

        return self::isAjayConsultant($consultant);
    }

    public static function dateIsBlocked(CarbonInterface|string|null $date): bool
    {
        if (! self::enabled()) {
            return false;
        }

        $from = self::fromDate();
        $to = self::toDate();
        if (! $from || ! $to) {
            return false;
        }

        $day = self::normalizeToDate($date);
        if (! $day) {
            return false;
        }

        return $day->betweenIncluded($from->copy()->startOfDay(), $to->copy()->endOfDay());
    }

    /**
     * True when booking/rescheduling Ajay onto a blackout date.
     */
    public static function blocks(?AppointmentConsultant $consultant, CarbonInterface|string|null $date): bool
    {
        return self::isAjayConsultant($consultant) && self::dateIsBlocked($date);
    }

    public static function blocksConsultantId(null|int|string $consultantId, CarbonInterface|string|null $date): bool
    {
        return self::isAjayConsultantId($consultantId) && self::dateIsBlocked($date);
    }

    private static function parseConfigDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse(trim($value), Config::get('app.timezone', 'Australia/Melbourne'))->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function normalizeToDate(CarbonInterface|string|null $date): ?Carbon
    {
        if ($date === null || $date === '') {
            return null;
        }

        try {
            if ($date instanceof CarbonInterface) {
                return Carbon::instance($date)->timezone(Config::get('app.timezone', 'Australia/Melbourne'))->startOfDay();
            }

            $raw = trim((string) $date);
            if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $raw)) {
                return Carbon::createFromFormat('d/m/Y', $raw, Config::get('app.timezone', 'Australia/Melbourne'))->startOfDay();
            }

            return Carbon::parse($raw, Config::get('app.timezone', 'Australia/Melbourne'))->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }
}
