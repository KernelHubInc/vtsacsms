<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Assets\Domain\Models\ChargingCurrentType;
use App\Modules\Assets\Domain\Models\ChargingStation;
use App\Modules\Assets\Domain\Models\Connector;
use App\Modules\Assets\Domain\Models\ConnectorStandard;
use App\Modules\Assets\Domain\Models\Evse;
use App\Modules\Assets\Domain\Models\OcppVersion;
use App\Modules\Billing\Application\PrepaidWallet;
use App\Modules\Charging\Application\ChargerCommandStateMachine;
use App\Modules\Charging\Application\CommandOutcomeService;
use App\Modules\Charging\Application\CustomerCharging;
use App\Modules\Charging\Application\Gateway\GatewayCommandClient;
use App\Modules\Charging\Application\Gateway\GatewayCommandResult;
use App\Modules\Charging\Application\OcppEventConsumer;
use App\Modules\Charging\Application\PendingStartRecovery;
use App\Modules\Charging\Application\PrepaidChargingMonitor;
use App\Modules\Charging\Domain\Models\ChargerCommand;
use App\Modules\Charging\Domain\Models\ConnectorStatus;
use App\Modules\Charging\Jobs\DispatchChargerCommand;
use App\Modules\Identity\Domain\ActorType;
use App\Modules\Locations\Domain\Models\Site;
use App\Modules\Organizations\Application\PermissionCatalog;
use App\Modules\Organizations\Domain\Models\Membership;
use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Organizations\Domain\Models\Role;
use App\Modules\Organizations\Domain\Models\RoleAssignment;
use App\Modules\Organizations\Domain\OrganizationType;
use App\Modules\Organizations\Domain\PermissionKey;
use App\Modules\Tariffs\Application\PortalPricing;
use App\Modules\Tariffs\Application\TariffManagementService;
use App\Modules\Tenancy\Application\CurrentTenant;
use App\Modules\Tenancy\Application\Queue\TenantJobEnvelope;
use App\Modules\Tenancy\Application\TenantContext;
use App\Modules\Tenancy\Domain\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require (getenv('PROBE_PLATFORM_PATH') ?: '/app').'/vendor/autoload.php';
$app = require (getenv('PROBE_PLATFORM_PATH') ?: '/app').'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
function ensure(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}
$memory = $app->environment('testing') && config('database.default') === 'sqlite'
    && config('database.connections.sqlite.database') === ':memory:';
ensure($memory || config('features.demo_mode') === true, 'Staging or isolated-memory test only');
if ($memory) {
    Artisan::call('migrate:fresh', ['--force' => true]);
}
ensure(DB::transactionLevel() === 0, 'Unexpected open transaction');
Queue::fake();
Mail::fake();
config(['features.pending_start_status_refresh' => false, 'features.pending_start_recovery' => true,
    'features.ocpp' => true, 'features.remote_charging' => true, 'kyc.required_for_charging' => false,
    'kyc.required_for_wallet' => false, 'kyc.required_for_payment' => false,
    'mobile_charging.maximum_reservation_minor' => 100]);
