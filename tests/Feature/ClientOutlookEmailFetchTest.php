<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\ClientMatter;
use App\Models\EmailLog;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ClientOutlookEmailFetchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        \Illuminate\Support\Facades\DB::table('user_roles')->insertOrIgnore([
            ['id' => 1, 'name' => 'Admin', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    #[Test]
    public function client_email_list_without_matter_id_returns_mail_for_all_matters(): void
    {
        $staff = Staff::factory()->superAdmin()->create(['status' => 1]);
        $client = Admin::factory()->create(['type' => 'client', 'is_archived' => 0]);

        $matterA = ClientMatter::query()->create([
            'client_id' => $client->id,
            'client_unique_matter_no' => 'FAM_1',
            'status' => '1',
        ]);
        $matterB = ClientMatter::query()->create([
            'client_id' => $client->id,
            'client_unique_matter_no' => 'CIV_2',
            'status' => '1',
        ]);

        EmailLog::query()->create([
            'from_mail' => 'a@example.com',
            'to_mail' => 'b@example.com',
            'subject' => 'Matter A mail',
            'client_id' => $client->id,
            'client_matter_id' => $matterA->id,
            'type' => 'client',
            'mail_type' => 1,
            'mail_body_type' => 'inbox',
            'conversion_type' => 'conversion_email_fetch',
        ]);
        EmailLog::query()->create([
            'from_mail' => 'c@example.com',
            'to_mail' => 'd@example.com',
            'subject' => 'Matter B mail',
            'client_id' => $client->id,
            'client_matter_id' => $matterB->id,
            'type' => 'client',
            'mail_type' => 1,
            'mail_body_type' => 'inbox',
            'conversion_type' => 'conversion_email_fetch',
        ]);

        $this->actingAs($staff, 'admin');

        $response = $this->getJson('/clients/outlook/fetch-all?folder=all&client_id=' . $client->id);

        $response->assertOk();
        $subjects = collect($response->json('emails') ?? [])->pluck('subject')->all();
        $this->assertContains('Matter A mail', $subjects);
        $this->assertContains('Matter B mail', $subjects);
    }

    #[Test]
    public function client_email_list_with_matter_id_includes_client_scoped_uploads(): void
    {
        $staff = Staff::factory()->superAdmin()->create(['status' => 1]);
        $client = Admin::factory()->create(['type' => 'client', 'is_archived' => 0]);

        $matter = ClientMatter::query()->create([
            'client_id' => $client->id,
            'client_unique_matter_no' => 'FAM_1',
            'status' => '1',
        ]);

        EmailLog::query()->create([
            'from_mail' => 'a@example.com',
            'to_mail' => 'b@example.com',
            'subject' => 'Client scoped upload',
            'client_id' => $client->id,
            'client_matter_id' => null,
            'type' => '',
            'mail_type' => 1,
            'mail_body_type' => 'inbox',
            'conversion_type' => 'conversion_email_fetch',
            'uploaded_doc_id' => 999,
        ]);

        $this->actingAs($staff, 'admin');

        $response = $this->getJson(
            '/clients/outlook/fetch-all?folder=all&client_id=' . $client->id . '&client_matter_id=' . $matter->id
        );

        $response->assertOk();
        $subjects = collect($response->json('emails') ?? [])->pluck('subject')->all();
        $this->assertContains('Client scoped upload', $subjects);
    }

    #[Test]
    public function all_mail_list_keeps_staff_manual_upload_when_same_message_already_assigned(): void
    {
        $staff = Staff::factory()->superAdmin()->create(['status' => 1]);
        $client = Admin::factory()->create(['type' => 'client', 'is_archived' => 0]);
        $matter = ClientMatter::query()->create([
            'client_id' => $client->id,
            'client_unique_matter_no' => 'MERITS_1',
            'status' => '1',
        ]);
        $sentAt = now()->subHour();
        $subject = 'Duplicate manual upload list test';

        $assigned = EmailLog::query()->create([
            'from_mail' => 'jess@example.com',
            'to_mail' => 'office@example.com',
            'subject' => $subject,
            'client_id' => $client->id,
            'client_matter_id' => $matter->id,
            'type' => 'client',
            'mail_type' => 1,
            'mail_body_type' => 'inbox',
            'message_id' => '<dup-list@example.com>',
            'fetch_mail_sent_time' => $sentAt,
            'synced_email_id' => 501,
            'imap_uid' => 77,
            'sync_source' => EmailLog::SYNC_SOURCE_CRON,
            'sync_assignment_status' => 'auto_assigned',
        ]);
        $manual = EmailLog::query()->create([
            'from_mail' => 'jess@example.com',
            'to_mail' => 'office@example.com',
            'subject' => $subject,
            'client_id' => $client->id,
            'client_matter_id' => $matter->id,
            'type' => 'client',
            'mail_type' => 1,
            'mail_body_type' => 'inbox',
            'message_id' => '<dup-list@example.com>',
            'fetch_mail_sent_time' => $sentAt,
            'sync_source' => EmailLog::SYNC_SOURCE_UPLOAD,
            'conversion_type' => 'conversion_email_fetch',
            'uploaded_doc_id' => 901,
        ]);

        $this->actingAs($staff, 'admin');

        $response = $this->getJson(
            '/clients/outlook/fetch-all?folder=all&client_id='.$client->id.'&client_matter_id='.$matter->id
        );

        $response->assertOk();
        $ids = collect($response->json('emails') ?? [])->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();
        $this->assertContains($assigned->id, $ids);
        $this->assertContains($manual->id, $ids);
    }

    #[Test]
    public function all_mail_list_still_collapses_duplicate_imap_copies(): void
    {
        $staff = Staff::factory()->superAdmin()->create(['status' => 1]);
        $client = Admin::factory()->create(['type' => 'client', 'is_archived' => 0]);
        $matter = ClientMatter::query()->create([
            'client_id' => $client->id,
            'client_unique_matter_no' => 'MERITS_1',
            'status' => '1',
        ]);
        $sentAt = now()->subHour();

        $older = EmailLog::query()->create([
            'from_mail' => 'sync@example.com',
            'to_mail' => 'office@example.com',
            'subject' => 'IMAP duplicate collapse test',
            'client_id' => $client->id,
            'client_matter_id' => $matter->id,
            'type' => 'client',
            'mail_type' => 1,
            'mail_body_type' => 'inbox',
            'message_id' => '<imap-dup@example.com>',
            'fetch_mail_sent_time' => $sentAt,
            'synced_email_id' => 601,
            'imap_uid' => 81,
            'sync_source' => EmailLog::SYNC_SOURCE_CRON,
            'sync_assignment_status' => 'auto_assigned',
        ]);
        $newer = EmailLog::query()->create([
            'from_mail' => 'sync@example.com',
            'to_mail' => 'office@example.com',
            'subject' => 'IMAP duplicate collapse test',
            'client_id' => $client->id,
            'client_matter_id' => $matter->id,
            'type' => 'client',
            'mail_type' => 1,
            'mail_body_type' => 'inbox',
            'message_id' => '<imap-dup@example.com>',
            'fetch_mail_sent_time' => $sentAt,
            'synced_email_id' => 602,
            'imap_uid' => 82,
            'sync_source' => EmailLog::SYNC_SOURCE_CRON,
            'sync_assignment_status' => 'auto_assigned',
        ]);

        $this->actingAs($staff, 'admin');

        $response = $this->getJson(
            '/clients/outlook/fetch-all?folder=all&client_id='.$client->id.'&client_matter_id='.$matter->id
        );

        $response->assertOk();
        $ids = collect($response->json('emails') ?? [])->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();
        $this->assertContains($older->id, $ids);
        $this->assertNotContains($newer->id, $ids);
    }

    #[Test]
    public function all_mail_list_still_prefers_crm_sent_over_imported_copy(): void
    {
        $staff = Staff::factory()->superAdmin()->create(['status' => 1]);
        $client = Admin::factory()->create(['type' => 'client', 'is_archived' => 0]);
        $matter = ClientMatter::query()->create([
            'client_id' => $client->id,
            'client_unique_matter_no' => 'MERITS_1',
            'status' => '1',
        ]);
        $sentAt = now()->subHour();

        $imported = EmailLog::query()->create([
            'from_mail' => 'office@example.com',
            'to_mail' => 'client@example.com',
            'subject' => 'Sent collapse test',
            'client_id' => $client->id,
            'client_matter_id' => $matter->id,
            'type' => 'client',
            'mail_type' => 1,
            'mail_body_type' => 'inbox',
            'message_id' => '<sent-dup@example.com>',
            'fetch_mail_sent_time' => $sentAt,
            'synced_email_id' => 701,
            'imap_uid' => 91,
            'sync_source' => EmailLog::SYNC_SOURCE_CRON,
            'sync_assignment_status' => 'auto_assigned',
        ]);
        $crmSent = EmailLog::query()->create([
            'from_mail' => 'office@example.com',
            'to_mail' => 'client@example.com',
            'subject' => 'Sent collapse test',
            'client_id' => $client->id,
            'client_matter_id' => $matter->id,
            'type' => 'client',
            'mail_type' => 2,
            'mail_body_type' => 'sent',
            'message_id' => '<sent-dup@example.com>',
            'fetch_mail_sent_time' => $sentAt,
            'send_status' => EmailLog::SEND_STATUS_SENT,
            'sync_source' => EmailLog::SYNC_SOURCE_COMPOSE,
        ]);

        $this->actingAs($staff, 'admin');

        $response = $this->getJson(
            '/clients/outlook/fetch-all?folder=all&client_id='.$client->id.'&client_matter_id='.$matter->id
        );

        $response->assertOk();
        $ids = collect($response->json('emails') ?? [])->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();
        $this->assertContains($crmSent->id, $ids);
        $this->assertNotContains($imported->id, $ids);
    }
}
