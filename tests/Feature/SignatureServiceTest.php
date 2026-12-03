<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Document;
use App\Models\Signer;
use App\Models\Admin;
use App\Models\Lead;
use App\Models\Staff;
use App\Services\SignatureService;
use App\Services\EmailConfigService;
use App\Services\MailRoutingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;

class SignatureServiceTest extends TestCase
{
    use RefreshDatabase;

    protected SignatureService $signatureService;
    protected EmailConfigService $emailConfigService;
    protected MailRoutingService $mockMailRouting;

    protected function setUp(): void
    {
        parent::setUp();

        $this->emailConfigService = new EmailConfigService();

        // Stub MailRoutingService; tests that assert on sendClosure swap in a mock.
        $this->mockMailRouting = $this->createStub(MailRoutingService::class);

        $this->signatureService = new SignatureService($this->emailConfigService, $this->mockMailRouting);

        Storage::fake('s3');
        Auth::guard('admin')->logout();
    }

    #[Test]
    public function it_can_send_document_for_signature()
    {
        // Create a test document
        $document = Document::factory()->create([
            'status'    => 'draft',
            'file_name' => 'Test Agreement.pdf',
        ]);

        $signers = [
            ['email' => 'john@example.com', 'name' => 'John Doe'],
            ['email' => 'jane@example.com', 'name' => 'Jane Smith']
        ];

        $options = [
            'subject' => 'Please sign this document',
            'message' => 'Test message'
        ];

        // Assert MailRoutingService::sendClosure is invoked once per signer
        $this->mockMailRouting = $this->createMock(MailRoutingService::class);
        $this->mockMailRouting
            ->expects($this->exactly(2))
            ->method('sendClosure');
        $this->signatureService = new SignatureService($this->emailConfigService, $this->mockMailRouting);

        // Send document for signature
        $result = $this->signatureService->send($document, $signers, $options);

        // Assert success
        $this->assertTrue($result);

        // Assert document status updated
        $this->assertEquals('sent', $document->fresh()->status);
        $this->assertEquals(2, $document->fresh()->signer_count);
        $this->assertEquals('john@example.com', $document->fresh()->primary_signer_email);

        // Assert signers created
        $this->assertCount(2, $document->signers);
        
        $firstSigner = $document->signers->first();
        $this->assertEquals('john@example.com', $firstSigner->email);
        $this->assertEquals('John Doe', $firstSigner->name);
        $this->assertEquals('pending', $firstSigner->status);
        $this->assertNotNull($firstSigner->token);
        $this->assertEquals(64, strlen($firstSigner->token));

    }

    #[Test]
    public function it_can_send_reminder_to_signer()
    {
        $document = Document::factory()->create(['status' => 'sent']);
        $signer = Signer::factory()->create([
            'document_id' => $document->id,
            'status' => 'pending',
            'reminder_count' => 0,
            'last_reminder_sent_at' => null
        ]);

        $result = $this->signatureService->remind($signer);

        $this->assertTrue($result);
        
        $signer->refresh();
        $this->assertEquals(1, $signer->reminder_count);
        $this->assertNotNull($signer->last_reminder_sent_at);
    }

    #[Test]
    public function it_enforces_10_minute_cooldown_for_first_three_reminders()
    {
        $document = Document::factory()->create(['status' => 'sent']);
        $signer = Signer::factory()->create([
            'document_id' => $document->id,
            'status' => 'pending',
            'reminder_count' => 1,
            'last_reminder_sent_at' => now()->subMinutes(5),
        ]);

        $result = $this->signatureService->remind($signer);

        $this->assertFalse($result);
        $this->assertEquals(1, $signer->fresh()->reminder_count);
    }

    #[Test]
    public function it_enforces_24_hour_cooldown_after_three_reminders()
    {
        $document = Document::factory()->create(['status' => 'sent']);
        $signer = Signer::factory()->create([
            'document_id' => $document->id,
            'status' => 'pending',
            'reminder_count' => 3,
            'last_reminder_sent_at' => now()->subHours(12),
        ]);

        $result = $this->signatureService->remind($signer);

        $this->assertFalse($result);
        $this->assertEquals(3, $signer->fresh()->reminder_count);
    }

    #[Test]
    public function it_can_void_a_document()
    {
        $document = Document::factory()->create(['status' => 'sent']);

        $result = $this->signatureService->void($document, 'No longer needed');

        $this->assertTrue($result);
        $this->assertEquals('voided', $document->fresh()->status);
    }

