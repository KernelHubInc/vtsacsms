<?php

declare(strict_types=1);

namespace Tests\Feature\Charging;

use App\Filament\Operator\Resources\ChargingSessions\Pages\ListChargingSessions;
use App\Models\User;
use App\Modules\Assets\Application\DriverVehicles;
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
use App\Modules\Charging\Application\ManualSessionReviewService;
use App\Modules\Charging\Application\MeterValueService;
use App\Modules\Charging\Application\OcppEventConsumer;
use App\Modules\Charging\Application\PendingStartRecovery;
use App\Modules\Charging\Application\PendingStartStatusRefresh;
use App\Modules\Charging\Application\PrepaidChargingMonitor;
use App\Modules\Charging\Application\StationRecovery;
use App\Modules\Charging\Domain\ChargerCommandType;
use App\Modules\Charging\Domain\Models\AuthorizationToken;
use App\Modules\Charging\Domain\Models\ChargerCommand;
use App\Modules\Charging\Domain\Models\ChargingBudgetSetting;
use App\Modules\Charging\Domain\Models\ChargingQuote;
use App\Modules\Charging\Domain\Models\ChargingSession;
use App\Modules\Charging\Domain\Models\ConnectorStatus;
use App\Modules\Charging\Domain\Models\CustomerChargingSession;
use App\Modules\Charging\Domain\Models\InboundOcppEvent;
use App\Modules\Charging\Domain\Models\StationConnection;
use App\Modules\Charging\Jobs\DispatchChargerCommand;
use App\Modules\Identity\Domain\ActorType;
use App\Modules\Locations\Domain\Models\Site;
use App\Modules\Notifications\Application\ChargingReceiptPdf;
use App\Modules\Notifications\Application\ChargingSummaryDelivery;
use App\Modules\Notifications\Application\ChargingSummaryQueue;
use App\Modules\Notifications\Domain\Models\ChargingEmailDelivery;
use App\Modules\Notifications\Mail\ChargingSummaryMail;
use App\Modules\Organizations\Application\ChargingAccounts;
use App\Modules\Organizations\Domain\ChargingAccountRole;
use App\Modules\Organizations\Domain\Models\Membership;
use App\Modules\Organizations\Domain\PermissionKey;
use App\Modules\Organizations\Domain\ResourceScope;
use App\Modules\Organizations\Domain\ScopeType;
use App\Modules\Tariffs\Application\PortalPricing;
use App\Modules\Tariffs\Application\TariffManagementService;
use App\Modules\Tariffs\Domain\Models\PlatformFeePolicy;
use App\Modules\Tenancy\Application\CurrentTenant;
use App\Modules\Tenancy\Application\Queue\TenantJobEnvelope;
use Carbon\CarbonImmutable;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\TenantSecurityTestCase;

final class CustomerChargingTest extends TenantSecurityTestCase
{
    public function test_pending_recovery_admin_and_operator_actions_require_confirmation_and_hide_invalid_remote_stop(): void
    {
        $this->pendingRecoveryFixture(function (User $actor, Connector $connector, ChargingSession $session): void {
            $this->actingAs($actor);
            foreach (['admin', 'operator'] as $panel) {
                Filament::setCurrentPanel(Filament::getPanel($panel));
                Livewire::test(ListChargingSessions::class)
                    ->assertTableActionVisible('recoverPendingStart', $session)
                    ->assertTableActionHidden('remoteStop', $session)
                    ->assertTableActionHidden('restoreRecoveryConnector', $session)
                    ->callTableAction('recoverPendingStart', $session, data: ['reason' => 'Recover pending session safely.', 'confirmed' => false])
                    ->assertHasTableActionErrors(['confirmed']);
            }
            self::assertSame(0, ChargerCommand::query()->where('reason_code', PendingStartRecovery::CHECK_REASON)->count());
            DB::table('role_permissions')->where('permission_key', PermissionKey::ChargingRemoteCommand->value)->delete();
            Livewire::test(ListChargingSessions::class)->assertTableActionHidden('recoverPendingStart', $session);
            $this->expectException(HttpException::class);
            app(PendingStartRecovery::class)->request($actor, $session, ['reason' => 'Attempt without authorization.', 'confirmed' => true]);
        });
    }

    public function test_pending_recovery_denies_foreign_tenant_context_and_missing_confirmation(): void
    {
        $foreign = $this->createTenant('foreign-recovery-context');
        $this->pendingRecoveryFixture(function (User $actor, Connector $connector, ChargingSession $session) use ($foreign): void {
            $recovery = app(PendingStartRecovery::class);
            try {
                $recovery->request($actor, $session, ['reason' => 'Recovery without explicit confirmation.']);
                self::fail('Confirmation is required.');
            } catch (ValidationException $exception) {
                self::assertArrayHasKey('confirmed', $exception->errors());
            }
            $context = app(CurrentTenant::class)->get();
            app(CurrentTenant::class)->clear();
            try {
                $this->withinTenant($foreign, $actor, function () use ($actor, $session, $recovery): void {
                    self::assertFalse($recovery->canOperate($actor, $session));
                    $this->expectException(HttpException::class);
                    $recovery->request($actor, $session, ['reason' => 'Attempt across tenant boundary.', 'confirmed' => true]);
                });
            } finally {
                app(CurrentTenant::class)->establish($context);
            }
        });
    }

    public function test_operator_pending_recovery_releases_only_confirmed_isolation_and_requires_explicit_restore(): void
    {
        $this->pendingRecoveryFixture(function (User $actor, Connector $connector, ChargingSession $session, string $tenant, string $socket): void {
            $recovery = app(PendingStartRecovery::class);
            $data = ['reason' => 'Recover a stuck pending start without unplugging.', 'confirmed' => true];
            $check = $recovery->request($actor, $session, $data);
            self::assertSame($check->id, $recovery->request($actor, $session, $data)->id);
            self::assertSame(0, AuthorizationToken::query()->whereNull('revoked_at')->count());
            $this->dispatchRecovery($check);
            self::assertSame(0, ChargerCommand::query()->where('type', 'recover_pending_start')->count());
            $this->travel(1)->seconds();
            $this->event($tenant, $connector, 'status_notification', ['connector_id' => 1, 'status' => 'Preparing', 'connection_id' => $socket]);
            $isolation = ChargerCommand::query()->where('type', 'recover_pending_start')->sole();
            self::assertSame(['connector_id' => 1, 'type' => 'Inoperative'], $isolation->payload);
            $this->dispatchRecovery($isolation);
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
            self::assertNull($session->customer()->sole()->settled_at, 'Accepted alone must never release the hold.');
            $this->travel(1)->seconds();
            $this->event($tenant, $connector, 'status_notification', ['connector_id' => 1, 'status' => 'Unavailable', 'connection_id' => $socket]);
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
            self::assertSame('cancelled', $session->refresh()->state->value);
            self::assertNotNull($session->customer()->sole()->settled_at);
            self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['available_minor']);
            self::assertSame(0, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
            $this->assertDatabaseCount('charge_detail_records', 0);
            $this->assertDatabaseCount('charging_email_deliveries', 0);
            try {
                $recovery->assertNoRecovery($session->charging_station_id, $session->connector_id);
                self::fail('Isolation must fence new starts until an explicit confirmed return.');
            } catch (ValidationException $exception) {
                self::assertArrayHasKey('reason', $exception->errors());
            }
            $controls = app(StationRecovery::class);
            $idle = ['reason' => 'Release the cable after confirmed stopped isolation.', 'idle_confirmed' => true, 'connector_id' => (string) $connector->getKey()];
            try {
                $controls->request($actor, $session->charging_station_id, ChargerCommandType::RestartCharger, $idle, 'no-reset-during-isolation');
                self::fail('Restart must not bypass an unresolved isolation fence.');
            } catch (ValidationException $exception) {
                self::assertArrayHasKey('reason', $exception->errors());
            }
            $unlock = $controls->request($actor, $session->charging_station_id, ChargerCommandType::UnlockConnector, $idle, 'explicit-idle-unlock');
            $this->dispatchRecovery($unlock, 'Unlocked');
            try {
                $recovery->request($actor, $session, $data, restore: true);
                self::fail('Returning a potentially plugged-in EV must require separate physical confirmation.');
            } catch (ValidationException $exception) {
                self::assertArrayHasKey('disconnected_confirmed', $exception->errors());
            }
            $restoreCheck = $recovery->request($actor, $session, [...$data, 'disconnected_confirmed' => true], restore: true);
            $this->dispatchRecovery($restoreCheck);
            $this->travel(1)->seconds();
            $this->event($tenant, $connector, 'status_notification', ['connector_id' => 1, 'status' => 'Unavailable', 'connection_id' => $socket]);
            $restore = ChargerCommand::query()->where('type', 'restore_recovery_connector')->sole();
            self::assertSame(['connector_id' => 1, 'type' => 'Operative'], $restore->payload);
            $this->dispatchRecovery($restore);
            $this->travel(1)->seconds();
            $this->event($tenant, $connector, 'status_notification', ['connector_id' => 1, 'status' => 'Preparing', 'connection_id' => $socket]);
            self::assertSame(0, $isolation->recoveryTransitions()->where('to_state', 'restored')->count(), 'Preparing must not clear the recovery fence.');
            $this->travel(1)->seconds();
            $this->event($tenant, $connector, 'status_notification', ['connector_id' => 1, 'status' => 'Available', 'connection_id' => $socket]);
            $recovery->assertNoRecovery($session->charging_station_id, $session->connector_id);
            $recovery->advance($session);
            self::assertSame(1, $isolation->recoveryTransitions()->where('to_state', 'restored')->count());
            self::assertSame(1, ChargerCommand::query()->where('type', 'remote_start')->count());
            self::assertSame(0, ChargerCommand::query()->whereIn('type', ['remote_stop', 'restart_charger'])->count());
            self::assertSame(1, ChargerCommand::query()->where('type', 'unlock_connector')->count(), 'Only the explicitly requested idle unlock is sent.');
        });
    }

