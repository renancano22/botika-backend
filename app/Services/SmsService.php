<?php

namespace App\Services;

use App\Jobs\SendSmsNotifications;
use App\Models\Notification;
use App\Models\Resident;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/** Notification System (DFD Process 4.0): SMS through the configured provider. */
class SmsService
{
    /**
     * Sends the SMS and keeps it in the resident's in-app notifications.
     * $type: approved | rejected | dispensed | cancelled | expired | reminder | available |
     *        announcement | closure | hours | distribution
     */
    public function notify(Resident $resident, string $message, ?int $requestId = null, string $type = 'announcement'): Notification
    {
        // Residents registered at the Botika without a cellphone: nothing to send, the message is only logged.
        if (blank($resident->contact_no)) {
            Log::info("[SMS not sent - resident {$resident->qr_code} has no mobile number]: {$message}");
            return Notification::create([
                'resident_id' => $resident->resident_id,
                'request_id' => $requestId,
                'type' => $type,
                'message' => $message,
                'channel' => 'none',
                'status' => 'logged',
                'sent_at' => now(),
            ]);
        }

        if (config('sms.queue_enabled') && $this->ready()) {
            return DB::transaction(function () use ($resident, $message, $requestId, $type) {
                $notification = Notification::create([
                    'resident_id' => $resident->resident_id, 'request_id' => $requestId,
                    'type' => $type, 'message' => $message, 'channel' => 'sms',
                    'status' => 'queued', 'sent_at' => now(),
                    // Snapshot the destination: a profile edit must not redirect an already queued message.
                    'sms_recipient' => $resident->contact_no,
                ]);
                Bus::dispatch(new SendSmsNotifications([$notification->notification_id]));
                return $notification;
            });
        }

        $status = $this->send($resident->contact_no, $message);

        return Notification::create([
            'resident_id' => $resident->resident_id,
            'request_id' => $requestId,
            'type' => $type,
            'message' => $message,
            'channel' => 'sms',
            'status' => $status,
            'sent_at' => now(),
        ]);
    }

    /** Save an announcement in one insert, then send it in batches outside the web request. */
    public function notifyMany(Collection $residents, string $message, string $type): Collection
    {
        if (! config('sms.queue_enabled')) {
            return $residents->map(fn (Resident $resident) => $this->notify($resident, $message, null, $type));
        }
        if ($residents->isEmpty()) return collect();

        return DB::transaction(function () use ($residents, $message, $type) {
            $batch = (string) Str::uuid();
            $ready = $this->ready();
            $created = now();
            $rows = $residents->map(fn (Resident $resident) => [
                'resident_id' => $resident->resident_id, 'request_id' => null, 'type' => $type,
                'message' => $message, 'channel' => filled($resident->contact_no) ? 'sms' : 'none',
                'status' => filled($resident->contact_no) && $ready ? 'queued' : 'logged',
                'sent_at' => $created, 'sms_batch_id' => $batch,
                'sms_recipient' => filled($resident->contact_no) && $ready ? Crypt::encryptString($resident->contact_no) : null,
            ])->all();
            foreach (array_chunk($rows, 500) as $chunk) Notification::insert($chunk);
            $notifications = Notification::where('sms_batch_id', $batch)->get();
            $batchSize = config('sms.provider') === 'textbee' ? 25 : 1;
            $queued = $notifications->where('status', 'queued');
            // Keep shared phone numbers together so an announcement is not sent twice to the same SIM.
            $groups = $batchSize > 1
                ? $queued->groupBy(fn ($n) => $this->normalizeNumber($n->sms_recipient) ?? 'invalid-' . $n->notification_id)
                : $queued->map(fn ($n) => collect([$n]));
            foreach ($groups->chunk($batchSize) as $chunk) {
                $ids = $chunk->flatMap(fn ($group) => $group->pluck('notification_id'))->values()->all();
                Bus::dispatch(new SendSmsNotifications($ids));
            }
            return $notifications;
        });
    }

    /** Only the worker calls this. Row locks prevent duplicate jobs from claiming the same SMS. */
    public function deliverNotifications(array $ids): void
    {
        $notifications = DB::transaction(function () use ($ids) {
            $rows = Notification::whereIn('notification_id', $ids)->where('status', 'queued')
                ->orderBy('notification_id')->lockForUpdate()->get();
            Notification::whereIn('notification_id', $rows->modelKeys())->update(['status' => 'sending']);
            return $rows;
        });

        foreach ($notifications->groupBy('message') as $group) {
            $valid = $group->filter(function (Notification $notification) {
                if ($this->normalizeNumber((string) $notification->sms_recipient) !== null) return true;
                $notification->update(['status' => 'failed', 'sms_recipient' => null]);
                return false;
            });
            if ($valid->isEmpty()) continue;

            if (config('sms.provider') === 'textbee') {
                $numbers = $valid->map(fn ($n) => '+' . $this->normalizeNumber($n->sms_recipient))->unique()->values()->all();
                $status = $this->ready() ? $this->sendTextbee($numbers, $valid->first()->message) : 'failed';
                Notification::whereIn('notification_id', $valid->modelKeys())->update(['status' => $status, 'sms_recipient' => null]);
            } else {
                foreach ($valid as $notification) {
                    $status = $this->send($notification->sms_recipient, $notification->message);
                    $notification->update(['status' => $status === 'logged' ? 'failed' : $status, 'sms_recipient' => null]);
                }
            }
        }
    }

