<?php

namespace Tests\Unit;

use App\Services\EmailMatchingService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EmailMatchingSubjectReferenceTest extends TestCase
{
    #[Test]
    public function it_extracts_bansal_client_ids_and_matter_codes_from_subject(): void
    {
        $service = new EmailMatchingService;
        $subject = 'RE: 000 and ROI | Gurdeep Singh Cheema | GURD2600002 / CRM_2 | Adjourned to 2 December 2026';

        $this->assertContains('GURD2600002', $service->extractClientReferences($subject));
        $this->assertContains('CRM_2', $service->extractMatterReferences($subject));
        $this->assertSame([
            ['client_ref' => 'GURD2600002', 'matter_ref' => 'CRM_2'],
        ], $service->extractClientMatterPairs($subject));
    }

    #[Test]
    public function it_extracts_our_ref_client_and_matter_pair(): void
    {
        $service = new EmailMatchingService;
        $subject = 'Re: Letter of Demand Process | Our ref RAMA2600168 / CIV_1 | Your ref V123';

        $this->assertContains('RAMA2600168', $service->extractClientReferences($subject));
        $this->assertContains('CIV_1', $service->extractMatterReferences($subject));
        $this->assertSame([
            ['client_ref' => 'RAMA2600168', 'matter_ref' => 'CIV_1'],
        ], $service->extractClientMatterPairs($subject));
    }

    #[Test]
    public function it_still_extracts_legacy_cli_client_ids(): void
    {
        $service = new EmailMatchingService;

        $this->assertContains('CLI12345', $service->extractClientReferences('Matter CLI12345 update'));
    }

    #[Test]
    public function it_extracts_ref_tagged_lead_reference_from_appointment_subject(): void
    {
        $service = new EmailMatchingService;
        $subject = 'Re: Appointment Confirmed - (Ref: ARIS2600291)';

        $this->assertContains('ARIS2600291', $service->extractClientReferences($subject));
    }

    #[Test]
    public function it_allows_filing_without_matter_only_for_leads_with_no_matters(): void
    {
        $service = new EmailMatchingService;
        $lead = \App\Models\Admin::factory()->create(['type' => 'lead', 'is_archived' => 0]);
        $client = \App\Models\Admin::factory()->create(['type' => 'client', 'is_archived' => 0]);

        $this->assertTrue($service->allowsFilingWithoutMatter((int) $lead->id));
        $this->assertFalse($service->allowsFilingWithoutMatter((int) $client->id));

        \App\Models\ClientMatter::create([
            'client_id' => $lead->id,
            'client_unique_matter_no' => 'CIV_1',
            'matter_status' => 1,
        ]);
        $this->assertFalse($service->allowsFilingWithoutMatter((int) $lead->id));
    }

    #[Test]
    public function it_extracts_client_name_candidates_from_pipe_subjects(): void
    {
        $service = new EmailMatchingService;
        $subject = 'RE: 000 and ROI | Gurdeep Singh Cheema | Adjourned to 2 December 2026';

        $this->assertContains('Gurdeep Singh Cheema', $service->extractNameCandidates($subject));
        $this->assertNotContains('Adjourned to 2 December 2026', $service->extractNameCandidates($subject));
    }

    #[Test]
    public function it_does_not_treat_plain_sentences_as_client_ids(): void
    {
        $service = new EmailMatchingService;

        $this->assertSame([], $service->extractClientReferences('Re: Hearing tomorrow at Sunshine Magistrates Court'));
        $this->assertSame([], $service->extractClientMatterPairs('Re: Hearing tomorrow at Sunshine Magistrates Court'));
    }

    #[Test]
    public function it_resolves_unique_matter_when_only_one_is_active(): void
    {
        $service = new EmailMatchingService;
        $matters = [
            ['id' => 10, 'matter_no' => 'CRM_2', 'matter_title' => 'Criminal Law', 'matter_active' => true],
            ['id' => 11, 'matter_no' => 'CRM_3', 'matter_title' => 'Criminal Law', 'matter_active' => false],
            ['id' => 12, 'matter_no' => 'CRM_1', 'matter_title' => 'Criminal Law', 'matter_active' => false],
        ];

        $resolved = $service->resolveUniqueAssignableMatter($matters);

        $this->assertNotNull($resolved);
        $this->assertSame(10, $resolved['id']);
        $this->assertNull($service->resolveUniqueAssignableMatter([
            ['id' => 1, 'matter_active' => true],
            ['id' => 2, 'matter_active' => true],
        ]));
    }

    #[Test]
    public function it_extracts_recipient_emails_from_to_cc_bcc_fields(): void
    {
        $service = new EmailMatchingService;

        $addresses = $service->normalizeRecipientAddressList([
            'to_mail' => 'Client One <client@example.com>',
            'cc' => 'other@example.org, firm@bansallawyers.com.au',
            'bcc' => 'hidden@example.net',
        ]);

        $this->assertContains('client@example.com', $addresses);
        $this->assertContains('other@example.org', $addresses);
        $this->assertContains('hidden@example.net', $addresses);
    }

    #[Test]
    public function it_does_not_auto_resolve_when_multiple_active_matters_exist(): void
    {
        $service = new EmailMatchingService;

        $this->assertNull($service->resolveUniqueAssignableMatter([
            ['id' => 1, 'matter_no' => 'CRM_1', 'matter_active' => true],
            ['id' => 2, 'matter_no' => 'CRM_2', 'matter_active' => true],
        ]));
    }

    #[Test]
    public function it_resolves_unique_matter_when_client_has_only_one_matter(): void
    {
        $service = new EmailMatchingService;
        $matters = [
            ['id' => 99, 'matter_no' => 'CIV_1', 'matter_title' => 'Civil', 'matter_active' => false],
        ];

        $resolved = $service->resolveUniqueAssignableMatter($matters);

        $this->assertNotNull($resolved);
        $this->assertSame(99, $resolved['id']);
    }

    #[Test]
    public function it_offers_only_active_matters_when_staff_must_choose(): void
    {
        $service = new EmailMatchingService;
        $matters = [
            ['id' => 1, 'matter_active' => true],
            ['id' => 2, 'matter_active' => true],
            ['id' => 3, 'matter_active' => false],
        ];

        $choice = $service->mattersForStaffChoice($matters);

        $this->assertCount(2, $choice);
        $this->assertSame([1, 2], array_column($choice, 'id'));

        $allInactive = [
            ['id' => 4, 'matter_active' => false],
            ['id' => 5, 'matter_active' => false],
        ];
        $this->assertSame($allInactive, $service->mattersForStaffChoice($allInactive));
    }

    #[Test]
    public function it_returns_no_auto_sync_recipient_targets_without_recipient_addresses(): void
    {
        $service = new EmailMatchingService;

        $this->assertSame([], $service->autoSyncRecipientClientTargets([]));
        $this->assertNull($service->findUniqueClientByRecipientEmails(['subject' => 'Hello']));
    }
}