    #[DataProvider('pendingRecoveryFailures')]
    public function test_operator_pending_recovery_keeps_funds_for_uncertain_or_unsafe_evidence(string $case): void
    {
        $this->pendingRecoveryFixture(function (User $actor, Connector $connector, ChargingSession $session, string $tenant, string $socket) use ($case): void {
            $recovery = app(PendingStartRecovery::class);
            $check = $recovery->request($actor, $session, ['reason' => 'Test guarded pending-start recovery.', 'confirmed' => true]);
            $this->dispatchRecovery($check);
            $this->travel(1)->seconds();
            $this->event($tenant, $connector, 'status_notification', ['connector_id' => 1, 'status' => 'Preparing', 'connection_id' => $socket]);
            $isolation = ChargerCommand::query()->where('type', 'recover_pending_start')->sole();
            if ($case === 'revoked role') {
                DB::table('role_permissions')->where('permission_key', PermissionKey::ChargingRemoteCommand->value)->delete();
            } elseif ($case === 'disabled account') {
                $actor->update(['disabled_at' => now('UTC')]);
            } elseif ($case === 'remote disabled') {
                config(['features.remote_charging' => false]);
            } elseif ($case === 'ocpp disabled') {
                config(['features.ocpp' => false]);
            } elseif ($case === 'changed socket') {
                StationConnection::query()->update(['connection_id' => (string) Str::ulid()]);
            } elseif ($case === 'connector zero') {
                $isolation->update(['payload' => ['connector_id' => 0, 'type' => 'Inoperative']]);
            } elseif ($case === 'late start') {
                $this->event($tenant, $connector, 'start_transaction', ['connector_id' => 1, 'protocol_transaction_id' => 998, 'meter_start_wh' => 1000, 'authorization_status' => 'Accepted', 'connection_id' => $socket]);
            }
            $blocked = in_array($case, ['revoked role', 'disabled account', 'remote disabled', 'ocpp disabled', 'changed socket', 'connector zero', 'late start'], true);
            $this->dispatchRecovery($isolation, $case === 'scheduled' ? 'Scheduled' : ($case === 'rejected' ? 'Rejected' : 'Accepted'), $blocked, $case === 'timeout');
            $this->travel(1)->seconds();
            if (! in_array($case, ['changed socket', 'remote disabled', 'ocpp disabled'], true)) {
                $this->event($tenant, $connector, 'status_notification', ['connector_id' => 1,
                    'status' => $case === 'still preparing' ? 'Preparing' : 'Unavailable', 'connection_id' => $socket]);
            }
            if ($case === 'stale status') {
                $this->travel(301)->seconds();
                $this->event($tenant, $connector, 'heartbeat', ['connection_id' => $socket]);
            }
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
            self::assertNull($session->customer()->sole()->settled_at);
            self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
            if ($case === 'late start') {
                self::assertSame(1, ChargerCommand::query()->where('type', 'remote_stop')->count(), 'A late transaction must use the existing stop path.');
            }
            if (in_array($case, ['scheduled', 'timeout'], true)) {
                try {
                    $recovery->request($actor, $session, ['reason' => 'Back out before the recovery deadline.',
                        'confirmed' => true, 'disconnected_confirmed' => true], restore: true);
                    self::fail('The in-flight isolation deadline buffer must elapse before a back-out.');
                } catch (ValidationException $exception) {
                    self::assertArrayHasKey('reason', $exception->errors());
                }
                $this->travelTo($isolation->expires_at->addSeconds(61));
                $this->event($tenant, $connector, 'status_notification', ['connector_id' => 1, 'status' => 'Unavailable', 'connection_id' => $socket]);
                $check = $recovery->request($actor, $session->refresh(), ['reason' => 'Back out isolation after confirmed EV disconnection.',
                    'confirmed' => true, 'disconnected_confirmed' => true], restore: true);
                $this->dispatchRecovery($check);
                $this->travel(1)->seconds();
                $this->event($tenant, $connector, 'status_notification', ['connector_id' => 1, 'status' => 'Unavailable', 'connection_id' => $socket]);
                $this->dispatchRecovery(ChargerCommand::query()->where('type', 'restore_recovery_connector')->sole());
                app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
                self::assertNull($session->customer()->sole()->settled_at, 'Returning to service alone must not settle an uncertain start.');
                self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
                $this->travel(1)->seconds();
                $this->event($tenant, $connector, 'status_notification', ['connector_id' => 1, 'status' => 'Available', 'connection_id' => $socket]);
                app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
                $recovery->assertNoRecovery($session->charging_station_id, $session->connector_id);
                self::assertSame('cancelled', $session->refresh()->state->value);
                self::assertSame(0, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
                self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['available_minor']);
            }
        });
    }

    /** @return array<string,array{string}> */
    public static function pendingRecoveryFailures(): array
    {
        return array_combine($cases = ['scheduled', 'rejected', 'timeout', 'still preparing', 'stale status', 'revoked role', 'disabled account', 'remote disabled', 'ocpp disabled', 'changed socket', 'connector zero', 'late start'], array_map(fn (string $case): array => [$case], $cases));
    }

    private function dispatchRecovery(ChargerCommand $command, string $response = 'Accepted', bool $blocked = false, bool $timeout = false): void
    {
        $gateway = $this->createMock(GatewayCommandClient::class);
        $gateway->expects($blocked ? self::never() : self::once())->method('dispatch')
            ->willReturn(new GatewayCommandResult($timeout ? 'timed_out' : 'completed', ['status' => $response], null));
        $context = app(CurrentTenant::class)->get();
        $job = new DispatchChargerCommand($command->id, new TenantJobEnvelope(jobId: (string) Str::ulid(), schemaVersion: 1,
            tenantId: $context->tenantId, actorType: $context->actorType, actorId: $context->actorId,
            correlationId: $context->correlationId, causationId: $command->id));
        $job->handle($gateway, app(ChargerCommandStateMachine::class), app(CommandOutcomeService::class));
        $job->handle($gateway, app(ChargerCommandStateMachine::class), app(CommandOutcomeService::class));
        self::assertTrue($command->refresh()->state->isTerminal());
    }

