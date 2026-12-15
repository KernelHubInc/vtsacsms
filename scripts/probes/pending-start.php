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
use App\Modules\Charging\Application\PendingStartStatusRefresh;
use App\Modules\Charging\Application\PrepaidChargingMonitor;
use App\Modules\Charging\Domain\Models\ChargerCommand;
use App\Modules\Charging\Domain\Models\ConnectorStatus;
use App\Modules\Charging\Jobs\DispatchChargerCommand;
use App\Modules\Identity\Domain\ActorType;
use App\Modules\Locations\Domain\Models\Site;
use App\Modules\Organizations\Domain\Models\Membership;
use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Organizations\Domain\OrganizationType;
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
config(['features.pending_start_status_refresh' => true, 'kyc.required_for_charging' => false,
    'kyc.required_for_wallet' => false, 'kyc.required_for_payment' => false,
    'mobile_charging.maximum_reservation_minor' => 100]);
$initial = CarbonImmutable::now('UTC');
$tenantIds = [];
DB::beginTransaction();
try {
    foreach (['idle', 'late'] as $case) {
        CarbonImmutable::setTestNow($initial);
        Carbon\Carbon::setTestNow($initial);
        $key = strtolower((string) Str::ulid());
        $tenant = Tenant::query()->create(['name' => 'Pending-start probe', 'slug' => 'pending-start-'.$key, 'status' => 'active']);
        $tenantIds[] = (string) $tenant->getKey();
        $actor = User::query()->forceCreate(['name' => 'Pending-start probe', 'email' => 'probe-'.$key.'@example.invalid',
            'password' => bin2hex(random_bytes(24)), 'email_verified_at' => $initial, 'activated_at' => $initial]);
        app(CurrentTenant::class)->run(new TenantContext((string) $tenant->getKey(), ActorType::Human, $actor->public_id,
            (string) Str::ulid()), function () use ($case, $tenant, $actor, $key, $initial): void {
                Membership::query()->create(['user_id' => $actor->getKey(), 'status' => 'active', 'joined_at' => $initial]);
                $operator = Organization::query()->create(['name' => 'Probe operator', 'code' => 'PROBE-'.$key,
                    'type' => OrganizationType::ChargePointOperator, 'is_active' => true]);
                $site = Site::query()->create(['operator_organization_id' => $operator->getKey(), 'name' => 'Probe site',
                    'code' => 'PROBE-'.$key, 'public_slug' => 'probe-'.$key, 'timezone' => 'Asia/Manila',
                    'lifecycle_status' => 'active', 'is_public' => true, 'is_active' => true]);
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
                $monitor->reconcile($id);
                $monitor->reconcile($id);
                ensure(ChargerCommand::query()->where('session_id', $id)->where('type', 'refresh_status')->count() === 1, 'Duplicate check');
                $check = ChargerCommand::query()->where('session_id', $id)->where('type', 'refresh_status')->firstOrFail();
                ensure(app(PendingStartStatusRefresh::class)->authorizes($check), 'Status check authorization failed');
                $job = new DispatchChargerCommand((string) $check->getKey(), new TenantJobEnvelope(
                    (string) Str::ulid(), 1, (string) $tenant->getKey(), ActorType::Service, null,
                    (string) Str::ulid(), (string) $check->getKey()));
                ensure($job->serviceContextIsAuthorized(), 'Service job denied');
                $fake = new class implements GatewayCommandClient
                {
                    public function dispatch(ChargerCommand $command): GatewayCommandResult
                    {
                        ensure($command->ocpp_action === 'TriggerMessage' && count($command->payload) === 2
                            && ($command->payload['requested_message'] ?? null) === 'StatusNotification'
                            && ($command->payload['connector_id'] ?? null) === 1, 'Unexpected wire request');

                        return new GatewayCommandResult('completed', ['status' => 'Accepted']);
                    }
                };
                $job->handle($fake, app(ChargerCommandStateMachine::class), app(CommandOutcomeService::class));
                ensure($wallet->summary($actor->public_id, 'live')['reserved_minor'] === 100, 'Acknowledgment released funds');
                if ($case === 'idle') {
                    $event('status_notification', ['connector_id' => 1, 'status' => 'Available', 'connection_id' => $socket]);
                    $monitor->reconcile($id);
                    $monitor->reconcile($id);
                    ensure($session->refresh()->state->value === 'cancelled', 'Idle cancellation not reconciled');
                    ensure($wallet->summary($actor->public_id, 'live')['available_minor'] === 100, 'Unused funds not released once');
                    ensure($wallet->summary($actor->public_id, 'live')['reserved_minor'] === 0, 'Hold remains after idle');
                } else {
                    $event('start_transaction', ['connector_id' => 1, 'protocol_transaction_id' => 599,
                        'meter_start_wh' => 1000, 'authorization_status' => 'Accepted']);
                    $monitor->reconcile($id);
                    $monitor->reconcile($id);
                    ensure($session->refresh()->state->value === 'stopping', 'Late start not stopped');
                    ensure(ChargerCommand::query()->where('session_id', $id)->where('type', 'remote_stop')->count() === 1, 'Duplicate late stop');
                    ensure($wallet->summary($actor->public_id, 'live')['reserved_minor'] === 100, 'Late start hold released early');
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
echo json_encode(['pending_start' => 'verified', 'idle_release_once' => true, 'late_start_stop_once' => true, 'rolled_back' => true]);