$initial = CarbonImmutable::now('UTC');
$tenantIds = [];
DB::beginTransaction();
try {
    app(PermissionCatalog::class)->sync();
    foreach (['isolated', 'scheduled', 'late'] as $case) {
        CarbonImmutable::setTestNow($initial);
        Carbon\Carbon::setTestNow($initial);
        $key = strtolower((string) Str::ulid());
        $tenant = Tenant::query()->create(['name' => 'Pending-start probe', 'slug' => 'pending-start-'.$key, 'status' => 'active']);
        $tenantIds[] = (string) $tenant->getKey();
        $actor = User::query()->forceCreate(['name' => 'Pending-start probe', 'email' => 'probe-'.$key.'@example.invalid',
            'password' => bin2hex(random_bytes(24)), 'email_verified_at' => $initial, 'activated_at' => $initial]);
        app(CurrentTenant::class)->run(new TenantContext((string) $tenant->getKey(), ActorType::Human, $actor->public_id,
            (string) Str::ulid()), function () use ($case, $tenant, $actor, $key, $initial): void {
                $membership = Membership::query()->create(['user_id' => $actor->getKey(), 'status' => 'active', 'joined_at' => $initial]);
                $operator = Organization::query()->create(['name' => 'Probe operator', 'code' => 'PROBE-'.$key,
                    'type' => OrganizationType::ChargePointOperator, 'is_active' => true]);
                $site = Site::query()->create(['operator_organization_id' => $operator->getKey(), 'name' => 'Probe site',
                    'code' => 'PROBE-'.$key, 'public_slug' => 'probe-'.$key, 'timezone' => 'Asia/Manila',
                    'lifecycle_status' => 'active', 'is_public' => true, 'is_active' => true]);
                $role = Role::query()->create(['key' => 'probe-recovery', 'name' => 'Probe recovery']);
                foreach ([PermissionKey::ChargingRemoteCommand, PermissionKey::ChargingSessionView] as $permission) {
                    DB::table('role_permissions')->insert(['tenant_id' => (string) $tenant->getKey(), 'role_id' => (string) $role->getKey(), 'permission_key' => $permission->value, 'created_at' => $initial]);
                }
                RoleAssignment::query()->create(['membership_id' => $membership->getKey(), 'role_id' => $role->getKey(), 'scope_type' => 'site', 'scope_id' => $site->getKey()]);
                $protocol = OcppVersion::query()->firstOrCreate(['code' => '1.6J'], ['name' => 'OCPP 1.6J']);
                $station = ChargingStation::query()->create(['site_id' => $site->getKey(), 'ocpp_version_id' => $protocol->getKey(),
                    'name' => 'Probe station', 'charge_point_identity' => 'PROBE-'.$key, 'serial_number' => 'PROBE-'.$key,
                    'qr_identifier' => (string) Str::ulid(),
                    'lifecycle_status' => 'active', 'is_public' => true, 'commissioned_at' => $initial]);
                $evse = Evse::query()->create(['charging_station_id' => $station->getKey(), 'evse_number' => 1, 'lifecycle_status' => 'active']);
                $standard = ConnectorStandard::query()->firstOrCreate(['code' => 'type2'], ['name' => 'Type 2']);
                $current = ChargingCurrentType::query()->firstOrCreate(['code' => 'ac'], ['name' => 'AC']);
                $connector = Connector::query()->create(['evse_id' => $evse->getKey(), 'connector_number' => 1,
                    'connector_standard_id' => $standard->getKey(), 'charging_current_type_id' => $current->getKey(),
                    'qr_identifier' => (string) Str::ulid(), 'maximum_power_w' => 7000, 'lifecycle_status' => 'active']);
                ConnectorStatus::query()->create(['connector_id' => $connector->getKey(), 'status' => 'occupied',
                    'reported_status' => 'preparing', 'observed_at' => $initial, 'stale_after_seconds' => 300]);
                $tariff = app(TariffManagementService::class)->create(['name' => 'Probe PHP1/kWh', 'currency' => 'PHP']);
                app(PortalPricing::class)->publish($tariff, ['mode' => 'energy', 'price' => '1.00', 'time_unit' => 'minute', 'timezone' => 'Asia/Manila',
                    'tax_treatment' => 'inclusive', 'tax_rate_basis_points' => 0, 'connector_id' => (string) $connector->getKey(), 'idle_fee_enabled' => false]);
                $wallet = app(PrepaidWallet::class);
                $wallet->credit($actor->public_id, 'live', (string) Str::ulid(), 100);
                $charging = app(CustomerCharging::class);
                $quote = $charging->prepare($actor->public_id, (string) $connector->getKey(), pricingVersion: 2);
                $session = $charging->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'probe-'.$key);
                $id = (string) $session->getKey();
                ChargerCommand::query()->where('session_id', $id)->firstOrFail()->update(['state' => 'acknowledged',
                    'dispatched_at' => $initial, 'acknowledged_at' => $initial]);
                $charging->cancel($actor->public_id, $id, null);
                CarbonImmutable::setTestNow($initial->addSeconds(181));
                Carbon\Carbon::setTestNow($initial->addSeconds(181));
                $socket = (string) Str::ulid();
                $event = function (string $action, array $data) use ($tenant, $station): void {
                    $result = app(OcppEventConsumer::class)->consume(['event_id' => (string) Str::ulid(),
                        'event_type' => 'gateway.ocpp.'.$action.'.received.v1', 'schema_version' => 1,
                        'tenant_id' => (string) $tenant->getKey(), 'occurred_at' => now('UTC')->toISOString(),
                        'aggregate_type' => 'charging_station', 'aggregate_id' => (string) $station->getKey(),
                        'correlation_id' => (string) Str::ulid(), 'causation_id' => (string) Str::ulid(),
                        'data' => ['charge_point_identity' => $station->charge_point_identity, 'protocol' => 'ocpp1.6',
                            'protocol_timestamp' => now('UTC')->toISOString(), 'clock_skew_detected' => false, ...$data]]);
                    ensure($result->outcome === 'processed', 'Probe event not processed');
                };
                $event('status_notification', ['connector_id' => 1, 'status' => 'Preparing', 'connection_id' => $socket]);
                $monitor = app(PrepaidChargingMonitor::class);
                $recovery = app(PendingStartRecovery::class);
                $data = ['reason' => 'Staging pending-start isolation verification.', 'confirmed' => true];
                $check = $recovery->request($actor, $session, $data);
                ensure($recovery->request($actor, $session, $data)->getKey() === $check->getKey(), 'Duplicate manual check');
                $dispatch = function (ChargerCommand $command, string $status = 'Accepted') use ($tenant, $actor): void {
                    $fake = new class($status) implements GatewayCommandClient
                    {
                        public function __construct(private string $status) {}

                        public function dispatch(ChargerCommand $command): GatewayCommandResult
                        {
                            ensure(($command->payload['connector_id'] ?? null) === 1, 'Whole station command forbidden');
                            ensure(in_array($command->ocpp_action, ['TriggerMessage', 'ChangeAvailability'], true), 'Unexpected wire action');

                            return new GatewayCommandResult('completed', ['status' => $this->status], null);
                        }
                    };
                    $job = new DispatchChargerCommand((string) $command->getKey(), new TenantJobEnvelope(
                        (string) Str::ulid(), 1, (string) $tenant->getKey(), ActorType::Human, $actor->public_id,
                        (string) Str::ulid(), (string) $command->getKey()));
                    $job->handle($fake, app(ChargerCommandStateMachine::class), app(CommandOutcomeService::class));
                };
                $tick = function () use (&$initial): void {
                    $at = CarbonImmutable::now('UTC')->addSecond();
                    CarbonImmutable::setTestNow($at);
                    Carbon\Carbon::setTestNow($at);
                };
                $dispatch($check);
                $tick();
                $event('status_notification', ['connector_id' => 1, 'status' => 'Preparing', 'connection_id' => $socket]);
                $isolation = ChargerCommand::query()->where('session_id', $id)->where('type', 'recover_pending_start')->sole();
                ensure($isolation->payload['type'] === 'Inoperative', 'Wrong isolation type');
                $dispatch($isolation, $case === 'scheduled' ? 'Scheduled' : 'Accepted');
                $monitor->reconcile($id);
                ensure($wallet->summary($actor->public_id, 'live')['reserved_minor'] === 100, 'Acknowledgment released funds');
                $tick();
                if ($case === 'late') {
                    $event('start_transaction', ['connector_id' => 1, 'protocol_transaction_id' => 599,
                        'meter_start_wh' => 1000, 'authorization_status' => 'Accepted', 'connection_id' => $socket]);
                    $monitor->reconcile($id);
                    ensure($session->refresh()->state->value === 'stopping', 'Late start not stopped');
                    ensure(ChargerCommand::query()->where('session_id', $id)->where('type', 'remote_stop')->count() === 1, 'Duplicate late stop');
                    ensure($wallet->summary($actor->public_id, 'live')['reserved_minor'] === 100, 'Late start hold released early');
                } else {
                    $event('status_notification', ['connector_id' => 1, 'status' => 'Unavailable', 'connection_id' => $socket]);
                    $monitor->reconcile($id);
                    $monitor->reconcile($id);
                    if ($case === 'scheduled') {
                        ensure($session->customer()->sole()->settled_at === null, 'Scheduled treated as Accepted');
                        ensure($wallet->summary($actor->public_id, 'live')['reserved_minor'] === 100, 'Scheduled released funds');
                        $at = $isolation->expires_at->addSeconds(61);
                        CarbonImmutable::setTestNow($at);
                        Carbon\Carbon::setTestNow($at);
                        $event('status_notification', ['connector_id' => 1, 'status' => 'Unavailable', 'connection_id' => $socket]);
                        $check = $recovery->request($actor, $session->refresh(), [...$data, 'disconnected_confirmed' => true], restore: true);
                        $dispatch($check);
                        $tick();
                        $event('status_notification', ['connector_id' => 1, 'status' => 'Unavailable', 'connection_id' => $socket]);
                        $dispatch(ChargerCommand::query()->where('session_id', $id)->where('type', 'restore_recovery_connector')->sole());
                        $monitor->reconcile($id);
                        ensure($session->customer()->sole()->settled_at === null, 'Backing out isolation forced settlement');
                        ensure($wallet->summary($actor->public_id, 'live')['reserved_minor'] === 100, 'Back-out released funds before Available');
                        $tick();
                        $event('status_notification', ['connector_id' => 1, 'status' => 'Available', 'connection_id' => $socket]);
                        $monitor->reconcile($id);
                        $recovery->assertNoRecovery((string) $station->getKey(), (string) $connector->getKey());
                        ensure($session->refresh()->state->value === 'cancelled', 'Back-out did not reconcile actual idle');
                        ensure($wallet->summary($actor->public_id, 'live')['available_minor'] === 100, 'Back-out unused funds not released once');
                    } else {
                        ensure($session->refresh()->state->value === 'cancelled', 'Isolation not reconciled');
                        ensure($wallet->summary($actor->public_id, 'live')['available_minor'] === 100, 'Unused hold not released once');
                        ensure($wallet->summary($actor->public_id, 'live')['reserved_minor'] === 0, 'Hold remains after isolation');
                        $check = $recovery->request($actor, $session, [...$data, 'disconnected_confirmed' => true], restore: true);
                        $dispatch($check);
                        $tick();
                        $event('status_notification', ['connector_id' => 1, 'status' => 'Unavailable', 'connection_id' => $socket]);
                        $restore = ChargerCommand::query()->where('session_id', $id)->where('type', 'restore_recovery_connector')->sole();
                        ensure($restore->payload['type'] === 'Operative', 'Wrong return operation');
                        $dispatch($restore);
                        $tick();
                        $event('status_notification', ['connector_id' => 1, 'status' => 'Available', 'connection_id' => $socket]);
                        $recovery->assertNoRecovery((string) $station->getKey(), (string) $connector->getKey());
                        ensure($isolation->recoveryTransitions()->where('to_state', 'restored')->count() === 1, 'Missing durable return confirmation');
                    }
                }

            });
    }
} finally {
    DB::rollBack();
    app(CurrentTenant::class)->clear();
    CarbonImmutable::setTestNow();
    Carbon\Carbon::setTestNow();
}
ensure(! Tenant::query()->whereIn('id', $tenantIds)->exists(), 'Probe records persisted');
echo json_encode(['pending_recovery' => 'verified', 'isolation_release_once' => true, 'scheduled_hold_retained' => true, 'scheduled_backout' => true, 'explicit_restore' => true, 'late_start_stop_once' => true, 'rolled_back' => true]);
