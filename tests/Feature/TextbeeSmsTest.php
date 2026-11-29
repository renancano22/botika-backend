<?php

namespace Tests\Feature;

use App\Services\SmsService;
use App\Models\Resident;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class TextbeeSmsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'sms.provider' => 'textbee',
            'sms.textbee.api_key' => 'test-textbee-key',
            'sms.textbee.device_id' => 'test-device',
            'sms.textbee.url' => 'https://api.textbee.dev/api/v1/gateway',
            'sms.textbee.sim_slot_index' => null,
            'sms.semaphore.api_key' => 'old-key',
        ]);
        Http::preventStrayRequests();
    }

    public function test_mobile_formats_send_one_recipient_as_json_with_header_authentication(): void
    {
        Http::fake(['*' => Http::response(['data' => ['success' => true, 'smsBatchId' => 'batch-1', 'recipientCount' => 1]])]);
        $this->assertTrue(app(SmsService::class)->ready());
        foreach (['09171234567', '9171234567', '639171234567', '+63 917-123-4567'] as $number) {
            $this->assertSame('sent', app(SmsService::class)->sendTo($number, 'BulanBotikaCare SMS test.'));
        }
        Http::assertSentCount(4);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('https://api.textbee.dev/api/v1/gateway/send-sms', $request->url());
            $this->assertTrue($request->hasHeader('x-api-key', 'test-textbee-key'));
            $this->assertTrue($request->hasHeader('Content-Type', 'application/json'));
            $this->assertSame(['+639171234567'], $request['recipients']);
            $this->assertSame('test-device', $request['deviceId']);
            $this->assertArrayNotHasKey('simSlotIndex', $request->data());
            $this->assertArrayNotHasKey('apikey', $request->data());
        }
    }

    public function test_immediate_dispatch_response_is_accepted(): void
    {
        Http::fake(['*' => Http::response(['data' => ['successCount' => 1, 'failureCount' => 0]])]);
        $this->assertSame('sent', app(SmsService::class)->sendTo('09171234567', 'Test'));
    }

    public function test_missing_credentials_do_not_fall_back_to_semaphore(): void
    {
        Http::fake();
        foreach ([['sms.textbee.api_key' => ''], ['sms.textbee.api_key' => 'test', 'sms.textbee.device_id' => '']] as $settings) {
            config($settings);
            $this->assertFalse(app(SmsService::class)->ready());
            $this->assertSame('logged', app(SmsService::class)->sendTo('09171234567', 'Test'));
        }
        Http::assertNothingSent();
    }

    public function test_invalid_or_multiple_recipients_never_send(): void
    {
        Http::fake();
        foreach (['', '123', '09171234567,09181234567', '+12025550123'] as $number) {
            $this->assertSame('failed', app(SmsService::class)->sendTo($number, 'Test'));
        }
        Http::assertNothingSent();
    }

    public function test_sim_slot_zero_and_one_are_preserved_and_bad_slots_never_send(): void
    {
        Http::fake(['*' => Http::response(['data' => ['successCount' => 1, 'failureCount' => 0]])]);
        foreach (['0', '1'] as $slot) {
            config(['sms.textbee.sim_slot_index' => $slot]);
            $this->assertSame('sent', app(SmsService::class)->sendTo('09171234567', 'Test'));
        }
        $requests = Http::recorded();
        $this->assertSame(0, $requests[0][0]['simSlotIndex']);
        $this->assertSame(1, $requests[1][0]['simSlotIndex']);
        foreach (['abc', -1, 8] as $slot) {
            config(['sms.textbee.sim_slot_index' => $slot]);
            $this->assertSame('failed', app(SmsService::class)->sendTo('09171234567', 'Test'));
        }
        Http::assertSentCount(2);
    }

    public function test_http_success_requires_single_recipient_acceptance(): void
    {
        foreach ([[], ['data' => []], ['data' => ['success' => false]],
            ['data' => ['success' => true]], ['data' => ['success' => true, 'smsBatchId' => 'b', 'recipientCount' => 2]],
            ['data' => ['successCount' => 0, 'failureCount' => 1]]] as $body) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake(['*' => Http::response($body)]);
            $this->assertSame('failed', app(SmsService::class)->sendTo('09171234567', 'Test'));
        }
    }

    public function test_auth_errors_and_quota_limits_do_not_retry_or_use_the_paid_provider(): void
    {
        foreach ([400, 401, 403, 429, 500] as $status) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake(['*' => Http::response(['message' => 'Rejected'], $status)]);
            $this->assertSame('failed', app(SmsService::class)->sendTo('09171234567', 'Test'));
            Http::assertSentCount(1);
            Http::assertNotSent(fn ($request) => str_contains($request->url(), 'semaphore'));
        }
    }

    public function test_timeout_does_not_expose_private_data_or_retry(): void
    {
        Log::spy();
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('test-textbee-key PrivatePassword');
        });
        $this->assertSame('failed', app(SmsService::class)->sendTo('09171234567', 'PrivatePassword', true));
        $this->assertSame(1, $attempts);
        Log::shouldHaveReceived('warning')->with('Textbee SMS connection failed.', ['exception' => ConnectionException::class])->once();
    }

    public function test_provider_errors_do_not_expose_private_data(): void
    {
        Log::spy();
        Http::fake(['*' => Http::response(['message' => 'test-textbee-key PrivatePassword'], 400)]);
        $this->assertSame('failed', app(SmsService::class)->sendTo('09171234567', 'PrivatePassword', true));
        Log::shouldHaveReceived('warning')->with('Textbee SMS rejected.', ['http_status' => 400])->once();
    }

    public function test_check_command_reads_device_without_sending_a_message(): void
    {
        Http::fake(['*/devices/test-device' => Http::response(['data' => ['_id' => 'test-device', 'enabled' => true]])]);
        $this->artisan('botika:sms-check')->expectsOutputToContain('No SMS was sent.')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_resident_notification_uses_textbee_and_keeps_in_app_history(): void
    {
        Http::fake(['*' => Http::response(['data' => ['success' => true, 'smsBatchId' => 'batch-1', 'recipientCount' => 1]])]);
        $resident = Resident::create(['name' => 'SMS Test Resident', 'address' => 'Gate, Bulan, Sorsogon',
            'qr_code' => 'BBC-TEST-SMS', 'contact_no' => '09171234567']);
        $notification = app(SmsService::class)->notify($resident, 'BulanBotikaCare SMS test.', null, 'announcement');
        $this->assertDatabaseHas('notifications', ['notification_id' => $notification->notification_id,
            'resident_id' => $resident->resident_id, 'channel' => 'sms', 'status' => 'sent']);
        Http::assertSentCount(1);
        app(SmsService::class)->notifyInApp($resident, 'Your request was submitted.', null, 'submitted');
        Http::assertSentCount(1);
    }

    public function test_check_command_rejects_missing_settings_wrong_or_disabled_device_and_revoked_key(): void
    {
        foreach ([['_id' => 'other', 'enabled' => true], ['_id' => 'test-device', 'enabled' => false],
            ['_id' => 'test-device', 'enabled' => true, 'apiKeyRevoked' => true]] as $device) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake(['*' => Http::response(['data' => $device])]);
            $this->artisan('botika:sms-check')->assertFailed();
        }
        config(['sms.textbee.device_id' => '']);
        Http::fake();
        $this->artisan('botika:sms-check')->expectsOutputToContain('TEXTBEE_DEVICE_ID')->assertFailed();
        Http::assertNothingSent();
    }
}
