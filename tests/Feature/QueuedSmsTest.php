<?php

namespace Tests\Feature;

use App\Jobs\SendSmsNotifications;
use App\Models\Notification;
use App\Models\Resident;
use App\Models\User;
use App\Services\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class QueuedSmsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('t', 32)),
            'sms.queue_enabled' => true, 'sms.provider' => 'textbee',
            'sms.textbee.api_key' => 'test-key', 'sms.textbee.device_id' => 'test-device',
            'sms.textbee.sim_slot_index' => null]);
        Http::preventStrayRequests();
    }

    private function resident(string $phone = '09171234567'): Resident
    {
        return Resident::create(['name' => 'SMS Test Resident', 'address' => 'Gate, Bulan, Sorsogon',
            'qr_code' => 'BBC-' . uniqid(), 'contact_no' => $phone]);
    }

    public function test_notification_returns_without_contacting_provider_and_stores_a_durable_job(): void
    {
        $resident = $this->resident();
        $notification = app(SmsService::class)->notify($resident, 'Your request is approved.', null, 'approved');
        $this->assertSame('queued', $notification->status);
        Http::assertNothingSent();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('jobs', ['queue' => 'sms']);
        $rawRecipient = DB::table('notifications')->value('sms_recipient');
        $this->assertNotSame($resident->contact_no, $rawRecipient);
        $this->assertSame($resident->contact_no, $notification->sms_recipient);
        $this->assertArrayNotHasKey('sms_recipient', $notification->toArray());
        $payload = DB::table('jobs')->value('payload');
        $this->assertStringNotContainsString($resident->contact_no, $payload);
        $this->assertStringNotContainsString('Your request is approved.', $payload);
    }

    public function test_worker_sends_once_to_original_number_even_after_a_profile_edit(): void
    {
        $resident = $this->resident();
        $notification = app(SmsService::class)->notify($resident, 'Test announcement.');
        $resident->update(['contact_no' => '09181234567']);
        Http::fake(['*' => Http::response(['data' => ['success' => true, 'smsBatchId' => 'b', 'recipientCount' => 1]])]);
        $job = new SendSmsNotifications([$notification->notification_id]);
        $job->handle(app(SmsService::class));
        $job->handle(app(SmsService::class));
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['recipients'] === ['+639171234567']);
        $this->assertSame('sent', $notification->fresh()->status);
        $this->assertNull($notification->fresh()->sms_recipient);
    }

    public function test_announcement_saves_every_resident_but_batches_api_calls_and_deduplicates_numbers(): void
    {
        $residents = collect();
        for ($i = 0; $i < 26; $i++) $residents->push($this->resident('0917' . str_pad((string) $i, 7, '0', STR_PAD_LEFT)));
        $residents->push($this->resident('+639170000000'));
        $results = app(SmsService::class)->notifyMany($residents, 'BulanBotikaCare: Test announcement.', 'announcement');
        $this->assertCount(27, $results);
        $this->assertDatabaseCount('notifications', 27);
        $this->assertDatabaseCount('jobs', 2);
        Http::assertNothingSent();
        Http::fake(function ($request) {
            return Http::response(['data' => ['success' => true, 'smsBatchId' => 'b', 'recipientCount' => count($request['recipients'])]]);
        });
        // Exercise the actual database queue and worker, not only a mocked dispatch.
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'sms', '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1])->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertSame(26, Http::recorded()->sum(fn ($pair) => count($pair[0]['recipients'])));
        $this->assertSame(27, Notification::where('status', 'sent')->count());
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_invalid_number_and_missing_phone_are_not_sent(): void
    {
        $notification = app(SmsService::class)->notify($this->resident('123'), 'Test announcement.');
        (new SendSmsNotifications([$notification->notification_id]))->handle(app(SmsService::class));
        $this->assertSame('failed', $notification->fresh()->status);
        $resident = $this->resident();
        $resident->update(['contact_no' => null]);
        $logged = app(SmsService::class)->notify($resident, 'Test announcement.');
        $this->assertSame('logged', $logged->status);
        Http::assertNothingSent();
    }

    public function test_queue_and_notifications_roll_back_together(): void
    {
        $resident = $this->resident();
        DB::beginTransaction();
        app(SmsService::class)->notify($resident, 'Test announcement.');
        DB::rollBack();
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();
    }

    public function test_failed_job_marks_outstanding_notifications_failed_without_resending(): void
    {
        $notification = app(SmsService::class)->notify($this->resident(), 'Test announcement.');
        $job = new SendSmsNotifications([$notification->notification_id]);
        $job->failed(new \RuntimeException('Worker stopped'));
        $job->handle(app(SmsService::class));
        $this->assertSame('failed', $notification->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_password_messages_still_wait_for_provider_acceptance(): void
    {
        Http::fake(['*' => Http::response(['data' => ['successCount' => 1, 'failureCount' => 0]])]);
        $this->assertSame('sent', app(SmsService::class)->sendTo('09171234567', 'Temporary password: Example123', true));
        Http::assertSentCount(1);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_admin_announcement_reports_queued_instead_of_claiming_delivery(): void
    {
        $this->resident();
        $user = User::factory()->admin()->create();
        $headers = ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken];
        $this->postJson('/api/notifications/announce', ['message' => 'Test announcement.', 'category' => 'general'], $headers)
            ->assertOk()->assertJsonPath('queued', 1)->assertJsonPath('sent', 0);
        Http::assertNothingSent();
        $this->getJson('/api/notifications?per_page=25&status=queued', $headers)->assertOk()->assertJsonPath('meta.total', 1);
    }
}