    #[Test]
    public function it_can_associate_document_with_client()
    {
        $document = Document::factory()->create();
        $client = Admin::factory()->create(['role' => 2]);
        $staff = Staff::factory()->create();

        $this->actingAs($staff, 'admin');

        $result = $this->signatureService->associate($document, 'client', $client->id, 'Test note');

        $this->assertTrue($result);
        
        $document->refresh();
        $this->assertEquals($client->id, $document->client_id);
        $this->assertNull($document->lead_id);
    }

    #[Test]
    public function it_can_associate_document_with_lead()
    {
        $document = Document::factory()->create();
        $lead = Lead::factory()->create();

        $staff = Staff::factory()->create();
        $this->actingAs($staff, 'admin');

        $result = $this->signatureService->associate($document, 'lead', $lead->id, 'Test note');

        $this->assertTrue($result);
        
        $document->refresh();
        $this->assertEquals($lead->id, $document->lead_id);
        $this->assertNull($document->client_id);
    }

    #[Test]
    public function it_can_detach_document_from_association()
    {
        $client = Admin::factory()->create(['role' => 2]);
        $document = Document::factory()->create([
            'client_id' => $client->id,
            'lead_id' => null
        ]);

        $admin = Staff::factory()->create();
        $this->actingAs($admin, 'admin');

        $result = $this->signatureService->detach($document, 'Test reason');

        $this->assertTrue($result);
        
        $document->refresh();
        $this->assertNull($document->client_id);
        $this->assertNull($document->lead_id);
    }

    #[Test]
    public function it_can_suggest_association_by_email_for_client()
    {
        $client = Admin::factory()->create([
            'role' => 2,
            'email' => 'client@example.com',
            'first_name' => 'John',
            'last_name' => 'Client'
        ]);

        $suggestion = $this->signatureService->suggestAssociation('client@example.com');

        $this->assertNotNull($suggestion);
        $this->assertEquals('client', $suggestion['type']);
        $this->assertEquals($client->id, $suggestion['id']);
        $this->assertEquals('John Client', $suggestion['name']);
        $this->assertEquals('client@example.com', $suggestion['email']);
    }

    #[Test]
    public function it_can_suggest_association_by_email_for_lead()
    {
        $lead = Lead::factory()->create([
            'email' => 'lead@example.com',
            'first_name' => 'Jane',
            'last_name' => 'Lead'
        ]);

        $suggestion = $this->signatureService->suggestAssociation('lead@example.com');

        $this->assertNotNull($suggestion);
        $this->assertEquals('lead', $suggestion['type']);
        $this->assertEquals($lead->id, $suggestion['id']);
        $this->assertEquals('Jane Lead', $suggestion['name']);
        $this->assertEquals('lead@example.com', $suggestion['email']);
    }

    #[Test]
    public function it_returns_null_when_no_match_found()
    {
        $suggestion = $this->signatureService->suggestAssociation('nonexistent@example.com');

        $this->assertNull($suggestion);
    }

    #[Test]
    public function it_can_archive_old_drafts()
    {
        // Create old drafts (35 days old)
        Document::factory()->count(3)->create([
            'status' => 'draft',
            'created_at' => now()->subDays(35),
        ]);

        // Create recent draft (10 days old)
        Document::factory()->create([
            'status' => 'draft',
            'created_at' => now()->subDays(10),
        ]);

        // Create sent document (should not be archived)
        Document::factory()->create([
            'status' => 'sent',
            'created_at' => now()->subDays(35),
        ]);

        $count = $this->signatureService->archiveOldDrafts(30);

        $this->assertEquals(3, $count);
        $this->assertEquals(3, Document::where('status', 'archived')->count());
    }

    #[Test]
    public function it_can_get_pending_count_for_user()
    {
        $user = Admin::factory()->create(['role' => 1]);

        // Create documents for this user
        Document::factory()->count(2)->create([
            'created_by' => $user->id,
            'status' => 'sent',
        ]);

        // Create document for another user
        Document::factory()->create([
            'created_by' => 999,
            'status' => 'sent',
        ]);

        // Create signed document
        Document::factory()->create([
            'created_by' => $user->id,
            'status' => 'signed',
        ]);

        $count = $this->signatureService->getPendingCount($user->id);

        $this->assertEquals(2, $count);
    }
}

