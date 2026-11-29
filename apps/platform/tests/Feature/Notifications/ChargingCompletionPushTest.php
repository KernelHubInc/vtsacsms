<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Models\User;
use App\Modules\Assets\Domain\Models\ChargingCurrentType;
use App\Modules\Assets\Domain\Models\ConnectorStandard;
use App\Modules\Charging\Domain\Models\ChargingSession;
use App\Modules\Notifications\Application\ChargingCompletionPush;
use App\Modules\Notifications\Application\ChargingSummaryQueue;
use App\Modules\Notifications\Domain\Models\ChargingCompletionDelivery;
use App\Modules\Notifications\Domain\Models\NotificationDevice;
use App\Modules\Tenancy\Domain\Models\Tenant;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TenantSecurityTestCase;

final class ChargingCompletionPushTest extends TenantSecurityTestCase
{
    private string $credentials;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        ConnectorStandard::query()->create(['code' => 'type2', 'name' => 'Type 2']);
        ChargingCurrentType::query()->create(['code' => 'ac', 'name' => 'AC']);
        $this->credentials = tempnam(sys_get_temp_dir(), 'completion-test-');
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        file_put_contents($this->credentials, json_encode(['type' => 'service_account', 'project_id' => 'test-project',
            'client_email' => 'test@example.test', 'private_key' => $pem], JSON_THROW_ON_ERROR));
        config(['notice_push.enabled' => true, 'notice_push.charging_completion_enabled' => true,
            'notice_push.project_id' => 'test-project', 'notice_push.credentials' => $this->credentials]);
        Http::preventStrayRequests();
        $this->responses();
    }

    protected function tearDown(): void
    {
        unlink($this->credentials);
        parent::tearDown();
    }

    #[DataProvider('voices')]
    public function test_settlement_queues_only_its_owner_and_tenant_once(string $voice, string $platform): void
    {
        $tenant = $this->createTenant('completion');
        [$user, $device] = $this->device($tenant, $voice, $platform);
        $this->device($tenant, 'en');
        $other = $this->createTenant('other');
        $this->device($other, 'en');
        $sessionId = $this->summary($tenant, $user);
        self::assertSame(1, ChargingCompletionDelivery::query()->count());
        $push = app(ChargingCompletionPush::class);
        self::assertSame(1, $push->deliver((string) $tenant->id));
        self::assertSame(0, $push->deliver((string) $tenant->id));
        self::assertSame(0, $push->deliver((string) $other->id));
        Http::assertSent(function (Request $request) use ($sessionId, $voice, $platform, $device): bool {
            if (! str_contains($request->url(), 'messages:send')) {
                return false;
            }
            $message = $request['message'];
            $this->assertSame($device->installation_ciphertext, $message['fid']);
            $this->assertSame(['session_id' => $sessionId, 'type' => 'charging_completed', 'voice' => $voice], $message['data']);
            $this->assertSame($voice === 'tl' ? 'Tapos na ang iyong pag-charge.' : 'Your charging session is complete.', $message['notification']['body']);
            if ($platform === 'ios') {
                $this->assertSame($voice === 'off' ? 'default' : 'charging_complete_'.$voice.'.wav', $message['apns']['payload']['aps']['sound']);
            } else {
                $this->assertSame('charging_completion_'.$voice.'_v1', $message['android']['notification']['channel_id']);
            }

            return true;
        });
        $this->assertDatabaseHas('charging_completion_deliveries', ['status' => 'accepted', 'attempts' => 1]);
    }

    /** @return list<array{string, string}> */
    public static function voices(): array
    {
        return [['en', 'android'], ['tl', 'android'], ['off', 'android'], ['en', 'ios'], ['tl', 'ios'], ['off', 'ios']];
    }

    public function test_disabled_feature_and_legacy_clients_do_not_queue_historical_alerts(): void
    {
        $tenant = $this->createTenant('disabled');
        [$user, $device] = $this->device($tenant, 'en');
        $device->update(['completion_voice' => null]);
        $this->summary($tenant, $user);
        self::assertSame(0, ChargingCompletionDelivery::query()->count());
        $device->update(['completion_voice' => 'en']);
        config(['notice_push.charging_completion_enabled' => false]);
        $this->summary($tenant, $user);
        self::assertSame(0, app(ChargingCompletionPush::class)->deliver((string) $tenant->id));
        Http::assertNothingSent();
    }

    public function test_revocation_expiry_and_device_reassignment_cancel_delivery(): void
    {
        $tenant = $this->createTenant('revoked');
        [$user, $device] = $this->device($tenant, 'en');
        $this->summary($tenant, $user);
        $device->update(['installation_hash' => hash('sha256', 'other-device')]);
        self::assertSame(0, app(ChargingCompletionPush::class)->deliver((string) $tenant->id));
        $this->assertDatabaseHas('charging_completion_deliveries', ['status' => 'cancelled']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'messages:send'));
    }

    public function test_explicit_retry_is_bounded_and_unknown_outcome_is_not_replayed(): void
    {
        $this->responses(503);
        $tenant = $this->createTenant('retry');
        [$user] = $this->device($tenant, 'en');
        $this->summary($tenant, $user);
        for ($i = 0; $i < 5; $i++) {
            app(ChargingCompletionPush::class)->deliver((string) $tenant->id);
            $this->travel(61)->seconds();
        }
        $this->assertDatabaseHas('charging_completion_deliveries', ['status' => 'failed', 'attempts' => 4]);
        $this->responses(timeout: true);
        $this->summary($tenant, $user);
        app(ChargingCompletionPush::class)->deliver((string) $tenant->id);
        $this->assertDatabaseHas('charging_completion_deliveries', ['status' => 'unknown', 'attempts' => 1]);
        self::assertSame(0, app(ChargingCompletionPush::class)->deliver((string) $tenant->id));
    }

    private function responses(int $status = 200, bool $timeout = false): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'test-access']),
            'fcm.googleapis.com/*' => $timeout ? Http::failedConnection() : Http::response(['name' => 'test-message'], $status)]);
    }

    public function test_retention_runs_for_inactive_tenants_with_sending_disabled(): void
    {
        $tenant = $this->createTenant('retention');
        [$user] = $this->device($tenant, 'en');
        $this->summary($tenant, $user);
        ChargingCompletionDelivery::query()->where('tenant_id', $tenant->id)->update(['created_at' => now()->subDays(91)]);
        $this->summary($tenant, $user);
        $tenant->update(['status' => 'suspended']);
        config(['notice_push.enabled' => false, 'notice_push.charging_completion_enabled' => false]);
        self::assertSame(0, Artisan::call('notifications:send-driver-notices'));
        self::assertSame(1, ChargingCompletionDelivery::query()->where('tenant_id', $tenant->id)->count());
        Http::assertNothingSent();
    }

    /** @return array{User, NotificationDevice} */
    private function device(Tenant $tenant, string $voice, string $platform = 'android'): array
    {
        $user = $this->createUser();
        $this->withinTenant($tenant, $user, fn () => $this->createMembership($tenant, $user));
        $token = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password',
            'tenant_id' => $tenant->id, 'device_name' => 'Completion test'])->assertOk()->json('data.token');
        $this->withToken($token)->putJson('/api/v1/mobile/notification-device', ['platform' => $platform,
            'installation_id' => str_repeat('f', 15).$user->id, 'completion_voice' => $voice])->assertNoContent();

        return [$user, NotificationDevice::query()->where('user_id', $user->id)->sole()];
    }

    private function summary(Tenant $tenant, User $user): string
    {
        return $this->withinTenant($tenant, $user, function () use ($user): string {
            $session = ChargingSession::factory()->create();
            app(ChargingSummaryQueue::class)->record((string) $session->id, $user->public_id, ['amount_minor' => 100]);
            app(ChargingSummaryQueue::class)->record((string) $session->id, $user->public_id, ['amount_minor' => 100]);

            return (string) $session->id;
        });
    }
}
