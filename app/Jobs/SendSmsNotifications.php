<?php

namespace App\Jobs;

use App\Models\Notification;
use App\Services\SmsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendSmsNotifications implements ShouldQueue
{
    use Queueable;

    // An ambiguous timeout must not send the same SMS again.
    public int $tries = 1;
    public int $timeout = 20;
    public bool $failOnTimeout = true;

    /** Job payloads contain IDs only, never a password, phone number or medical message. */
    public function __construct(public array $notificationIds)
    {
        $this->onConnection('database')->onQueue('sms')->beforeCommit();
    }

    public function handle(SmsService $sms): void
    {
        $sms->deliverNotifications($this->notificationIds);
    }

    public function failed(?Throwable $exception): void
    {
        Notification::whereIn('notification_id', $this->notificationIds)
            ->whereIn('status', ['queued', 'sending'])->update(['status' => 'failed', 'sms_recipient' => null]);
        Log::warning('Background SMS job failed.', ['exception' => $exception ? get_class($exception) : null]);
    }
}