    private function pendingRecoveryFixture(\Closure $operation): void
    {
        config(['features.pending_start_recovery' => true, 'features.remote_charging' => true, 'features.ocpp' => true]);
        $actor = $this->createUser();
        $tenant = $this->createTenant('pending-recovery');
        $this->withinTenant($tenant, $actor, function () use ($actor, $tenant, $operation): void {
            $connector = $this->fixture($actor);
            $role = $this->createRole($tenant, 'recovery', [PermissionKey::ChargingRemoteCommand, PermissionKey::ChargingSessionView, PermissionKey::AssetView,
                PermissionKey::ChargingConnectorUnlock, PermissionKey::ChargingStationRestart]);
            $this->assignDirectly($tenant, Membership::query()->where('user_id', $actor->id)->sole(), $role, new ResourceScope(ScopeType::Site, $connector->evse->station->site_id));
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'pending-recovery-start');
            ChargerCommand::query()->where('session_id', $session->id)->sole()->update(['state' => 'acknowledged', 'dispatched_at' => now('UTC')]);
            $this->travel(181)->seconds();
            $socket = (string) Str::ulid();
            $this->event((string) $tenant->id, $connector, 'status_notification', ['connector_id' => 1, 'status' => 'Preparing', 'connection_id' => $socket]);
            $operation($actor, $connector, $session->refresh(), (string) $tenant->id, $socket);
        });
    }

    #[DataProvider('suspendedSettlementCases')]
    public function test_confirmed_stop_after_ev_suspension_settles_once_and_queues_one_receipt(string $case, bool $settles): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp']);
        $actor = $this->createUser();
        $tenant = $this->createTenant('suspended-settlement');
        $this->withinTenant($tenant, $actor, function () use ($actor, $tenant, $case, $settles): void {
            $connector = $this->fixture($actor, timePricing: true);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'suspended-settlement-start');
            $id = (string) $session->getKey();
            $start = CarbonImmutable::now('UTC');
            $tenantId = (string) $tenant->getKey();
            $this->event($tenantId, $connector, 'start_transaction', ['connector_id' => 1, 'protocol_transaction_id' => 101, 'meter_start_wh' => 1000, 'authorization_status' => 'Accepted']);
            $this->event($tenantId, $connector, 'status_notification', ['connector_id' => 1, 'status' => 'Charging']);
            foreach ([0, 15, 30, 45] as $seconds) {
                $this->travelTo($start->addSeconds($seconds));
                $this->event($tenantId, $connector, 'meter_values', ['connector_id' => 1, 'protocol_transaction_id' => 101, 'samples' => [
                    ['timestamp' => now('UTC')->toISOString(), 'measurand' => 'Power.Active.Import', 'unit' => 'W', 'value' => 6500],
                    ['timestamp' => now('UTC')->toISOString(), 'measurand' => 'Energy.Active.Import.Register', 'unit' => 'Wh', 'value' => 1000 + $seconds],
                ]]);
            }
            $delayed = $case !== 'new stop' && $case !== 'no stop';
            $this->travelTo($start->addSeconds(50));
            if (! $delayed) {
                $this->event($tenantId, $connector, 'status_notification', ['connector_id' => 1, 'status' => 'SuspendedEV']);
            }
            $this->travelTo($start->addSeconds(200));
            if ($case !== 'no stop') {
                $this->event($tenantId, $connector, 'stop_transaction', ['protocol_transaction_id' => 101, 'meter_stop_wh' => 1081, 'reason' => 'Remote', 'samples' => []]);
            }
            if ($delayed) {
                self::assertSame('review_required', $session->refresh()->state->value);
                InboundOcppEvent::query()->create([
                    'event_id' => (string) Str::ulid(), 'event_type' => 'gateway.ocpp.status_notification.received.v1',
                    'schema_version' => 1, 'aggregate_id' => $session->charging_station_id,
                    'correlation_id' => (string) Str::ulid(), 'occurred_at' => $start->addSeconds(50),
                    'received_at' => now(), 'outcome' => 'processed',
                    'payload' => ['data' => ['connector_id' => 1, 'status' => 'SuspendedEV']],
                ]);
                if ($case === 'manual review') {
                    app(ManualSessionReviewService::class)->open($session, 'customer_dispute');
                } elseif ($case === 'invalid meter') {
                    $session->forceFill(['anomaly_flags' => ['meter_reset']])->save();
                }
            }
            app(PrepaidChargingMonitor::class)->reconcile($id);
            app(PrepaidChargingMonitor::class)->reconcile($id);
            $wallet = app(PrepaidWallet::class)->summary($actor->public_id, 'live');
            if (! $settles) {
                self::assertNull($session->customer()->sole()->settled_at);
                self::assertSame(100, $wallet['reserved_minor']);
                $this->assertDatabaseCount('charging_email_deliveries', 0);

                return;
            }
            self::assertSame('completed', $session->refresh()->state->value);
            self::assertSame(75, $session->final_cost_minor);
            self::assertTrue($session->energy_flow_evidence_complete);
            self::assertSame('captured', $session->customer()->sole()->payment_state);
            self::assertSame(25, $wallet['available_minor']);
            self::assertSame(0, $wallet['reserved_minor']);
            $this->assertDatabaseCount('charge_detail_records', 1);
            $this->assertDatabaseCount('charging_email_deliveries', 1);
            app(ChargingSummaryDelivery::class)->deliverDue();
            app(ChargingSummaryDelivery::class)->deliverDue();
            Mail::assertSentCount(1);
            Mail::assertSent(ChargingSummaryMail::class, fn (ChargingSummaryMail $mail): bool => $mail->summary['amount_minor'] === 75 && count($mail->attachments()) === 1);
        });
    }

    /** @return array<string, array{string, bool}> */
    public static function suspendedSettlementCases(): array
    {
        return [
            'new stopped transaction' => ['new stop', true],
            'existing automatic time review' => ['old review', true],
            'human review remains pending' => ['manual review', false],
            'invalid meter remains pending' => ['invalid meter', false],
            'suspended transaction has not ended' => ['no stop', false],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Queue::fake();
        ConnectorStandard::query()->create(['code' => 'type2', 'name' => 'Type 2']);
        ChargingCurrentType::query()->create(['code' => 'ac', 'name' => 'AC']);
        config(['kyc.required_for_charging' => false]);
    }

    public function test_customer_start_reserves_once_and_final_energy_settles_once(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp']);
        $actor = $this->createUser();
        $tenant = $this->createTenant('mobile-charging');
        $this->withinTenant($tenant, $actor, function () use ($actor, $tenant): void {
            $connector = $this->fixture($actor);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            self::assertSame(100, $quote['quote']['lines'][0]['price_minor']);
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'customer-start-01');
            self::assertSame((string) $session->getKey(), $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'customer-start-01')->id);
            self::assertSame('starting', $session->state->value);
            self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
            $start = now('UTC');
            $this->event((string) $tenant->getKey(), $connector, 'start_transaction', ['connector_id' => 1, 'protocol_transaction_id' => 91, 'meter_start_wh' => 1000, 'authorization_status' => 'Accepted']);
            $this->travel(150)->seconds();
            app(MeterValueService::class)->record($session->refresh(), (string) Str::ulid(), [
                ['timestamp' => now('UTC')->toISOString(), 'measurand' => 'Energy.Active.Import.Register', 'unit' => 'Wh', 'value' => 1500],
                ['timestamp' => now('UTC')->toISOString(), 'measurand' => 'Energy.Active.Import.Register', 'unit' => 'Wh', 'value' => 500, 'phase' => 'L1'],
            ], CarbonImmutable::now('UTC'));
            self::assertSame(500, $session->refresh()->energy_wh);
            $this->travel(150)->seconds();
            $this->event((string) $tenant->getKey(), $connector, 'stop_transaction', ['protocol_transaction_id' => 91, 'meter_stop_wh' => 1750, 'reason' => 'Remote', 'samples' => []]);
            $session->refresh();
            self::assertSame('completed', $session->state->value);
            self::assertSame(75, $session->final_cost_minor);
            $this->assertDatabaseCount('charging_email_deliveries', 0);
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
            $this->assertDatabaseCount('charging_email_deliveries', 1);
            ChargingEmailDelivery::query()->where('session_id', $session->getKey())->delete();
            $this->assertDatabaseCount('charging_email_deliveries', 0);
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
            $this->assertDatabaseCount('charging_email_deliveries', 1);
            Mail::assertNothingSent();
            $actor->forceFill(['email_verified_at' => null])->save();
            app(ChargingSummaryDelivery::class)->deliverDue();
            Mail::assertNothingSent();
            $this->assertDatabaseHas('charging_email_deliveries', ['session_id' => $session->getKey(), 'attempt_count' => 1, 'sent_at' => null]);
            $actor->forceFill(['email_verified_at' => now('UTC')])->save();
            $this->travel(61)->seconds();
            app(ChargingSummaryDelivery::class)->deliverDue();
            app(ChargingSummaryDelivery::class)->deliverDue();
            Mail::assertSent(ChargingSummaryMail::class, function (ChargingSummaryMail $mail) use ($actor, $session): bool {
                return $mail->hasTo($actor->email)
                    && $mail->summary['session_id'] === (string) $session->getKey()
                    && $mail->summary['amount_minor'] === 75
                    && $mail->summary['energy_wh'] === 750
                    && $mail->summary['payment_method'] === 'Personal prepaid wallet'
                    && str_contains($mail->render(), 'PHP 0.75')
                    && str_contains($mail->render(), 'not an official tax receipt')
                    && count($mail->attachments()) === 1
                    && $mail->attachments()[0]->as === 'power-solutions-charging-'.$session->getKey().'.pdf'
                    && $mail->attachments()[0]->mime === 'application/pdf';
            });
            Mail::assertSentCount(1);
            $balance = app(PrepaidWallet::class)->summary($actor->public_id, 'live');
            self::assertSame(25, $balance['available_minor']);
            self::assertSame(0, $balance['reserved_minor']);
            self::assertSame('captured', $service->present($session)['payment_state']);
            $this->assertDatabaseCount('charging_customer_sessions', 1);
        });
    }

    public function test_configured_station_requires_vehicle_connection_before_dispatching_or_reserving_funds(): void
    {
        $actor = $this->createUser();
        $tenant = $this->createTenant('plug-before-start');
        $this->withinTenant($tenant, $actor, function () use ($actor): void {
            $connector = $this->fixture($actor);
            $connectorId = (string) $connector->getKey();
            config(['mobile_charging.plug_before_start_stations' => [$connector->evse->station->charge_point_identity]]);
            $status = ConnectorStatus::query()->where('connector_id', $connectorId)->firstOrFail();
            $status->update(['status' => 'available', 'reported_status' => 'available']);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, $connectorId);

            try {
                $service->start($actor->public_id, $quote['quote']['id'], $connectorId, 'plug-before-start');
                self::fail('The unplugged connector should not accept a start request.');
            } catch (DomainException $exception) {
                self::assertSame('Plug in your vehicle and wait for the charger to show it is connected, then try again.', $exception->getMessage());
            }

            $this->assertDatabaseCount('charging_sessions', 0);
            $this->assertDatabaseCount('charging_commands', 0);
            self::assertSame(0, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);

            $status->update(['status' => 'occupied', 'reported_status' => 'preparing']);
            $session = $service->start($actor->public_id, $quote['quote']['id'], $connectorId, 'plug-before-start');
            self::assertSame('starting', $session->state->value);
            $this->assertDatabaseCount('charging_commands', 1);
            self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
        });
    }

    public function test_charging_receipt_email_and_pdf_show_the_same_confirmed_charge(): void
    {
        $summary = [
            'session_id' => '01M5TESTRECEIPT0000000000',
            'station' => 'Lumina Subic',
            'connector' => 'Type 2',
            'started_at' => '2026-10-24T02:00:00Z',
            'stopped_at' => '2026-10-24T02:15:30Z',
            'energy_wh' => 3443,
            'duration_seconds' => 930,
            'amount_minor' => 51,
            'currency' => 'PHP',
            'payment_method' => 'Personal prepaid wallet',
        ];

        $receipt = app(ChargingReceiptPdf::class);
        $details = $receipt->details($summary);
        self::assertSame('PHP 0.51', $details['amount']);
        self::assertSame('3.443 kWh', $details['energy']);
        self::assertSame('24 Oct 2026, 10:00 AM PHT', $details['started']);

        $mail = new ChargingSummaryMail($summary);
        self::assertSame('Your Power Solutions charging receipt', $mail->envelope()->subject);
        self::assertCount(1, $mail->attachments());
        self::assertSame('application/pdf', $mail->attachments()[0]->mime);
        self::assertStringContainsString('PHP 0.51', $mail->render());
        self::assertStringContainsString($summary['session_id'], $mail->render());
        self::assertStringStartsWith('%PDF-', $receipt->render($summary));
    }

    public function test_charging_email_queue_is_tenant_scoped(): void
    {
        Mail::fake();
        $actor = $this->createUser();
        $first = $this->createTenant('charging-email-first');
        $second = $this->createTenant('charging-email-second');

        $this->withinTenant($first, $actor, function () use ($actor): void {
            $session = ChargingSession::factory()->create();
            app(ChargingSummaryQueue::class)->record((string) $session->getKey(), $actor->public_id, [
                'amount_minor' => 75,
            ]);
            self::assertSame(1, ChargingEmailDelivery::query()->count());
        });

        $this->withinTenant($second, $actor, function (): void {
            self::assertSame(0, ChargingEmailDelivery::query()->count());
            app(ChargingSummaryDelivery::class)->deliverDue();
            Mail::assertNothingSent();
        });

        $this->withinTenant($first, $actor, function (): void {
            self::assertSame(1, ChargingEmailDelivery::query()->count());
        });
    }

    public function test_stale_quote_and_different_owner_are_rejected_without_reserving_funds(): void
    {
        $actor = $this->createUser();
        $other = $this->createUser();
        $tenant = $this->createTenant('quote-ownership');
        $this->withinTenant($tenant, $actor, function () use ($actor, $other): void {
            $connector = $this->fixture($actor);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            try {
                $service->start($other->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'other-owner-01');
                self::fail('Another customer must not consume this quote.');
            } catch (ModelNotFoundException) {
                self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['available_minor']);
            }
            $this->travel(121)->seconds();
            $this->expectException(DomainException::class);
            $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'expired-start-01');
        });
    }

    public function test_fractional_meter_timestamps_store_whole_duration_seconds(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-13T08:00:00Z'));
        $actor = $this->createUser();
        $tenant = $this->createTenant('fractional-meter');
        $this->withinTenant($tenant, $actor, function () use ($actor, $tenant): void {
            $connector = $this->fixture($actor);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'fractional-meter-01');
            $this->event((string) $tenant->getKey(), $connector, 'start_transaction', ['connector_id' => 1, 'protocol_transaction_id' => 92, 'meter_start_wh' => 1000, 'authorization_status' => 'Accepted']);
            $receivedAt = CarbonImmutable::parse('2026-10-13T08:00:01.875Z');
            app(MeterValueService::class)->record($session->refresh(), (string) Str::ulid(), [
                ['timestamp' => $receivedAt->toISOString(), 'measurand' => 'Energy.Active.Import.Register', 'unit' => 'Wh', 'value' => 1001],
            ], $receivedAt);
            self::assertSame(1, $session->refresh()->duration_seconds);
            self::assertSame(1, $session->energy_wh);
        });
    }

    public function test_optional_charger_state_of_charge_is_reported_without_affecting_billing(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-13T08:00:00Z'));
        $actor = $this->createUser();
        $tenant = $this->createTenant('charger-soc');
        $this->withinTenant($tenant, $actor, function () use ($actor, $tenant): void {
            $connector = $this->fixture($actor);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'soc-start-01');
            self::assertNull($service->present($session)['battery_percentage']);
            self::assertNull($service->present($session)['energy_reported_at']);

            $this->event((string) $tenant->getKey(), $connector, 'start_transaction', [
                'connector_id' => 1, 'protocol_transaction_id' => 94, 'meter_start_wh' => 1000, 'authorization_status' => 'Accepted',
            ]);
            $this->event((string) $tenant->getKey(), $connector, 'meter_values', [
                'connector_id' => 1, 'protocol_transaction_id' => 94,
                'samples' => [
                    ['timestamp' => now('UTC')->addSecond()->toISOString(), 'measurand' => 'SoC', 'unit' => 'Percent', 'value' => 64],
                    ['timestamp' => now('UTC')->toISOString(), 'measurand' => 'Energy.Active.Import.Register', 'unit' => 'Wh', 'value' => 1250],
                ],
            ]);

            $projection = $service->present($session->refresh());
            self::assertSame(64, $projection['battery_percentage']);
            self::assertNotNull($projection['battery_reported_at']);
            self::assertSame(250, $projection['energy_wh']);
            self::assertSame(now('UTC')->toISOString(), $projection['energy_reported_at']);
            self::assertSame(25, $projection['estimated_cost_minor']);
            self::assertNull($projection['final_cost_minor']);
            self::assertNotContains('invalid_meter_value', $session->anomaly_flags);
            self::assertNotContains('out_of_order_meter', $session->anomaly_flags);

            $this->travel(10)->seconds();
            $this->event((string) $tenant->getKey(), $connector, 'meter_values', [
                'connector_id' => 1, 'protocol_transaction_id' => 94,
                'samples' => [
                    ['timestamp' => now('UTC')->toISOString(), 'measurand' => 'SoC', 'unit' => '%', 'value' => 65.6],
                    ['timestamp' => now('UTC')->toISOString(), 'measurand' => 'Energy.Active.Import.Register', 'unit' => 'Wh', 'value' => 1300],
                ],
            ]);
            $next = $service->present($session->refresh());
            self::assertSame(66, $next['battery_percentage']);
            self::assertSame(300, $next['energy_wh']);
            self::assertSame(now('UTC')->toISOString(), $next['energy_reported_at']);
            self::assertSame(30, $next['estimated_cost_minor']);

            $this->travel(10)->seconds();
            $this->event((string) $tenant->getKey(), $connector, 'stop_transaction', [
                'protocol_transaction_id' => 94, 'meter_stop_wh' => 1300, 'reason' => 'Remote', 'samples' => [],
            ]);
            $final = $service->present($session->refresh());
            self::assertSame('completed', $final['state']);
            self::assertNotNull($final['started_at']);
            self::assertNotNull($final['stopped_at']);
            self::assertSame(66, $final['battery_percentage']);
            self::assertSame(300, $final['energy_wh']);
        });
    }

    public function test_five_hundred_peso_budget_is_reserved_and_requests_stop_before_limit(): void
    {
        config(['mobile_charging.maximum_reservation_minor' => 50_000]);
        $actor = $this->createUser();
        $tenant = $this->createTenant('five-hundred-budget');
        $this->withinTenant($tenant, $actor, function () use ($actor, $tenant): void {
            $connector = $this->fixture($actor);
            app(PrepaidWallet::class)->credit($actor->public_id, 'live', (string) Str::ulid(), 49_900);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            self::assertSame(50_000, $quote['quote']['estimated_preauthorization']['amount_minor']);
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'five-hundred-start');
            self::assertSame(50_000, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
            $this->event((string) $tenant->getKey(), $connector, 'start_transaction', [
                'connector_id' => 1, 'protocol_transaction_id' => 93, 'meter_start_wh' => 1000, 'authorization_status' => 'Accepted',
            ]);
            $session->refresh()->forceFill(['energy_wh' => 499_900, 'estimated_cost_minor' => 49_990])->save();
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
            self::assertSame('stopping', $session->refresh()->state->value);
            self::assertSame(1, ChargerCommand::query()->where('session_id', $session->getKey())->where('type', 'remote_stop')->count());
            self::assertNull(CustomerChargingSession::query()->where('session_id', $session->getKey())->firstOrFail()->settled_at);
        });
    }

    public function test_over_budget_final_charge_stays_in_review_without_debit_or_email(): void
    {
        $actor = $this->createUser();
        $tenant = $this->createTenant('over-budget-review');
        $this->withinTenant($tenant, $actor, function () use ($actor, $tenant): void {
            $connector = $this->fixture($actor);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'over-budget-start');
            $this->event((string) $tenant->getKey(), $connector, 'start_transaction', [
                'connector_id' => 1, 'protocol_transaction_id' => 94, 'meter_start_wh' => 1000, 'authorization_status' => 'Accepted',
            ]);
            $this->travel(1200)->seconds();
            $this->event((string) $tenant->getKey(), $connector, 'stop_transaction', [
                'protocol_transaction_id' => 94, 'meter_stop_wh' => 2500, 'reason' => 'Remote', 'samples' => [],
            ]);
            self::assertSame(150, $session->refresh()->final_cost_minor);
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
            $owner = CustomerChargingSession::query()->where('session_id', $session->getKey())->firstOrFail();
            self::assertSame('requires_action', $owner->payment_state);
            self::assertNull($owner->settled_at);
            self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
            $this->assertDatabaseCount('charging_email_deliveries', 0);
        });
    }

    public function test_budget_monitor_requests_stop_but_does_not_settle_before_final_evidence(): void
    {
        $actor = $this->createUser();
        $tenant = $this->createTenant('budget-stop');
        $this->withinTenant($tenant, $actor, function () use ($actor, $tenant): void {
            $connector = $this->fixture($actor);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'budget-start-01');
            $this->event((string) $tenant->getKey(), $connector, 'start_transaction', ['connector_id' => 1, 'protocol_transaction_id' => 92, 'meter_start_wh' => 1000, 'authorization_status' => 'Accepted']);
            $session->refresh()->forceFill(['energy_wh' => 900, 'estimated_cost_minor' => 90])->save();
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
            self::assertSame('stopping', $session->refresh()->state->value);
            self::assertSame(1, ChargerCommand::query()->where('type', 'remote_stop')->count());
            self::assertNull(CustomerChargingSession::query()->firstOrFail()->settled_at);
            self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
        });
    }

    public function test_mobile_http_routes_scope_sessions_to_token_owner_and_validate_start(): void
    {
        config(['features.remote_charging' => true]);
        $actor = $this->createUser();
        $other = $this->createUser();
        $tenant = $this->createTenant('mobile-http');
        $otherTenant = $this->createTenant('mobile-http-other');
        $this->withinTenant($tenant, $actor, fn () => $this->createMembership($tenant, $actor));
        $this->withinTenant($tenant, $other, fn () => $this->createMembership($tenant, $other));
        $this->withinTenant($otherTenant, $actor, fn () => $this->createMembership($otherTenant, $actor));
        $connector = $this->withinTenant($tenant, $actor, fn () => $this->fixture($actor));
        $login = fn (User $user, string $tenantId): string => (string) $this->postJson('/api/v1/auth/login', [
            'email' => $user->email, 'password' => 'password', 'tenant_id' => $tenantId, 'device_name' => 'Charging acceptance',
        ])->assertOk()->json('data.token');
        $token = $login($actor, (string) $tenant->getKey());
        $headers = ['Authorization' => 'Bearer '.$token];
        $quote = $this->postJson('/api/v1/mobile/charging/prepare', ['charger_code' => (string) $connector->getKey()], $headers)->assertOk()->json('data.quote.id');
        $data = ['quote_id' => $quote, 'connector_id' => (string) $connector->getKey(), 'payment_method_id' => 'prepaid_wallet'];
        $this->postJson('/api/v1/mobile/charging-sessions/remote-start', $data, $headers)->assertUnprocessable();
        $started = $this->postJson('/api/v1/mobile/charging-sessions/remote-start', $data, $headers + ['Idempotency-Key' => 'http-start-001'])->assertStatus(202);
        $id = $started->json('data.id');
        $this->getJson('/api/v1/mobile/charging-sessions/'.$id, $headers)->assertOk();
        $this->getJson('/api/v1/mobile/charging-sessions/active', $headers)->assertOk()->assertJsonPath('data.id', $id);
        $otherHeaders = ['Authorization' => 'Bearer '.$login($other, (string) $tenant->getKey())];
        $this->getJson('/api/v1/mobile/charging-sessions/'.$id, $otherHeaders)->assertNotFound();
        $this->postJson('/api/v1/mobile/charging-sessions/'.$id.'/remote-stop', [], $otherHeaders + ['Idempotency-Key' => 'other-stop-001'])->assertNotFound();
        $this->postJson('/api/v1/mobile/charging-sessions/'.$id.'/cancel', ['reason' => 'customer_cancelled_before_start'], $otherHeaders)->assertNotFound();
        $this->getJson('/api/v1/mobile/charging-sessions', $otherHeaders)->assertOk()->assertJsonCount(0, 'data');
        $crossHeaders = ['Authorization' => 'Bearer '.$login($actor, (string) $otherTenant->getKey())];
        $this->getJson('/api/v1/mobile/charging-sessions/'.$id, $crossHeaders)->assertNotFound();
        $this->postJson('/api/v1/mobile/charging-sessions/'.$id.'/cancel', ['reason' => 'customer_cancelled_before_start'], $crossHeaders)->assertNotFound();
    }

    public function test_unknown_start_retains_hold_and_connector_reservation(): void
    {
        $actor = $this->createUser();
        $tenant = $this->createTenant('unknown-start');
        $this->withinTenant($tenant, $actor, function () use ($actor): void {
            $connector = $this->fixture($actor);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'unknown-start-01');
            $command = ChargerCommand::query()->where('session_id', $session->getKey())->firstOrFail();
            $command->forceFill(['state' => 'delivery_unknown', 'dispatched_at' => now()])->save();
            app(CommandOutcomeService::class)->apply($command);
            self::assertSame('starting', $session->refresh()->state->value);
            self::assertSame('prepaid_start_unconfirmed', $session->failure_reason);
            $this->travel(600)->seconds();
            $currentTenant = app(CurrentTenant::class);
            $context = $currentTenant->get();
            $currentTenant->clear();
            self::assertSame(0, Artisan::call('charging:expire-operations'));
            $currentTenant->establish($context);
            self::assertSame('starting', $session->refresh()->state->value);
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
            self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
            self::assertSame('requires_action', $service->present($session)['payment_state']);
            self::assertNotNull($service->active($actor->public_id));
        });
    }

    public function test_cancel_dispatched_start_is_durable_and_stops_a_late_transaction_once(): void
    {
        $actor = $this->createUser();
        $tenant = $this->createTenant('late-cancel');
        $this->withinTenant($tenant, $actor, function () use ($actor, $tenant): void {
            $connector = $this->fixture($actor);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'late-cancel-start');
            $id = (string) $session->getKey();
            $command = ChargerCommand::query()->where('session_id', $id)->firstOrFail();
            $command->forceFill(['state' => 'delivery_unknown', 'dispatched_at' => now()])->save();
            app(CommandOutcomeService::class)->apply($command);
            $service->cancel($actor->public_id, $id, null);
            $service->cancel($actor->public_id, $id, null);
            self::assertTrue($service->present($session->refresh())['cancellation_requested']);
            self::assertSame('starting', $session->state->value);
            self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
            app(PrepaidChargingMonitor::class)->reconcile($id);
            self::assertSame(0, ChargerCommand::query()->where('session_id', $id)->where('type', 'remote_stop')->count());
            $this->event((string) $tenant->getKey(), $connector, 'start_transaction', ['connector_id' => 1, 'protocol_transaction_id' => 98, 'meter_start_wh' => 1000, 'authorization_status' => 'Accepted']);
            app(PrepaidChargingMonitor::class)->reconcile($id);
            app(PrepaidChargingMonitor::class)->reconcile($id);
            self::assertSame('stopping', $session->refresh()->state->value);
            self::assertSame(1, ChargerCommand::query()->where('session_id', $id)->where('type', 'remote_stop')->count());
            $this->event((string) $tenant->getKey(), $connector, 'stop_transaction', ['protocol_transaction_id' => 98, 'meter_stop_wh' => 1010, 'reason' => 'Remote', 'samples' => []]);
            app(PrepaidChargingMonitor::class)->reconcile($id);
            self::assertSame(0, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
            self::assertSame(99, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['available_minor']);
        });
    }

    public function test_cancelled_accepted_start_requests_bounded_status_checks_and_releases_only_on_idle_evidence(): void
    {
        $this->freezeTime();
        config(['features.pending_start_status_refresh' => true]);
        $actor = $this->createUser();
        $tenant = $this->createTenant('accepted-start-status');
        $this->withinTenant($tenant, $actor, function () use ($actor, $tenant): void {
            $connector = $this->fixture($actor);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'accepted-without-start');
            $id = (string) $session->getKey();
            $start = ChargerCommand::query()->where('session_id', $id)->firstOrFail();
            $start->update(['state' => 'acknowledged', 'dispatched_at' => now(), 'acknowledged_at' => now()]);
            $service->cancel($actor->public_id, $id, null);
            self::assertSame(0, ChargerCommand::query()->where('type', 'refresh_status')->count());
            $this->travel(181)->seconds();
            $socket = (string) Str::ulid();
            $this->event((string) $tenant->getKey(), $connector, 'status_notification', ['connector_id' => 1, 'status' => 'Preparing', 'connection_id' => $socket]);
            for ($attempt = 1; $attempt <= 3; $attempt++) {
                app(PrepaidChargingMonitor::class)->reconcile($id);
                app(PrepaidChargingMonitor::class)->reconcile($id);
                self::assertSame($attempt, ChargerCommand::query()->where('type', 'refresh_status')->count());
                $check = ChargerCommand::query()->where('type', 'refresh_status')->latest('id')->firstOrFail();
                self::assertSame('TriggerMessage', $check->ocpp_action);
                self::assertSame(['requested_message' => 'StatusNotification', 'connector_id' => 1], $check->payload);
                self::assertTrue(app(PendingStartStatusRefresh::class)->authorizes($check));
                // Both an accepted check and an unsupported check remain requests, never physical idle evidence.
                $check->update(['state' => $attempt === 1 ? 'acknowledged' : 'rejected']);
                app(CommandOutcomeService::class)->apply($check);
                self::assertSame('starting', $session->refresh()->state->value);
                self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
                $this->travel(61)->seconds();
                $this->event((string) $tenant->getKey(), $connector, 'heartbeat', ['connection_id' => $socket]);
            }
            app(PrepaidChargingMonitor::class)->reconcile($id);
            self::assertSame(3, ChargerCommand::query()->where('type', 'refresh_status')->count());
            $this->event((string) $tenant->getKey(), $connector, 'status_notification', ['connector_id' => 1, 'status' => 'Available', 'connection_id' => $socket]);
            app(PrepaidChargingMonitor::class)->reconcile($id);
            app(PrepaidChargingMonitor::class)->reconcile($id);
            $service->cancel($actor->public_id, $id, null);
            self::assertSame('cancelled', $session->refresh()->state->value);
            self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['available_minor']);
            self::assertSame(0, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
            self::assertSame('not_required', $service->present($session)['payment_state']);
            self::assertNotNull(CustomerChargingSession::query()->where('session_id', $id)->firstOrFail()->settled_at);
            self::assertNull($service->active($actor->public_id));
            self::assertSame(1, ChargerCommand::query()->where('type', 'remote_start')->count());
            self::assertSame(0, ChargerCommand::query()->where('type', 'remote_stop')->count());
        });
    }

    public function test_pending_status_check_revalidates_scope_target_connection_and_late_start(): void
    {
        $this->freezeTime();
        config(['features.pending_start_status_refresh' => true]);
        $actor = $this->createUser();
        $tenant = $this->createTenant('status-check-guard');
        $other = $this->createTenant('status-check-other');
        $this->withinTenant($tenant, $actor, function () use ($actor, $tenant, $other): void {
            $connector = $this->fixture($actor);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'status-check-guard-start');
            $id = (string) $session->getKey();
            ChargerCommand::query()->where('session_id', $id)->firstOrFail()->update(['state' => 'acknowledged', 'dispatched_at' => now()]);
            $service->cancel($actor->public_id, $id, null);
            $this->travel(181)->seconds();
            $socket = (string) Str::ulid();
            $this->event((string) $tenant->getKey(), $connector, 'status_notification', ['connector_id' => 1, 'status' => 'Preparing', 'connection_id' => $socket]);
            app(PrepaidChargingMonitor::class)->reconcile($id);
            $check = ChargerCommand::query()->where('type', 'refresh_status')->firstOrFail();
            $refresh = app(PendingStartStatusRefresh::class);
            self::assertTrue($refresh->authorizes($check));
            $current = app(CurrentTenant::class);
            $context = $current->get();
            $job = new DispatchChargerCommand((string) $check->getKey(), new TenantJobEnvelope(
                jobId: (string) Str::ulid(), schemaVersion: 1, tenantId: $context->tenantId,
                actorType: ActorType::Service, actorId: null, correlationId: $context->correlationId,
                causationId: (string) $check->getKey(),
            ));
            self::assertTrue($job->serviceContextIsAuthorized());
            $current->clear();
            try {
                $this->withinTenant($other, $actor, fn () => self::assertFalse($refresh->authorizes($check)));
            } finally {
                $current->establish($context);
            }
            $payload = $check->payload;
            $check->update(['payload' => array_reverse($payload, true)]);
            self::assertTrue($refresh->authorizes($check), 'PostgreSQL JSONB key ordering must not deny the status check.');
            self::assertTrue($job->serviceContextIsAuthorized());
            $check->update(['payload' => ['requested_message' => 'StatusNotification', 'connector_id' => '1']]);
            self::assertFalse($refresh->authorizes($check), 'Ignoring key order must not loosen value types.');
            $check->update(['payload' => ['requested_message' => 'BootNotification']]);
            self::assertFalse($refresh->authorizes($check));
            self::assertFalse($job->serviceContextIsAuthorized());
            $gateway = $this->createMock(GatewayCommandClient::class);
            $gateway->expects(self::never())->method('dispatch');
            $job->handle($gateway, app(ChargerCommandStateMachine::class), app(CommandOutcomeService::class));
            self::assertSame('rejected', $check->refresh()->state->value);
            self::assertSame('starting', $session->refresh()->state->value);
            $check->update(['payload' => $payload, 'state' => 'requested']);
            $connection = StationConnection::query()->firstOrFail();
            $connection->update(['connected' => false]);
            self::assertFalse($refresh->authorizes($check));
            $connection->update(['connected' => true, 'connection_id' => (string) Str::ulid()]);
            self::assertFalse($refresh->authorizes($check));
            $connection->update(['connection_id' => $socket]);
            $this->event((string) $tenant->getKey(), $connector, 'start_transaction', [
                'connector_id' => 1, 'protocol_transaction_id' => 199, 'meter_start_wh' => 1000, 'authorization_status' => 'Accepted',
            ]);
            self::assertFalse($refresh->authorizes($check));
            app(PrepaidChargingMonitor::class)->reconcile($id);
            app(PrepaidChargingMonitor::class)->reconcile($id);
            self::assertSame('stopping', $session->refresh()->state->value);
            self::assertSame(1, ChargerCommand::query()->where('type', 'remote_stop')->count());
            self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
        });
    }

    public function test_cancelled_pending_start_releases_hold_only_after_definite_rejection(): void
    {
        $actor = $this->createUser();
        $tenant = $this->createTenant('cancel-rejection');
        $this->withinTenant($tenant, $actor, function () use ($actor): void {
            $connector = $this->fixture($actor);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'cancel-rejected-start');
            $id = (string) $session->getKey();
            $command = ChargerCommand::query()->where('session_id', $id)->firstOrFail();
            $command->forceFill(['state' => 'dispatched', 'dispatched_at' => now()])->save();
            $service->cancel($actor->public_id, $id, null);
            self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
            $command->forceFill(['state' => 'rejected'])->save();
            app(CommandOutcomeService::class)->apply($command);
            $service->cancel($actor->public_id, $id, null);
            app(PrepaidChargingMonitor::class)->reconcile($id);
            self::assertSame(0, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
            self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['available_minor']);
            self::assertNull($service->active($actor->public_id));
        });
    }

    public function test_cancel_before_dispatch_releases_wallet_once(): void
    {
        $actor = $this->createUser();
        $tenant = $this->createTenant('unsent-cancel');
        $this->withinTenant($tenant, $actor, function () use ($actor): void {
            $connector = $this->fixture($actor);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'cancel-start-01');
            $service->cancel($actor->public_id, (string) $session->getKey(), null);
            $service->cancel($actor->public_id, (string) $session->getKey(), null);
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
            self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['available_minor']);
            self::assertSame(0, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
        });
    }

    public function test_cancelled_unknown_start_recovers_only_after_current_idle_evidence_and_releases_once(): void
    {
        $actor = $this->createUser();
        $tenant = $this->createTenant('idle-cancel');
        $this->withinTenant($tenant, $actor, function () use ($actor, $tenant): void {
            $connector = $this->fixture($actor);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'idle-cancel-start');
            $id = (string) $session->getKey();
            $requestedAt = $session->requested_at;
            $command = ChargerCommand::query()->where('session_id', $id)->firstOrFail();
            $command->forceFill(['state' => 'delivery_unknown', 'dispatched_at' => now()])->save();
            app(CommandOutcomeService::class)->apply($command);
            $service->cancel($actor->public_id, $id, null);
            self::assertNotNull(AuthorizationToken::query()->where('session_id', $id)->firstOrFail()->revoked_at);
            $socket = (string) Str::ulid();
            $this->event((string) $tenant->getKey(), $connector, 'status_notification', ['connector_id' => 1, 'status' => 'Available', 'connection_id' => $socket]);
            $this->travel(240)->seconds();
            app(PrepaidChargingMonitor::class)->reconcile($id);
            self::assertSame('starting', $session->refresh()->state->value, 'An idle report from before the deadline is insufficient.');
            $this->event((string) $tenant->getKey(), $connector, 'status_notification', ['connector_id' => 1, 'status' => 'Preparing', 'connection_id' => $socket]);
            app(PrepaidChargingMonitor::class)->reconcile($id);
            self::assertSame('starting', $session->refresh()->state->value);
            $this->event((string) $tenant->getKey(), $connector, 'status_notification', ['connector_id' => 1, 'status' => 'Available', 'connection_id' => $socket]);
            $connection = StationConnection::query()->firstOrFail();
            $connection->update(['connected' => false]);
            app(PrepaidChargingMonitor::class)->reconcile($id);
            self::assertSame('starting', $session->refresh()->state->value, 'Offline evidence must not release funds.');
            $connection->update(['connected' => true, 'connection_id' => (string) Str::ulid()]);
            app(PrepaidChargingMonitor::class)->reconcile($id);
            self::assertSame('starting', $session->refresh()->state->value, 'A different socket must report its own status.');
            $connection->update(['connection_id' => $socket]);
            $evidence = InboundOcppEvent::query()->create([
                'event_id' => (string) Str::ulid(), 'event_type' => 'gateway.ocpp.start_transaction.received.v1',
                'schema_version' => 1, 'aggregate_id' => $session->charging_station_id, 'correlation_id' => (string) Str::ulid(),
                'payload' => [], 'occurred_at' => now(), 'received_at' => now(), 'outcome' => 'quarantined',
            ]);
            app(PrepaidChargingMonitor::class)->reconcile($id);
            self::assertSame('starting', $session->refresh()->state->value, 'Unresolved transaction evidence must block release.');
            $evidence->delete();
            app(PrepaidChargingMonitor::class)->reconcile($id);
            $service->cancel($actor->public_id, $id, null);
            app(PrepaidChargingMonitor::class)->reconcile($id);
            self::assertSame('cancelled', $session->refresh()->state->value);
            self::assertSame(0, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
            self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['available_minor']);
            self::assertNull($service->active($actor->public_id));
            self::assertSame(0, ChargerCommand::query()->where('type', 'remote_stop')->count());
            self::assertSame('delivery_unknown', $command->refresh()->state->value);

            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            $next = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'next-start');
            $this->event((string) $tenant->getKey(), $connector, 'start_transaction', ['connector_id' => 1, 'protocol_transaction_id' => 991, 'meter_start_wh' => 1000, 'protocol_timestamp' => $requestedAt->addSecond()->toISOString()]);
            self::assertSame('starting', $next->refresh()->state->value, 'A delayed old transaction must not attach to the new request.');
            self::assertNull($next->protocol_transaction_id);
        });
    }

    public function test_pending_cancellation_does_not_release_when_meter_evidence_exists(): void
    {
        $actor = $this->createUser();
        $tenant = $this->createTenant('idle-meter');
        $this->withinTenant($tenant, $actor, function () use ($actor, $tenant): void {
            $connector = $this->fixture($actor);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'meter-cancel-start');
            $id = (string) $session->getKey();
            ChargerCommand::query()->where('session_id', $id)->update(['state' => 'delivery_unknown', 'dispatched_at' => now()]);
            $service->cancel($actor->public_id, $id, null);
            $session->update(['meter_start_wh' => 0]);
            $this->travel(240)->seconds();
            $this->event((string) $tenant->getKey(), $connector, 'status_notification', ['connector_id' => 1, 'status' => 'Available', 'connection_id' => (string) Str::ulid()]);
            app(PrepaidChargingMonitor::class)->reconcile($id);
            self::assertSame('starting', $session->refresh()->state->value);
            self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
        });
    }

    public function test_shared_vehicle_session_keeps_original_payer_after_driver_revocation_and_settles_once(): void
    {
        $actor = $this->createUser();
        $driver = $this->createUser();
        $tenant = $this->createTenant('shared-charge');
        $this->withinTenant($tenant, $actor, function () use ($actor, $driver, $tenant): void {
            $connector = $this->fixture($actor);
            $this->createMembership($tenant, $driver);
            $accounts = app(ChargingAccounts::class);
            $account = (string) $accounts->create($actor, 'Fleet payer', 'fleet')->getKey();
            $accounts->join($driver, $actor, $account, ChargingAccountRole::Driver);
            $vehicles = app(DriverVehicles::class);
            $vehicle = (string) Str::ulid();
            $vehicles->save($actor->public_id, $vehicle, ['nickname' => 'Shared car', 'plate_pending' => true], $account);
            $vehicles->assign($actor->public_id, $account, $vehicle, $driver->public_id, true);
            app(PrepaidWallet::class)->credit($actor->public_id, 'live', (string) Str::ulid(), 100, $account);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($driver->public_id, (string) $connector->getKey(), $account, $vehicle);
            self::assertSame($driver->public_id, $quote['attribution']['driver_id']);
            self::assertSame($vehicle, $quote['attribution']['vehicle']['id']);
            self::assertSame($account, $quote['attribution']['account_id']);
            $session = $service->start($driver->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'shared-start-01', $account);
            self::assertSame((string) $session->getKey(), $service->start($driver->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'shared-start-01', $account)->id);
            self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['available_minor']);
            self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live', $account)['reserved_minor']);
            $this->event((string) $tenant->getKey(), $connector, 'start_transaction', ['connector_id' => 1, 'protocol_transaction_id' => 97, 'meter_start_wh' => 1000, 'authorization_status' => 'Accepted']);
            $accounts->member($actor, $account, $driver->public_id, null);
            self::assertSame((string) $session->getKey(), (string) $service->controllable($actor->public_id, (string) $session->getKey())->getKey());
            try {
                $service->owned($driver->public_id, (string) $session->getKey());
                self::fail('Revoked driver read shared session');
            } catch (HttpException $e) {
                self::assertSame(404, $e->getStatusCode());
            }
            $this->travel(300)->seconds();
            $this->event((string) $tenant->getKey(), $connector, 'stop_transaction', ['protocol_transaction_id' => 97, 'meter_stop_wh' => 1750, 'reason' => 'Remote', 'samples' => []]);
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
            self::assertSame(25, app(PrepaidWallet::class)->summary($actor->public_id, 'live', $account)['available_minor']);
            self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['available_minor']);
            $owner = CustomerChargingSession::query()->firstOrFail();
            self::assertSame($account, $owner->payer_account_id);
            self::assertSame($vehicle, $owner->vehicle_id);
            self::assertNotNull($owner->prepaid_account_id);
            self::assertSame('captured', $owner->payment_state);
        });
    }

    public function test_start_rechecks_account_and_vehicle_permission_and_changed_spending_cap(): void
    {
        $actor = $this->createUser();
        $driver = $this->createUser();
        $tenant = $this->createTenant('shared-recheck');
        $this->withinTenant($tenant, $actor, function () use ($actor, $driver, $tenant): void {
            $connector = $this->fixture($actor);
            $this->createMembership($tenant, $driver);
            $accounts = app(ChargingAccounts::class);
            $account = (string) $accounts->create($actor, 'Recheck fleet', 'fleet')->getKey();
            $accounts->join($driver, $actor, $account, ChargingAccountRole::Driver);
            $vehicles = app(DriverVehicles::class);
            $vehicle = (string) Str::ulid();
            $vehicles->save($actor->public_id, $vehicle, ['nickname' => 'Fleet car', 'plate_pending' => true], $account);
            $wallet = app(PrepaidWallet::class);
            $wallet->credit($actor->public_id, 'live', (string) Str::ulid(), 100, $account);
            $service = app(CustomerCharging::class);
            try {
                $service->prepare($driver->public_id, (string) $connector->getKey(), $account, $vehicle);
                self::fail('Unassigned vehicle used');
            } catch (HttpException $e) {
                self::assertSame(404, $e->getStatusCode());
            }
            $vehicles->assign($actor->public_id, $account, $vehicle, $driver->public_id, true);
            $quote = $service->prepare($driver->public_id, (string) $connector->getKey(), $account, $vehicle);
            $vehicles->assign($actor->public_id, $account, $vehicle, $driver->public_id, false);
            try {
                $service->start($driver->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'shared-denied-01', $account);
                self::fail('Revoked assignment started');
            } catch (HttpException $e) {
                self::assertSame(404, $e->getStatusCode());
            }
            $vehicles->assign($actor->public_id, $account, $vehicle, $driver->public_id, true);
            $wallet->setLimit($actor->public_id, $account, 'vehicle', $vehicle, 50);
            try {
                $service->start($driver->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'shared-denied-01', $account);
                self::fail('Changed cap bypassed');
            } catch (ValidationException) {
            }
            self::assertSame(0, ChargerCommand::query()->count());
            self::assertSame(0, CustomerChargingSession::query()->count());
            self::assertSame(100, $wallet->summary($actor->public_id, 'live', $account)['available_minor']);
            $quote = $service->prepare($driver->public_id, (string) $connector->getKey(), $account, $vehicle);
            self::assertSame(50, $quote['quote']['estimated_preauthorization']['amount_minor']);
            $accounts->member($actor, $account, $driver->public_id, null);
            try {
                $service->start($driver->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'shared-denied-02', $account);
                self::fail('Revoked membership started');
            } catch (HttpException $e) {
                self::assertSame(404, $e->getStatusCode());
            }
        });
    }

    public function test_personal_account_history_includes_legacy_sessions_but_does_not_leak_to_other_people(): void
    {
        $actor = $this->createUser();
        $other = $this->createUser();
        $tenant = $this->createTenant('legacy-account-history');
        [$account, $sessionId] = $this->withinTenant($tenant, $actor, function () use ($actor, $other, $tenant): array {
            $connector = $this->fixture($actor);
            $this->createMembership($tenant, $other);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'legacy-start-001');
            $service->cancel($actor->public_id, (string) $session->getKey(), null);
            CustomerChargingSession::query()->where('session_id', $session->getKey())->update(['charging_account_id' => null]);

            return [(string) app(ChargingAccounts::class)->personal($actor)->getKey(), (string) $session->getKey()];
        });
        $token = $this->postJson('/api/v1/auth/login', ['email' => $actor->email, 'password' => 'password', 'tenant_id' => $tenant->getKey(), 'device_name' => 'History test'])->assertOk()->json('data.token');
        $this->getJson('/api/v1/mobile/charging-sessions', ['Authorization' => 'Bearer '.$token, 'X-Charging-Account-ID' => $account])
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $sessionId);
        $token = $this->postJson('/api/v1/auth/login', ['email' => $other->email, 'password' => 'password', 'tenant_id' => $tenant->getKey(), 'device_name' => 'Other test'])->assertOk()->json('data.token');
        $this->getJson('/api/v1/mobile/charging-sessions', ['Authorization' => 'Bearer '.$token, 'X-Charging-Account-ID' => $account])->assertNotFound();
    }

    public function test_budget_fee_quote_snapshot_stop_settlement_and_receipt_agree(): void
    {
        $actor = $this->createUser();
        $tenant = $this->createTenant('fee-charging');
        $this->withinTenant($tenant, $actor, function () use ($actor, $tenant): void {
            $connector = $this->fixture($actor);
            app(PrepaidWallet::class)->credit($actor->public_id, 'live', (string) Str::ulid(), 99900);
            ChargingBudgetSetting::query()->create([
                'minimum_minor' => 10000, 'default_minor' => 50000, 'maximum_minor' => 200000,
                'presets' => [20000, 50000, 100000, 200000], 'allow_custom_amount' => true,
            ]);
            $fee = PlatformFeePolicy::query()->create([
                'enabled' => true, 'amount_minor' => 500, 'waiver_threshold_minor' => 10000,
                'tax_rate_basis_points' => 0, 'beneficiary' => 'Test platform', 'effective_at' => now('UTC'),
            ]);
            $service = app(CustomerCharging::class);
            try {
                $service->prepare($actor->public_id, (string) $connector->getKey());
                self::fail('Legacy client did not disclose the fee');
            } catch (DomainException $exception) {
                self::assertStringContainsString('Update the app', $exception->getMessage());
            }
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey(), requestedBudget: 50000, pricingVersion: 2);
            self::assertSame(500, $quote['quote']['platform_fee']['amount_minor']);
            self::assertSame(50000, $quote['quote']['estimated_preauthorization']['amount_minor']);
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'fee-session-start');
            self::assertSame($fee->id, $session->tariff_snapshot['platform_fee']['id']);
            // A later fee policy must not change an active session's agreed price.
            $this->travel(1)->seconds();
            PlatformFeePolicy::query()->create([
                'enabled' => true, 'amount_minor' => 1000, 'waiver_threshold_minor' => 10000,
                'tax_rate_basis_points' => 0, 'beneficiary' => 'Test platform', 'effective_at' => now('UTC'),
            ]);
            $this->event((string) $tenant->id, $connector, 'start_transaction', ['connector_id' => 1, 'protocol_transaction_id' => 991, 'meter_start_wh' => 0, 'authorization_status' => 'Accepted']);
            $this->travel(50)->hours();
            app(MeterValueService::class)->record($session->refresh(), (string) Str::ulid(), [
                ['timestamp' => now('UTC')->toISOString(), 'measurand' => 'Energy.Active.Import.Register', 'unit' => 'Wh', 'value' => 320000],
            ], CarbonImmutable::now('UTC'));
            $this->event((string) $tenant->id, $connector, 'stop_transaction', ['protocol_transaction_id' => 991, 'meter_stop_wh' => 320000, 'reason' => 'Remote', 'samples' => []]);
            self::assertSame(32500, $session->refresh()->final_cost_minor);
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->id);
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->id);
            $wallet = app(PrepaidWallet::class)->summary($actor->public_id, 'live');
            self::assertSame(67500, $wallet['available_minor']);
            self::assertSame(0, $wallet['reserved_minor']);
            $summary = ChargingEmailDelivery::query()->firstOrFail()->summary;
            self::assertSame(500, $summary['platform_fee_minor']);
            $receipt = app(ChargingReceiptPdf::class)->details($summary);
            self::assertSame('PHP 320.00', $receipt['charging_amount']);
            self::assertSame('PHP 5.00', $receipt['platform_fee']);
            self::assertSame('PHP 325.00', $receipt['amount']);
            self::assertSame(500, $service->present($session)['platform_fee_minor']);
        });
    }

    public function test_platform_fee_is_included_in_early_stop_budget(): void
    {
        config(['mobile_charging.maximum_reservation_minor' => 50000]);
        $actor = $this->createUser();
        $tenant = $this->createTenant('fee-early-stop');
        $this->withinTenant($tenant, $actor, function () use ($actor, $tenant): void {
            $connector = $this->fixture($actor);
            app(PrepaidWallet::class)->credit($actor->public_id, 'live', (string) Str::ulid(), 49900);
            PlatformFeePolicy::query()->create([
                'enabled' => true, 'amount_minor' => 500, 'waiver_threshold_minor' => 10000,
                'tax_rate_basis_points' => 0, 'beneficiary' => 'Test platform', 'effective_at' => now('UTC'),
            ]);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->id, pricingVersion: 2);
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->id, 'fee-buffer-stop');
            $this->event((string) $tenant->id, $connector, 'start_transaction', ['connector_id' => 1, 'protocol_transaction_id' => 992, 'meter_start_wh' => 0, 'authorization_status' => 'Accepted']);
            $session->refresh()->forceFill(['energy_wh' => 494900, 'estimated_cost_minor' => 49990])->save();
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->id);
            self::assertSame('stopping', $session->refresh()->state->value);
            self::assertSame(1, ChargerCommand::query()->where('session_id', $session->id)->where('type', 'remote_stop')->count());
            self::assertSame(50000, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
            $this->assertDatabaseCount('charging_email_deliveries', 0);
        });
    }

    public function test_budget_policy_comparison_tolerates_jsonb_key_order(): void
    {
        $actor = $this->createUser();
        $tenant = $this->createTenant('budget-jsonb-order');
        $this->withinTenant($tenant, $actor, function () use ($actor): void {
            $connector = $this->fixture($actor);
            $service = app(CustomerCharging::class);
            $prepared = $service->prepare($actor->public_id, (string) $connector->id);
            $quote = ChargingQuote::query()->whereKey($prepared['quote']['id'])->firstOrFail();
            $disclosure = $quote->disclosure;
            $disclosure['budget_policy'] = array_reverse($disclosure['budget_policy'], true);
            $quote->update(['disclosure' => $disclosure]);
            $session = $service->start($actor->public_id, (string) $quote->id, (string) $connector->id, 'jsonb-budget-start');
            self::assertTrue($session->exists);
            self::assertSame(100, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
        });
    }

    public function test_changed_budget_policy_rejects_unused_quote_without_reserving_funds(): void
    {
        $actor = $this->createUser();
        $tenant = $this->createTenant('budget-recheck');
        $this->withinTenant($tenant, $actor, function () use ($actor): void {
            $connector = $this->fixture($actor);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            ChargingBudgetSetting::query()->create([
                'minimum_minor' => 1, 'default_minor' => 50, 'maximum_minor' => 50,
                'presets' => [50], 'allow_custom_amount' => true,
            ]);
            try {
                $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->id, 'changed-policy-start');
                self::fail('Stale quote accepted');
            } catch (DomainException $exception) {
                self::assertStringContainsString('settings changed', $exception->getMessage());
            }
            self::assertSame(0, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
            self::assertSame(0, ChargerCommand::query()->count());
        });
    }

    public function test_automatic_budget_stop_dispatches_through_worker_middleware_and_settles_after_physical_stop(): void
    {
        $actor = $this->createUser();
        $tenant = $this->createTenant('automatic-budget-worker');
        [$session, $connector] = $this->withinTenant($tenant, $actor, function () use ($actor, $tenant): array {
            $connector = $this->fixture($actor);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->id);
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->id, 'automatic-budget-start');
            $this->event((string) $tenant->id, $connector, 'start_transaction', ['connector_id' => 1, 'protocol_transaction_id' => 92, 'meter_start_wh' => 1000, 'authorization_status' => 'Accepted']);
            $session->refresh()->forceFill(['energy_wh' => 900, 'estimated_cost_minor' => 90])->save();

            return [$session, $connector];
        });
        Artisan::call('charging:monitor-prepaid');
        $command = $this->withinTenant($tenant, $actor, fn () => ChargerCommand::query()->where('session_id', $session->id)->where('type', 'remote_stop')->firstOrFail());
        $gateway = $this->createMock(GatewayCommandClient::class);
        $gateway->expects(self::once())->method('dispatch')
            ->with(self::callback(fn (ChargerCommand $sent): bool => $sent->id === $command->id && $sent->payload === ['transaction_id' => 92]))
            ->willReturn(new GatewayCommandResult('completed', ['status' => 'Accepted'], null));
        $this->app->instance(GatewayCommandClient::class, $gateway);
        $this->runStopJob((string) $command->id);
        self::assertFalse(app(CurrentTenant::class)->has());
        $this->withinTenant($tenant, $actor, function () use ($command, $session, $connector, $tenant, $actor): void {
            self::assertSame('acknowledged', $command->refresh()->state->value);
            self::assertSame('stopping', $session->refresh()->state->value);
            self::assertNull(CustomerChargingSession::query()->where('session_id', $session->id)->firstOrFail()->settled_at);
            $this->event((string) $tenant->id, $connector, 'stop_transaction', ['protocol_transaction_id' => 92, 'meter_stop_wh' => 1950, 'reason' => 'Remote', 'samples' => []]);
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->id);
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->id);
            self::assertSame('completed', $session->refresh()->state->value);
            self::assertSame('captured', CustomerChargingSession::query()->where('session_id', $session->id)->firstOrFail()->payment_state);
            self::assertSame(0, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
            self::assertSame(5, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['available_minor']);
            self::assertSame(1, ChargingEmailDelivery::query()->where('session_id', $session->id)->count());
        });
    }

    public function test_expired_automatic_stop_recovers_without_driver_action_and_stops_at_attempt_limit(): void
    {
        $actor = $this->createUser();
        $tenant = $this->createTenant('automatic-stop-expiry');
        $session = $this->withinTenant($tenant, $actor, function () use ($actor, $tenant) {
            $connector = $this->fixture($actor);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->id);
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->id, 'expiry-budget-start');
            $this->event((string) $tenant->id, $connector, 'start_transaction', ['connector_id' => 1, 'protocol_transaction_id' => 93, 'meter_start_wh' => 1000, 'authorization_status' => 'Accepted']);
            $session->refresh()->forceFill(['energy_wh' => 900])->save();

            return $session;
        });
        Artisan::call('charging:monitor-prepaid');
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->withinTenant($tenant, $actor, fn () => self::assertSame($attempt, ChargerCommand::query()->where('session_id', $session->id)->where('type', 'remote_stop')->count()));
            $this->travel(40)->seconds();
            Artisan::call('charging:expire-operations');
            Artisan::call('charging:monitor-prepaid');
            Artisan::call('charging:monitor-prepaid');
        }
        $this->withinTenant($tenant, $actor, function () use ($session): void {
            self::assertSame(3, ChargerCommand::query()->where('session_id', $session->id)->where('type', 'remote_stop')->count());
            self::assertSame('stopping', $session->refresh()->state->value);
            self::assertSame('authorized', CustomerChargingSession::query()->where('session_id', $session->id)->firstOrFail()->payment_state);
            self::assertContains('remote_stop_unconfirmed', $session->anomaly_flags);
        });
    }

    private function runStopJob(string $commandId): void
    {
        $job = null;
        Queue::assertPushed(DispatchChargerCommand::class,
            function (DispatchChargerCommand $candidate) use ($commandId, &$job): bool {
                if ($candidate->commandId !== $commandId) {
                    return false;
                }
                $job = $candidate;

                return true;
            });
        self::assertInstanceOf(DispatchChargerCommand::class, $job);
        $job->middleware()[0]->handle($job, fn (DispatchChargerCommand $job) => app()->call([$job, 'handle']));
    }

    #[DataProvider('idleWindows')]
    public function test_post_charge_idle_fees_use_charger_evidence_and_wallet_limit(int $seconds, int $budget, string $release, int $idleFee): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-13T01:00:00Z'));
        config(['mobile_charging.maximum_reservation_minor' => $budget]);
        $actor = $this->createUser();
        $tenant = $this->createTenant('idle-window');
        $this->withinTenant($tenant, $actor, function () use ($actor, $tenant, $seconds, $budget, $release, $idleFee): void {
            $connector = $this->fixture($actor, idlePricing: true);
            if ($budget > 100) {
                app(PrepaidWallet::class)->credit($actor->public_id, 'live', (string) Str::ulid(), $budget - 100);
            }
            $tenantId = (string) $tenant->getKey();
            $connection = ['connection_id' => (string) Str::ulid()];
            $this->event($tenantId, $connector, 'charger_connected', $connection);
            $this->event($tenantId, $connector, 'status_notification', [...$connection, 'connector_id' => 1, 'status' => 'Preparing']);
            $service = app(CustomerCharging::class);
            $connectorId = (string) $connector->getKey();
            $quote = $service->prepare($actor->public_id, $connectorId, requestedBudget: $budget, supportsIdleFee: true);
            self::assertSame(['grace_seconds' => 1800, 'price_per_minute_minor' => 100], $quote['quote']['idle_policy']);
            $session = $service->start($actor->public_id, $quote['quote']['id'], $connectorId, 'idle-window-start');
            $sessionId = (string) $session->getKey();
            $this->event($tenantId, $connector, 'start_transaction', [...$connection, 'connector_id' => 1, 'protocol_transaction_id' => 81, 'meter_start_wh' => 1000, 'authorization_status' => 'Accepted']);
            $this->travel(120)->seconds();
            $this->event($tenantId, $connector, 'stop_transaction', [...$connection, 'connector_id' => 1, 'protocol_transaction_id' => 81, 'meter_stop_wh' => 1500, 'reason' => 'Remote']);
            $deadline = now('UTC')->addMinutes(30)->toISOString();
            self::assertSame($deadline, $service->present($session->refresh())['idle_grace_ends_at']);
            self::assertSame('finalizing', $session->state->value);
            self::assertFalse(ChargingEmailDelivery::query()->where('session_id', $sessionId)->exists());
            if ($release !== 'unproven') {
                $this->event($tenantId, $connector, 'status_notification', [...$connection, 'connector_id' => 1, 'status' => 'Finishing']);
            }
            $monitor = app(PrepaidChargingMonitor::class);
            $monitor->reconcile($sessionId);
            self::assertSame($budget, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);

            $this->travel($seconds)->seconds();
            if ($release === 'disconnect') {
                $this->event($tenantId, $connector, 'charger_disconnected', $connection);
            } elseif ($release === 'timeout') {
                $this->event($tenantId, $connector, 'heartbeat', $connection);
            } else {
                $this->event($tenantId, $connector, 'status_notification', [...$connection, 'connector_id' => 1, 'status' => 'Available']);
                $this->event($tenantId, $connector, 'status_notification', [...$connection, 'connector_id' => 1, 'status' => 'Available']);
            }
            $monitor->reconcile($sessionId);
            $monitor->reconcile($sessionId);
            $final = $service->present($session->refresh());
            self::assertSame('completed', $final['state']);
            self::assertNull($final['idle_grace_ends_at']);
            self::assertSame(50, $final['charging_total_minor']);
            self::assertSame($idleFee, $final['idle_fee_minor']);
            self::assertSame(50 + $idleFee, $final['final_cost_minor']);
            self::assertSame($budget - 50 - $idleFee, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['available_minor']);
            self::assertSame(0, app(PrepaidWallet::class)->summary($actor->public_id, 'live')['reserved_minor']);
            $summary = ChargingEmailDelivery::query()->where('session_id', $sessionId)->sole()->summary;
            self::assertSame(50 + $idleFee, $summary['amount_minor']);
            self::assertSame($idleFee, $summary['idle_fee_minor']);
            self::assertSame(1800, $summary['idle_grace_seconds']);
            self::assertSame($idleFee === 100 ? 60 : ($idleFee === 50 ? 30 : 0), $summary['billable_idle_seconds']);
            self::assertSame(1, ChargingEmailDelivery::query()->where('session_id', $sessionId)->count());
        });
    }

    /** @return array<string, array{int, int, string, int}> */
    public static function idleWindows(): array
    {
        return [
            'exactly 30 minutes free' => [1800, 500, 'available', 0],
            'one minute of idle fees' => [1860, 500, 'available', 100],
            'fee capped by prepaid consent' => [1860, 100, 'available', 50],
            'unproven occupancy' => [1860, 500, 'unproven', 0],
            'station disconnect' => [1860, 500, 'disconnect', 0],
            'unplug never confirmed' => [9001, 500, 'timeout', 0],
        ];
    }

    public function test_older_client_must_update_before_accepting_idle_pricing(): void
    {
        $actor = $this->createUser();
        $tenant = $this->createTenant('idle-disclosure');
        $this->withinTenant($tenant, $actor, function () use ($actor): void {
            $connector = $this->fixture($actor, idlePricing: true);
            $this->expectExceptionMessage('Update the app to review the idle fee');
            app(CustomerCharging::class)->prepare($actor->public_id, (string) $connector->getKey(), pricingVersion: 2);
        });
    }

    public function test_short_stopped_review_preserves_held_funds_and_allows_another_session(): void
    {
        $actor = $this->createUser();
        $other = $this->createUser();
        $tenant = $this->createTenant('short-stopped-review');
        $otherTenant = $this->createTenant('isolated-short-review');
        $this->withinTenant($tenant, $actor, function () use ($actor, $other, $tenant): void {
            $connector = $this->fixture($actor, timePricing: true);
            $wallet = app(PrepaidWallet::class);
            $wallet->credit($actor->public_id, 'live', (string) Str::ulid(), 100);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'short-first');
            $this->event((string) $tenant->getKey(), $connector, 'start_transaction', ['connector_id' => 1,
                'protocol_transaction_id' => 91, 'meter_start_wh' => 262005, 'authorization_status' => 'Accepted']);
            $this->travel(8)->seconds();
            app(MeterValueService::class)->record($session->refresh(), (string) Str::ulid(), [
                ['timestamp' => now('UTC')->toISOString(), 'measurand' => 'Power.Active.Import', 'unit' => 'W', 'value' => 129],
            ], CarbonImmutable::now('UTC'));
            $this->travel(20)->seconds();
            $this->event((string) $tenant->getKey(), $connector, 'stop_transaction', ['protocol_transaction_id' => 91,
                'meter_stop_wh' => 262027, 'reason' => 'Remote', 'samples' => []]);
            app(PrepaidChargingMonitor::class)->reconcile((string) $session->getKey());
            self::assertSame('review_required', $session->refresh()->state->value);
            self::assertNotNull($session->stopped_at);
            self::assertSame(22, $session->energy_wh);
            self::assertNull($session->final_cost_minor);
            self::assertSame('requires_action', $session->customer->payment_state);
            self::assertNull($service->active($actor->public_id));
            self::assertNull($service->active($other->public_id));
            self::assertSame(100, $wallet->summary($actor->public_id, 'live')['reserved_minor']);
            self::assertSame(100, $wallet->summary($actor->public_id, 'live')['available_minor']);
            $this->event((string) $tenant->getKey(), $connector, 'status_notification', ['connector_id' => 1, 'status' => 'Available']);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            $next = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'short-next');
            self::assertNotSame($session->getKey(), $next->getKey());
            $active = app(CustomerCharging::class)->active($actor->public_id);
            self::assertNotNull($active);
            self::assertSame($next->getKey(), $active->getKey());
            self::assertSame(200, $wallet->summary($actor->public_id, 'live')['reserved_minor']);
            self::assertSame(0, $wallet->summary($actor->public_id, 'live')['available_minor']);
            self::assertNull($session->refresh()->customer->settled_at);
        });
        $this->withinTenant($otherTenant, $actor, function () use ($actor): void {
            self::assertNull(app(CustomerCharging::class)->active($actor->public_id));
        });
    }

    public function test_review_without_a_confirmed_stop_still_blocks_customer_charging(): void
    {
        $actor = $this->createUser();
        $tenant = $this->createTenant('unconfirmed-review');
        $this->withinTenant($tenant, $actor, function () use ($actor): void {
            $connector = $this->fixture($actor);
            $service = app(CustomerCharging::class);
            $quote = $service->prepare($actor->public_id, (string) $connector->getKey());
            $session = $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'unconfirmed');
            $session->forceFill(['state' => 'review_required', 'stopped_at' => null])->save();
            self::assertSame($session->getKey(), $service->active($actor->public_id)?->getKey());
            $this->expectExceptionMessage('Finish your current charging session');
            $service->start($actor->public_id, $quote['quote']['id'], (string) $connector->getKey(), 'another-unconfirmed');
        });
    }

    private function fixture(User $actor, bool $idlePricing = false, bool $timePricing = false): Connector
    {
        Membership::query()->firstOrCreate(['user_id' => $actor->getKey()], ['status' => 'active', 'joined_at' => now('UTC')]);
        $site = Site::factory()->activePublic()->create();
        $ocpp = OcppVersion::query()->firstOrCreate(['code' => '1.6J'], ['name' => 'OCPP 1.6J']);
        $station = ChargingStation::factory()->activePublic()->create(['site_id' => $site->id, 'ocpp_version_id' => $ocpp->id]);
        $evse = Evse::factory()->create(['charging_station_id' => $station->id, 'lifecycle_status' => 'active', 'evse_number' => 1]);
        $connector = Connector::factory()->create(['evse_id' => $evse->id, 'lifecycle_status' => 'active', 'connector_number' => 1, 'maximum_power_w' => 7000]);
        ConnectorStatus::query()->create(['connector_id' => (string) $connector->getKey(), 'status' => 'occupied', 'reported_status' => 'preparing', 'observed_at' => now(), 'stale_after_seconds' => 300]);
        $tariff = app(TariffManagementService::class)->create(['name' => 'PHP 1/kWh', 'currency' => 'PHP']);
        app(PortalPricing::class)->publish($tariff, ['mode' => $timePricing ? 'time' : 'energy', 'price' => '1.00', 'time_unit' => 'minute', 'timezone' => 'Asia/Manila', 'tax_treatment' => 'inclusive', 'tax_rate_basis_points' => 0, 'connector_id' => (string) $connector->getKey(), 'idle_fee_enabled' => $idlePricing, 'idle_price' => $idlePricing ? '1.00' : null]);
        app(PrepaidWallet::class)->credit($actor->public_id, 'live', (string) Str::ulid(), 100);

        return $connector;
    }

    /** @param array<string, mixed> $data */
    private function event(string $tenant, Connector $connector, string $action, array $data): void
    {
        $result = app(OcppEventConsumer::class)->consume([
            'event_id' => (string) Str::ulid(), 'event_type' => 'gateway.ocpp.'.$action.'.received.v1',
            'schema_version' => 1, 'tenant_id' => $tenant, 'occurred_at' => now('UTC')->toISOString(),
            'aggregate_type' => 'charging_station', 'aggregate_id' => (string) $connector->evse->station->id,
            'correlation_id' => (string) Str::ulid(), 'causation_id' => (string) Str::ulid(),
            'data' => ['charge_point_identity' => $connector->evse->station->charge_point_identity, 'protocol' => 'ocpp1.6', 'protocol_timestamp' => now('UTC')->toISOString(), 'clock_skew_detected' => false, ...$data],
        ]);
        self::assertSame('processed', $result->outcome, (string) $result->errorCode);
    }
}
