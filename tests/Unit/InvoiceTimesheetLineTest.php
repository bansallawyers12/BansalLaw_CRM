<?php

namespace Tests\Unit;

use App\Support\InvoiceTimesheetLine;
use PHPUnit\Framework\TestCase;

class InvoiceTimesheetLineTest extends TestCase
{
    public function test_hourly_line_multiplies_hours_by_rate_and_adds_gst(): void
    {
        $line = InvoiceTimesheetLine::fromRequest([
            'billing_basis' => ['hourly'],
            'hours' => ['1.2'],
            'rate_ex_gst' => ['500.00'],
            'fee_earner_role' => ['Solicitor'],
            'payment_type' => ['Professional Fees'],
        ], 0);

        $this->assertSame(600.0, $line['amount_ex_gst']);
        $this->assertSame(60.0, $line['line_gst']);
        $this->assertSame(660.0, $line['withdraw_amount']);
        $this->assertSame('Yes', $line['gst_included']);
        $this->assertSame('Solicitor', $line['fee_earner_role']);
    }

    public function test_fixed_line_uses_entered_amount_and_gst_column(): void
    {
        $line = InvoiceTimesheetLine::fromRequest([
            'billing_basis' => ['fixed'],
            'amount_ex_gst' => ['1500.00'],
            'line_gst' => ['150.00'],
            'fee_earner_role' => ['Solicitor'],
            'payment_type' => ['Professional Fees'],
        ], 0);

        $this->assertSame(1500.0, $line['amount_ex_gst']);
        $this->assertSame(150.0, $line['line_gst']);
        $this->assertSame(1650.0, $line['withdraw_amount']);
        $this->assertSame('fixed', $line['billing_basis']);
    }

    public function test_legacy_gst_inclusive_amount_is_split(): void
    {
        $line = InvoiceTimesheetLine::fromRequest([
            'gst_included' => ['Yes'],
            'withdraw_amount' => ['550.00'],
            'payment_type' => ['Professional Fees'],
        ], 0);

        $this->assertSame(500.0, $line['amount_ex_gst']);
        $this->assertSame(50.0, $line['line_gst']);
        $this->assertSame(550.0, $line['withdraw_amount']);
    }

    public function test_gst_zero_is_preserved_for_gst_free_lines(): void
    {
        $line = InvoiceTimesheetLine::fromRequest([
            'billing_basis' => ['fixed'],
            'amount_ex_gst' => ['100.00'],
            'line_gst' => ['0'],
            'payment_type' => ['Government Fees'],
        ], 0);

        $this->assertSame(100.0, $line['amount_ex_gst']);
        $this->assertSame(0.0, $line['line_gst']);
        $this->assertSame(100.0, $line['withdraw_amount']);
        $this->assertSame('No', $line['gst_included']);
    }

    public function test_line_gst_included_no_zeros_line_gst(): void
    {
        $line = InvoiceTimesheetLine::fromRequest([
            'gst_included' => ['No'],
            'billing_basis' => ['hourly'],
            'hours' => ['1'],
            'rate_ex_gst' => ['500.00'],
            'line_gst' => ['50.00'],
            'payment_type' => ['Professional Fees'],
        ], 0);

        $this->assertSame(500.0, $line['amount_ex_gst']);
        $this->assertSame(0.0, $line['line_gst']);
        $this->assertSame(500.0, $line['withdraw_amount']);
        $this->assertSame('No', $line['gst_included']);
    }

    public function test_blank_cloned_row_is_detected(): void
    {
        $request = [
            'trans_date' => ['14/09/2026'],
            'payment_type' => [''],
            'description' => [''],
        ];
        $timesheet = InvoiceTimesheetLine::fromRequest($request, 0);

        $this->assertTrue(InvoiceTimesheetLine::isBlankRequestRow($request, 0, $timesheet));
    }

    public function test_form_level_fixed_mode_clears_hours(): void
    {
        $line = InvoiceTimesheetLine::fromRequest([
            'invoice_billing_mode' => 'fixed',
            'hours' => ['1.2'],
            'rate_ex_gst' => ['500.00'],
            'amount_ex_gst' => ['1500.00'],
            'line_gst' => ['150.00'],
            'payment_type' => ['Professional Fees'],
        ], 0);

        $this->assertSame('fixed', $line['billing_basis']);
        $this->assertNull($line['hours']);
        $this->assertSame(1500.0, $line['amount_ex_gst']);
    }

    public function test_pdf_hides_hours_for_fixed_only_invoices(): void
    {
        $this->assertFalse(InvoiceTimesheetLine::showsHoursColumn([
            (object) ['billing_basis' => 'fixed', 'hours' => null],
        ]));
        $this->assertTrue(InvoiceTimesheetLine::showsHoursColumn([
            (object) ['billing_basis' => 'hourly', 'hours' => 0.8],
        ]));
    }

    public function test_hourly_discount_line_uses_amount_without_hours(): void
    {
        $line = InvoiceTimesheetLine::fromRequest([
            'invoice_billing_mode' => 'hourly',
            'billing_basis' => ['hourly'],
            'payment_type' => ['Discount'],
            'hours' => [''],
            'rate_ex_gst' => [''],
            'amount_ex_gst' => ['250.00'],
            'line_gst' => ['25.00'],
        ], 0);

        $this->assertSame('hourly', $line['billing_basis']);
        $this->assertNull($line['hours']);
        $this->assertNull($line['rate_ex_gst']);
        $this->assertSame(250.0, $line['amount_ex_gst']);
        $this->assertSame(25.0, $line['line_gst']);
        $this->assertSame(275.0, $line['withdraw_amount']);
    }

    public function test_display_fee_earner_shows_role_only_not_name(): void
    {
        $line = (object) [
            'fee_earner_role' => 'Solicitor',
            'feeEarner' => (object) [
                'first_name' => 'Michael',
                'last_name' => 'Saleh',
            ],
        ];

        $this->assertSame('Solicitor', InvoiceTimesheetLine::displayFeeEarner($line));
    }

    public function test_pdf_totals_sum_gst_column(): void
    {
        $lines = [
            (object) [
                'payment_type' => 'Professional Fees',
                'amount_ex_gst' => 5400,
                'line_gst' => 540,
                'withdraw_amount' => 5940,
            ],
        ];

        $totals = InvoiceTimesheetLine::pdfTotals($lines);

        $this->assertSame(5400.0, $totals['ex_gst']);
        $this->assertSame(540.0, $totals['gst']);
        $this->assertSame(5940.0, $totals['incl_gst']);
    }

    public function test_pdf_fee_and_discount_splits_ex_gst_before_balance(): void
    {
        $lines = [
            (object) [
                'payment_type' => 'Professional Fees',
                'amount_ex_gst' => 5500,
                'line_gst' => 550,
                'withdraw_amount' => 6050,
            ],
            (object) [
                'payment_type' => 'Discount',
                'amount_ex_gst' => 4500,
                'line_gst' => 450,
                'withdraw_amount' => 4950,
            ],
        ];

        $split = InvoiceTimesheetLine::pdfFeeAndDiscount($lines);
        $totals = InvoiceTimesheetLine::pdfTotals($lines);

        $this->assertSame(5500.0, $split['fees_ex_gst']);
        $this->assertSame(4500.0, $split['discount_ex_gst']);
        $this->assertSame(1000.0, $split['balance_ex_gst']);
        $this->assertSame($totals['ex_gst'], $split['balance_ex_gst']);
        $this->assertSame(100.0, $totals['gst']);
        $this->assertSame(1100.0, $totals['incl_gst']);
    }
}