    /**
     * In-app notification only (no SMS, so no SMS credits are used), e.g. "request submitted".
     */
    public function notifyInApp(Resident $resident, string $message, ?int $requestId, string $type): Notification
    {
        return Notification::create([
            'resident_id' => $resident->resident_id,
            'request_id' => $requestId,
            'type' => $type,
            'message' => $message,
            'channel' => 'app',
            'status' => 'sent',
            'sent_at' => now(),
        ]);
    }

    /**
     * Sends an SMS without saving it to the notifications log (used for password reset codes and temporary
     * passwords). $secret: the message contains a password, so it is never written to the log.
     * @return string sent | failed | logged
     */
    public function sendTo(string $number, string $message, bool $secret = false): string
    {
        return $this->send($number, $message, $secret);
    }

    /** Credentials are configured; this does not prove connectivity or delivery. */
    public function ready(): bool
    {
        return match (config('sms.provider')) {
            'textbee' => trim((string) config('sms.textbee.api_key')) !== ''
                && trim((string) config('sms.textbee.device_id')) !== '',
            'semaphore' => trim((string) config('sms.semaphore.api_key')) !== '',
            default => false,
        };
    }

    /** @return string sent | failed | logged */
    protected function send(string $number, string $message, bool $secret = false): string
    {
        if (! $this->ready()) {
            Log::info('SMS not sent: selected provider is not configured.');
            return 'logged';
        }

        $number = $this->normalizeNumber($number);
        if ($number === null) {
            Log::warning('SMS not sent: invalid Philippine mobile number.');
            return 'failed';
        }

        if (config('sms.provider') === 'textbee') {
            return $this->sendTextbee(['+' . $number], $message);
        }

        return $this->sendSemaphore($number, $message);
    }

    private function normalizeNumber(string $number): ?string
    {
        // Accept one Philippine mobile only, never a comma-separated recipient list.
        $number = preg_replace('/[\s()\-]/', '', $number);
        if (preg_match('/^09\d{9}$/', $number)) $number = '63' . substr($number, 1);
        elseif (preg_match('/^9\d{9}$/', $number)) $number = '63' . $number;
        elseif (preg_match('/^\+639\d{9}$/', $number)) $number = substr($number, 1);
        return preg_match('/^639\d{9}$/', $number) ? $number : null;
    }

    private function sendSemaphore(string $number, string $message): string
    {
        try {
            $apiKey = trim((string) config('sms.semaphore.api_key'));
            $payload = ['apikey' => $apiKey, 'number' => $number, 'message' => $message];
            if ($sender = trim((string) config('sms.semaphore.sender_name'))) {
                $payload['sendername'] = $sender;
            }

            $response = Http::asForm()->timeout(10)->post(config('sms.semaphore.url'), $payload);

            $messages = $response->json();
            $accepted = is_array($messages) && array_is_list($messages) && count($messages) === 1
                && is_array($messages[0]) && ! empty($messages[0]['message_id'])
                && in_array(strtolower((string) ($messages[0]['status'] ?? '')), ['queued', 'pending', 'sent'], true);
            // "sent" means accepted by Semaphore; Queued/Pending does not prove handset delivery.
            if ($response->successful() && $accepted) {
                return 'sent';
            }
            // Provider bodies/exceptions can echo credentials, reset codes or medical message content.
            Log::warning('Semaphore SMS rejected.', ['http_status' => $response->status()]);
        } catch (Throwable $e) {
            Log::warning('Semaphore SMS connection failed.', ['exception' => get_class($e)]);
        }

        return 'failed';
    }

    protected function sendTextbee(array $numbers, string $message): string
    {
        $payload = [
            'deviceId' => trim((string) config('sms.textbee.device_id')),
            'recipients' => $numbers,
            'message' => $message,
        ];
        $slot = config('sms.textbee.sim_slot_index');
        if ($slot !== null && $slot !== '') {
            if (filter_var($slot, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 7]]) === false) {
                Log::warning('Textbee SMS not sent: invalid SIM slot configuration.');
                return 'failed';
            }
            $payload['simSlotIndex'] = (int) $slot;
        }

        try {
            $response = Http::withHeaders(['x-api-key' => trim((string) config('sms.textbee.api_key'))])
                ->acceptJson()->asJson()->timeout(10)
                ->post(rtrim((string) config('sms.textbee.url'), '/') . '/send-sms', $payload);
            $data = $response->json('data');
            $accepted = is_array($data) && (
                (($data['success'] ?? null) === true && ! empty($data['smsBatchId'])
                    && ($data['recipientCount'] ?? null) === count($numbers))
                || (($data['successCount'] ?? null) === count($numbers) && ($data['failureCount'] ?? null) === 0
                    && ($data['success'] ?? true) !== false)
            );
            // Existing status "sent" means API acceptance, not confirmed handset delivery.
            if ($response->successful() && $accepted) {
                if (! empty($data['warning'])) {
                    Log::warning('Textbee accepted SMS with a device warning. Check the phone permissions and dashboard.');
                }
                return 'sent';
            }
            // Never log the response body: it can echo the key, password, number or message.
            Log::warning('Textbee SMS rejected.', ['http_status' => $response->status()]);
        } catch (Throwable $e) {
            Log::warning('Textbee SMS connection failed.', ['exception' => get_class($e)]);
        }

        return 'failed';
    }
}
