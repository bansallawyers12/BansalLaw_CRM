<?php

namespace Tests\Unit;

use App\Models\AppointmentConsultant;
use App\Support\AjayBookingBlackout;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AjayBookingBlackoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.timezone' => 'Australia/Melbourne',
            'booking_calendar.local_consultant_id_by_calendar_type.ajay' => 2,
            'booking_calendar.ajay_booking_blackout.enabled' => true,
            'booking_calendar.ajay_booking_blackout.from' => '2026-12-04',
            'booking_calendar.ajay_booking_blackout.to' => '2027-01-03',
            'booking_calendar.ajay_booking_blackout.message' => 'Ajay blackout test message',
        ]);
    }

    #[Test]
    public function it_blocks_ajay_dates_inside_inclusive_range(): void
    {
        $ajay = new AppointmentConsultant([
            'name' => 'Ajay',
            'calendar_type' => 'ajay',
            'is_active' => true,
        ]);
        $ajay->id = 2;

        $this->assertTrue(AjayBookingBlackout::blocks($ajay, '2026-12-04'));
        $this->assertTrue(AjayBookingBlackout::blocks($ajay, '2026-12-10'));
        $this->assertTrue(AjayBookingBlackout::blocks($ajay, '2027-01-03'));
        $this->assertTrue(AjayBookingBlackout::blocks($ajay, '10/12/2026'));
        $this->assertTrue(AjayBookingBlackout::blocks(
            $ajay,
            Carbon::parse('2026-12-25 15:30:00', 'Australia/Melbourne')
        ));
    }

    #[Test]
    public function it_allows_ajay_outside_range_and_other_consultants_inside_range(): void
    {
        $ajay = new AppointmentConsultant([
            'name' => 'Ajay',
            'calendar_type' => 'ajay',
            'is_active' => true,
        ]);
        $ajay->id = 2;

        $kunal = new AppointmentConsultant([
            'name' => 'Michael',
            'calendar_type' => 'kunal',
            'is_active' => true,
        ]);
        $kunal->id = 1;

        $this->assertFalse(AjayBookingBlackout::blocks($ajay, '2026-12-03'));
        $this->assertFalse(AjayBookingBlackout::blocks($ajay, '2027-01-04'));
        $this->assertFalse(AjayBookingBlackout::blocks($kunal, '2026-12-10'));
        $this->assertFalse(AjayBookingBlackout::blocks(null, '2026-12-10'));
    }

    #[Test]
    public function it_can_be_disabled_via_config(): void
    {
        config(['booking_calendar.ajay_booking_blackout.enabled' => false]);

        $ajay = new AppointmentConsultant([
            'name' => 'Ajay',
            'calendar_type' => 'ajay',
            'is_active' => true,
        ]);
        $ajay->id = 2;

        $this->assertFalse(AjayBookingBlackout::blocks($ajay, '2026-12-10'));
        $this->assertFalse(AjayBookingBlackout::clientConfig()['enabled']);
    }

    #[Test]
    public function client_config_exposes_range_for_js(): void
    {
        $cfg = AjayBookingBlackout::clientConfig();

        $this->assertTrue($cfg['enabled']);
        $this->assertSame(2, $cfg['consultant_id']);
        $this->assertSame('ajay', $cfg['calendar_type']);
        $this->assertSame('2026-12-04', $cfg['from']);
        $this->assertSame('2027-01-03', $cfg['to']);
        $this->assertSame('Ajay blackout test message', $cfg['message']);
    }
}
