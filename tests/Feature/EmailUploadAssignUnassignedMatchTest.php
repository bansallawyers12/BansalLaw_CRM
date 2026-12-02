<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\ClientMatter;
use App\Models\EmailLog;
use App\Models\Staff;
use App\Services\EmailSync\IncomingEmailSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EmailUploadAssignUnassignedMatchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Auth::guard('admin')->logout();

        \Illuminate\Support\Facades\DB::table('user_roles')->insertOrIgnore([
            ['id' => 1, 'name' => 'Admin', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    #[Test]
    public function staff_can_assign_unassigned_match_to_client_matter(): void
    {
        $staff = Staff::factory()->superAdmin()->create(['status' => 1]);
        $client = Admin::factory()->create(['type' => 'client', 'is_archived' => 0]);
        $matter = ClientMatter::create([
            'client_id' => $client->id,
            'client_unique_matter_no' => 'FAM_1',
            'matter_status' => 1,
        ]);

        $unassigned = EmailLog::query()->create([
            'subject' => 'Manual upload duplicate test',
            'from_mail' => 'a@example.com',
            'to_mail' => 'b@example.com',
            'sync_assignment_status' => 'unassigned',
            'synced_email_id' => 100,
            'mail_body_type' => 'inbox',
            'type' => 'client',
            'mail_type' => 1,
        ]);

        $this->actingAs($staff, 'admin')
            ->postJson(route('email.upload.assign-unassigned-match'), [
                'email_log_id' => $unassigned->id,
                'client_id' => $client->id,
                'client_matter_id' => $matter->id,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $unassigned->refresh();
        $this->assertSame((int) $client->id, (int) $unassigned->client_id);
        $this->assertSame((int) $matter->id, (int) $unassigned->client_matter_id);
        $this->assertSame('manual_assigned', $unassigned->sync_assignment_status);

        $unassignedList = EmailLog::query();
        IncomingEmailSyncService::applyUnassignedSyncedInboxScope($unassignedList);
        $this->assertFalse($unassignedList->whereKey($unassigned->id)->exists());
    }

    #[Test]
    public function staff_can_assign_unassigned_match_using_form_fields_and_matter_ref(): void
    {
        $staff = Staff::factory()->superAdmin()->create(['status' => 1]);
        $client = Admin::factory()->create(['type' => 'client', 'is_archived' => 0]);
        $matter = ClientMatter::create([
            'client_id' => $client->id,
            'client_unique_matter_no' => 'FAM_ASSIGN_REF',
            'matter_status' => 1,
        ]);

        $unassigned = EmailLog::query()->create([
            'subject' => 'FormData assign test',
            'from_mail' => 'a@example.com',
            'to_mail' => 'b@example.com',
            'sync_assignment_status' => 'unassigned',
            'synced_email_id' => 102,
            'mail_body_type' => 'inbox',
            'type' => 'client',
            'mail_type' => 1,
        ]);

        $this->actingAs($staff, 'admin')
            ->post(route('email.upload.assign-unassigned-match'), [
                'email_log_id' => $unassigned->id,
                'client_id' => $client->id,
                'client_matter_id' => 'FAM_ASSIGN_REF',
            ], [
                'Accept' => 'application/json',
                'X-Requested-With' => 'XMLHttpRequest',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $unassigned->refresh();
        $this->assertSame((int) $client->id, (int) $unassigned->client_id);
        $this->assertSame((int) $matter->id, (int) $unassigned->client_matter_id);
        $this->assertSame('manual_assigned', $unassigned->sync_assignment_status);
    }

    #[Test]
    public function assigning_unassigned_match_removes_duplicate_manual_upload_on_matter(): void
    {
        $staff = Staff::factory()->superAdmin()->create(['status' => 1]);
        $client = Admin::factory()->create(['type' => 'client', 'is_archived' => 0]);
        $matter = ClientMatter::create([
            'client_id' => $client->id,
            'client_unique_matter_no' => 'FAM_2',
            'matter_status' => 1,
        ]);

        $unassigned = EmailLog::query()->create([
            'subject' => 'Duplicate thread subject',
            'from_mail' => 'a@example.com',
            'to_mail' => 'b@example.com',
            'message_id' => '<dup@test.example>',
            'sync_assignment_status' => 'unassigned',
            'synced_email_id' => 101,
            'mail_body_type' => 'inbox',
            'type' => 'client',
            'mail_type' => 1,
        ]);

        $manual = EmailLog::query()->create([
            'subject' => 'Duplicate thread subject',
            'from_mail' => 'a@example.com',
            'to_mail' => 'b@example.com',
            'message_id' => '<dup@test.example>',
            'client_id' => $client->id,
            'client_matter_id' => $matter->id,
            'sync_source' => EmailLog::SYNC_SOURCE_UPLOAD,
            'uploaded_doc_id' => 5001,
            'mail_body_type' => 'inbox',
            'type' => 'client',
            'mail_type' => 1,
        ]);

        $this->actingAs($staff, 'admin')
            ->postJson(route('email.upload.assign-unassigned-match'), [
                'email_log_id' => $unassigned->id,
                'client_id' => $client->id,
                'client_matter_id' => $matter->id,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertNull(EmailLog::query()->find($manual->id));
        $unassigned->refresh();
        $this->assertSame('manual_assigned', $unassigned->sync_assignment_status);
        $this->assertSame(1, EmailLog::query()->where('client_matter_id', $matter->id)->count());
    }

    #[Test]
    public function staff_can_assign_unassigned_match_to_lead_without_matter(): void
    {
        $staff = Staff::factory()->superAdmin()->create(['status' => 1]);
        $lead = Admin::factory()->create([
            'type' => 'lead',
            'is_archived' => 0,
            'client_id' => 'ARIS2600999',
        ]);

        $unassigned = EmailLog::query()->create([
            'subject' => 'Lead without matter',
            'from_mail' => 'lead@example.com',
            'to_mail' => 'b@example.com',
            'sync_assignment_status' => 'unassigned',
            'synced_email_id' => 103,
            'mail_body_type' => 'inbox',
            'type' => 'lead',
            'mail_type' => 1,
        ]);

        $this->actingAs($staff, 'admin')
            ->postJson(route('clients.synced-emails.assign'), [
                'email_log_id' => $unassigned->id,
                'client_id' => $lead->id,
                'client_matter_id' => 0,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $unassigned->refresh();
        $this->assertSame((int) $lead->id, (int) $unassigned->client_id);
        $this->assertNull($unassigned->client_matter_id);
        $this->assertSame('manual_assigned', $unassigned->sync_assignment_status);
    }

    #[Test]
    public function both_assign_paths_accept_post(): void
    {
        $staff = Staff::factory()->superAdmin()->create(['status' => 1]);
        $client = Admin::factory()->create(['type' => 'client', 'is_archived' => 0]);
        $matter = ClientMatter::create([
            'client_id' => $client->id,
            'client_unique_matter_no' => 'FAM_UI_PATH',
            'matter_status' => 1,
        ]);

        $makeUnassigned = function (int $syncedId) use ($client) {
            return EmailLog::query()->create([
                'subject' => 'UI path assign test '.$syncedId,
                'from_mail' => 'a@example.com',
                'to_mail' => 'b@example.com',
                'sync_assignment_status' => 'unassigned',
                'synced_email_id' => $syncedId,
                'mail_body_type' => 'inbox',
                'type' => 'client',
                'mail_type' => 1,
            ]);
        };

        $first = $makeUnassigned(303);
        $this->actingAs($staff, 'admin')
            ->postJson('/assign-unassigned-email-match', [
                'email_log_id' => $first->id,
                'client_id' => $client->id,
                'client_matter_id' => $matter->id,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $second = $makeUnassigned(304);
        $this->actingAs($staff, 'admin')
            ->postJson('/clients/assign-unassigned-email-match', [
                'email_log_id' => $second->id,
                'client_id' => $client->id,
                'client_matter_id' => $matter->id,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);
    }
}
