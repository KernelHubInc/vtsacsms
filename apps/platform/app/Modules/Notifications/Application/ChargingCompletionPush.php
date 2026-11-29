<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application;

use App\Modules\Identity\Application\PushRecipientQuery;
use App\Modules\Notifications\Domain\Models\ChargingCompletionDelivery;
use App\Modules\Notifications\Domain\Models\NotificationDevice;

final readonly class ChargingCompletionPush
{
    public function __construct(private PushRecipientQuery $recipients, private FirebaseNoticeSender $sender) {}

    public function record(string $tenantId, string $sessionId, string $subjectId): void
    {
        if (! config('notice_push.charging_completion_enabled')) {
            return;
        }
        foreach (NotificationDevice::query()->where('tenant_id', $tenantId)->whereIn('platform', ['android', 'ios'])
            ->whereIn('auth_token_id', $this->recipients->tokenIdsForSubject($tenantId, $subjectId))
            ->whereNotNull('completion_voice')->lazyById(100) as $device) {
            ChargingCompletionDelivery::query()->firstOrCreate([
                'tenant_id' => $tenantId, 'session_id' => $sessionId, 'installation_hash' => $device->installation_hash,
            ], ['subject_id' => $subjectId, 'device_id' => $device->getKey(),
                'available_at' => now(), 'expires_at' => now()->addMinutes(15)]);
        }
    }

    public function deliver(string $tenantId, int $limit = 50): int
    {
        if (! config('notice_push.enabled') || ! config('notice_push.charging_completion_enabled')) {
            return 0;
        }
        $this->sender->authenticate();
        ChargingCompletionDelivery::query()->where('tenant_id', $tenantId)->where('status', 'sending')
            ->where('attempted_at', '<', now()->subMinutes(5))->update(['status' => 'unknown', 'error_code' => 'worker_interrupted']);
        $count = 0;
        foreach (ChargingCompletionDelivery::query()->where('tenant_id', $tenantId)->where('status', 'pending')
            ->where('available_at', '<=', now())->orderBy('available_at')->limit($limit)->get() as $delivery) {
            if (ChargingCompletionDelivery::query()->where('tenant_id', $tenantId)->whereKey($delivery->getKey())
                ->where('status', 'pending')->update(['status' => 'sending', 'attempted_at' => now(),
                    'attempts' => (int) $delivery->attempts + 1]) !== 1) {
                continue;
            }
            $delivery->refresh();
            $device = NotificationDevice::query()->where('tenant_id', $tenantId)->whereKey($delivery->device_id)
                ->where('installation_hash', $delivery->installation_hash)->first();
            if ($delivery->expires_at->isPast() || $device === null || $device->completion_voice === null
                || ! $this->recipients->ownsSubject($tenantId, (string) $device->auth_token_id, (string) $delivery->subject_id)) {
                $delivery->update(['status' => 'cancelled', 'error_code' => 'expired_or_recipient_inactive']);

                continue;
            }
            $result = $this->sender->send((string) $device->installation_ciphertext, (string) $delivery->session_id, [
                'title' => 'Charging complete',
                'message' => $device->completion_voice === 'tl' ? 'Tapos na ang iyong pag-charge.' : 'Your charging session is complete.',
                'category' => 'charging', 'ttl' => max(1, (int) now()->diffInSeconds($delivery->expires_at)),
                'session_id' => (string) $delivery->session_id, 'voice' => (string) $device->completion_voice,
            ], (string) $device->platform);
            $status = $result['status'] === 'pending' && (int) $delivery->attempts >= 4 ? 'failed' : $result['status'];
            $delivery->update(['status' => $status, 'error_code' => $result['error'],
                'available_at' => now()->addSeconds($result['delay']), 'accepted_at' => $status === 'accepted' ? now() : null]);
            if ($status === 'invalid') {
                $device->delete();
            }
            $count++;
        }

        return $count;
    }

    public function prune(string $tenantId): void
    {
        $ids = ChargingCompletionDelivery::query()->where('tenant_id', $tenantId)
            ->where('created_at', '<', now()->subDays(90))->orderBy('created_at')->limit(500)->pluck('id');
        if ($ids->isNotEmpty()) {
            ChargingCompletionDelivery::query()->where('tenant_id', $tenantId)->whereIn('id', $ids)->delete();
        }
    }
}
