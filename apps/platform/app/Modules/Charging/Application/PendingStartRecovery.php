<?php

declare(strict_types=1);

namespace App\Modules\Charging\Application;

use App\Foundation\Audit\AuditEntry;
use App\Foundation\Audit\AuditRecorder;
use App\Foundation\Audit\AuditResult;
use App\Models\User;
use App\Modules\Assets\Application\ConnectorSnapshotQuery;
use App\Modules\Assets\Application\GatewayStationQuery;
use App\Modules\Charging\Domain\ChargerCommandState;
use App\Modules\Charging\Domain\ChargerCommandType;
use App\Modules\Charging\Domain\Models\AuthorizationToken;
use App\Modules\Charging\Domain\Models\ChargerCommand;
use App\Modules\Charging\Domain\Models\ChargingSession;
use App\Modules\Charging\Domain\Models\ChargingStateTransition;
use App\Modules\Charging\Domain\Models\ConnectorStatus;
use App\Modules\Charging\Domain\Models\CustomerChargingSession;
use App\Modules\Charging\Domain\Models\InboundOcppEvent;
use App\Modules\Charging\Domain\Models\MeterReading;
use App\Modules\Charging\Domain\Models\StationConnection;
use App\Modules\Charging\Jobs\DispatchChargerCommand;
use App\Modules\Identity\Domain\ActorType;
use App\Modules\Integrations\Application\OutboxRecorder;
use App\Modules\Organizations\Application\AuthorizationService;
use App\Modules\Organizations\Domain\PermissionKey;
use App\Modules\Organizations\Domain\ResourceScope;
use App\Modules\Organizations\Domain\ScopeType;
use App\Modules\Tenancy\Application\CurrentTenant;
use App\Modules\Tenancy\Application\Queue\TenantJobEnvelope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class PendingStartRecovery
{
    public const CHECK_REASON = 'operator.pending_recovery_status';

    public const CANCELLATION_REASONS = ['customer_cancel_requested', 'operator_cancel_requested'];

    /** @param array<string, mixed> $data */
    public function request(User $actor, ChargingSession $session, array $data, bool $restore = false): ChargerCommand
    {
        $this->authorize($actor, $session);
        $context = app(CurrentTenant::class)->get();
        abort_unless($context->actorType === ActorType::Human && $context->actorId === $actor->public_id, 403);
        $data = Validator::make($data, [
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'confirmed' => ['required', 'accepted'],
            'disconnected_confirmed' => $restore ? ['required', 'accepted'] : ['prohibited'],
        ])->validate();

        return DB::transaction(function () use ($actor, $session, $data, $restore): ChargerCommand {
            app(GatewayStationQuery::class)->validateAndLock($session->charging_station_id, $session->charge_point_identity, $session->protocol);
            $session = ChargingSession::query()->whereKey($session->getKey())->lockForUpdate()->firstOrFail();
            $this->authorize($actor, $session);
            $isolation = $this->isolation($session);
            if ($restore && $isolation !== null && $this->restored($isolation)) {
                return ChargerCommand::query()->where('session_id', $session->getKey())
                    ->where('type', ChargerCommandType::RestoreRecoveryConnector)->latest('id')->firstOrFail();
            }
            $this->require($restore ? $this->mayRestore($session, $isolation) : $this->unconfirmed($session),
                $restore ? 'Wait for the recovery deadline and safe connector evidence. Stop any confirmed transaction first.'
                    : 'Recovery requires an expired, unconfirmed customer start with no transaction or meter evidence. Use Remote stop for a confirmed transaction.');
            $connection = $this->connection($session);
            $this->require($connection !== null, 'The charger must be online before recovery can check its current status.');
            $operation = $restore ? 'restore' : 'isolate';
            $checks = ChargerCommand::query()->where('session_id', $session->getKey())->where('reason_code', self::CHECK_REASON)
                ->where('expected_state->recovery_operation', $operation);
            $latest = (clone $checks)->latest('id')->first();
            if ($latest !== null && (! $latest->state->isTerminal() || $latest->created_at->addMinute()->isFuture())) {
                return $latest;
            }
            $this->require((clone $checks)->count() < 3, 'Three recovery status checks have been used. Inspect the command outcomes and contact the charger supplier; no forced settlement is allowed.');
            if (! $restore) {
                if (! in_array($session->cancellation_reason, self::CANCELLATION_REASONS, true)) {
                    $session->forceFill(['cancellation_reason' => 'operator_cancel_requested', 'aggregate_version' => (int) $session->aggregate_version + 1])->save();
                }
                AuthorizationToken::query()->where('session_id', $session->getKey())->whereNull('revoked_at')
                    ->update(['status' => 'revoked', 'revoked_at' => now('UTC')]);
            }
            $connector = app(ConnectorSnapshotQuery::class)->byId($session->connector_id);
            $this->require($connector !== null && $connector->connectorNumber > 0, 'The physical connector is not configured.');
            $command = $this->create($session, $actor, ChargerCommandType::RefreshStatus, 'TriggerMessage',
                ['requested_message' => 'StatusNotification', 'connector_id' => $connector->connectorNumber],
                'pending-recovery-check-'.$session->getKey().'-'.$operation.'-'.(clone $checks)->count(), self::CHECK_REASON,
                ['connection_id' => $connection->connection_id, 'protocol' => $session->protocol, 'recovery_operation' => $operation,
                    'disconnected_confirmed' => $restore,
                    'isolation_command_id' => $isolation?->getKey(), 'workflow_deadline_at' => now('UTC')->addMinutes(2)->toISOString()]);
            app(AuditRecorder::class)->record(new AuditEntry('charging.pending_recovery.requested', 'charging_session',
                (string) $session->getKey(), AuditResult::Succeeded, reason: $data['reason'],
                metadata: ['command_id' => (string) $command->getKey(), 'operation' => $operation]));

            return $command;
        });
    }

    public function advance(ChargingSession $session): void
    {
        DB::transaction(function () use ($session): void {
            $session = ChargingSession::query()->whereKey($session->getKey())->lockForUpdate()->firstOrFail();
            $isolation = $this->isolation($session);
            if ($isolation !== null) {
                $this->completeRestore($session, $isolation);
            }
            if (! config('features.pending_start_recovery')) {
                return;
            }
            $check = ChargerCommand::query()->where('session_id', $session->getKey())->where('reason_code', self::CHECK_REASON)->latest('id')->first();
            if ($check === null || ! $this->accepted($check) || ! $this->intentCurrent($check)) {
                return;
            }
            $actor = User::query()->where('public_id', $check->actor_id)->first();
            if ($actor === null || ! $this->canOperate($actor, $session)) {
                return;
            }
            $restoring = ($check->expected_state['recovery_operation'] ?? null) === 'restore';
            $signal = $this->signalAfter($session, $check);
            if ($signal === null || $signal->ocpp_connection_id !== ($check->expected_state['connection_id'] ?? null)) {
                return;
            }
            if (! $restoring) {
                if ($isolation !== null || ! $this->unconfirmed($session) || $signal->reported_status !== 'preparing') {
                    return;
                }
            } elseif (! $this->mayRestore($session, $isolation) || ($check->expected_state['disconnected_confirmed'] ?? null) !== true
                || ! in_array($signal->reported_status, ['unavailable', 'available'], true)) {
                return;
            }
            if ($restoring && $isolation !== null && $this->isolationEvidence($session, $isolation)
                && CustomerChargingSession::query()->where('session_id', $session->getKey())->whereNull('settled_at')->exists()) {
                return;
            }
            $type = $restoring ? ChargerCommandType::RestoreRecoveryConnector : ChargerCommandType::RecoverPendingStart;
            $key = $restoring ? 'pending-recovery-restore-'.$check->getKey() : 'pending-recovery-isolate-'.$session->getKey();
            if (ChargerCommand::query()->where('idempotency_key', $key)->exists()) {
                return;
            }
            if ($restoring && ChargerCommand::query()->where('session_id', $session->getKey())->where('type', $type)
                ->whereIn('state', ['requested', 'dispatched'])->exists()) {
                return;
            }
            $connector = app(ConnectorSnapshotQuery::class)->byId($session->connector_id);
            if ($connector === null || $connector->connectorNumber < 1) {
                return;
            }
            $this->create($session, $actor, $type, 'ChangeAvailability',
                ['connector_id' => $connector->connectorNumber, 'type' => $restoring ? 'Operative' : 'Inoperative'], $key,
                $restoring ? 'operator.pending_recovery_restore' : 'operator.pending_start_isolate',
                ['connection_id' => $signal->ocpp_connection_id, 'protocol' => $session->protocol,
                    'disconnected_confirmed' => $restoring,
                    'recovery_check_id' => (string) $check->getKey(), 'isolation_command_id' => $isolation?->getKey(),
                    'workflow_deadline_at' => $check->expected_state['workflow_deadline_at']]);
        });
    }

    public function advanceForConnector(string $stationId, string $connectorId): void
    {
        if (! config('features.pending_start_recovery')) {
            return;
        }
        $ids = ChargerCommand::query()->where('charging_station_id', $stationId)->where('connector_id', $connectorId)
            ->where('reason_code', self::CHECK_REASON)->where('created_at', '>=', now('UTC')->subMinutes(10))
            ->distinct()->pluck('session_id');
        foreach (ChargingSession::query()->whereIn('id', $ids)->get() as $session) {
            $this->advance($session);
        }
    }

    public function confirmIsolation(ChargingSession $session): bool
    {
        $isolation = $this->isolation($session);
        if ($isolation === null || ! $this->unconfirmed($session) || ! in_array($session->cancellation_reason, self::CANCELLATION_REASONS, true)
            || ! $this->isolationEvidence($session, $isolation)) {
            return false;
        }
        $signal = $this->signalAfter($session, $isolation);
        app(SessionLifecycleService::class)->cancel($session, 'operator_recovery_isolation_confirmed', [
            'command_id' => (string) $isolation->getKey(), 'connection_id' => $signal?->ocpp_connection_id,
            'unavailable_observed_at' => $signal?->last_ocpp_event_at?->toISOString(),
        ]);

        return true;
    }

    public function validateDispatch(ChargerCommand $command): void
    {
        $session = ChargingSession::query()->find($command->session_id);
        $actor = User::query()->where('public_id', $command->actor_id)->first();
        $this->require($session !== null && $actor !== null, 'The recovery actor or session is no longer available.');
        $this->authorize($actor, $session);
        $context = app(CurrentTenant::class)->get();
        abort_unless($context->actorType === ActorType::Human && $context->actorId === $actor->public_id, 403);
        $connection = $this->connection($session);
        $this->require($command->tenant_id === $session->tenant_id && $command->charging_station_id === $session->charging_station_id
            && $command->connector_id === $session->connector_id && $command->charge_point_identity === $session->charge_point_identity
            && $command->secret_payload === null && $connection !== null
            && ($command->expected_state['connection_id'] ?? null) === $connection->connection_id
            && ($command->expected_state['protocol'] ?? null) === $session->protocol && $this->intentCurrent($command),
            'The recovery target, connection or deadline changed.');
        $connector = app(ConnectorSnapshotQuery::class)->byId($session->connector_id);
        $this->require($connector !== null && $connector->connectorNumber > 0, 'The recovery connector is not available.');
        if ($command->type === ChargerCommandType::RefreshStatus && $command->reason_code === self::CHECK_REASON) {
            $restore = ($command->expected_state['recovery_operation'] ?? null) === 'restore';
            $this->require(in_array($command->expected_state['recovery_operation'] ?? null, ['restore', 'isolate'], true)
                && (! $restore || ($command->expected_state['disconnected_confirmed'] ?? null) === true)
                && ($restore ? $this->mayRestore($session, $this->isolation($session)) : $this->unconfirmed($session)), 'The recovery status request is no longer eligible.');
            $payload = ['requested_message' => 'StatusNotification', 'connector_id' => $connector->connectorNumber];
            $this->require($command->ocpp_action === 'TriggerMessage' && Arr::sortRecursive($command->payload) === Arr::sortRecursive($payload), 'The recovery status payload changed.');

            return;
        }
        $this->require($command->type->isPendingRecoveryControl(), 'This is not a pending-start recovery operation.');
        $checkId = $command->expected_state['recovery_check_id'] ?? null;
        $check = is_string($checkId) ? ChargerCommand::query()->find($checkId) : null;
        $restore = $command->type === ChargerCommandType::RestoreRecoveryConnector;
        $signal = $check === null ? null : $this->signalAfter($session, $check);
        $isolation = $this->isolation($session);
        $this->require($check !== null && $check->reason_code === self::CHECK_REASON && $check->type === ChargerCommandType::RefreshStatus
            && $check->session_id === $command->session_id && $check->actor_id === $command->actor_id && $this->accepted($check)
            && $this->sameTarget($session, $check) && $this->intentCurrent($check)
            && ($check->expected_state['recovery_operation'] ?? null) === ($restore ? 'restore' : 'isolate')
            && $signal !== null && ($check->expected_state['connection_id'] ?? null) === $connection->connection_id,
            'Fresh, authorized connector status is required before changing availability.');
        $this->require($restore ? $this->mayRestore($session, $isolation) : $this->unconfirmed($session), 'Charging evidence changed while recovery was queued.');
        $this->require($restore ? in_array($signal->reported_status, ['available', 'unavailable'], true) : $signal->reported_status === 'preparing', 'The connector is no longer in the expected recovery state.');
        if ($restore) {
            $this->require(($check->expected_state['disconnected_confirmed'] ?? null) === true && ($command->expected_state['disconnected_confirmed'] ?? null) === true,
                'An operator must confirm the EV is disconnected before returning this connector.');
            $this->require($isolation !== null && ($command->expected_state['isolation_command_id'] ?? null) === (string) $isolation->getKey(), 'The isolated connector reference changed.');
            $this->require(! ($this->isolationEvidence($session, $isolation)
                && CustomerChargingSession::query()->where('session_id', $session->getKey())->whereNull('settled_at')->exists()), 'Wait for cancellation and wallet reconciliation before returning this isolated connector.');
        }
        $payload = ['connector_id' => $connector->connectorNumber, 'type' => $restore ? 'Operative' : 'Inoperative'];
        $this->require($command->reason_code === ($restore ? 'operator.pending_recovery_restore' : 'operator.pending_start_isolate')
            && $command->ocpp_action === 'ChangeAvailability' && Arr::sortRecursive($command->payload) === Arr::sortRecursive($payload), 'The availability recovery payload changed.');
    }

    public function assertNoRecovery(string $stationId, string $connectorId): void
    {
        $open = ChargerCommand::query()->where('charging_station_id', $stationId)->where('connector_id', $connectorId)
            ->where('type', ChargerCommandType::RecoverPendingStart)->whereNotNull('dispatched_at')->where('state', '!=', 'rejected')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('charging_state_transitions as proof')
                ->whereColumn('proof.tenant_id', 'charging_commands.tenant_id')->whereColumn('proof.aggregate_id', 'charging_commands.id')
                ->where('proof.aggregate_type', 'recovery')->where('proof.to_state', 'restored'))->exists();
        $this->require(! $open, 'This connector has an unresolved recovery isolation. An authorized operator must return it to service and wait for charger confirmation.');
    }

    /** @return array<string, mixed> */
    public function inspect(ChargingSession $session): array
    {
        $boot = InboundOcppEvent::query()->where('aggregate_id', $session->charging_station_id)
            ->where('event_type', 'gateway.ocpp.boot_notification.received.v1')->latest('received_at')->first();
        $data = $boot?->payload['data'] ?? [];
        $signal = ConnectorStatus::query()->where('connector_id', $session->connector_id)->first();
        $isolation = $this->isolation($session);

        return ['vendor' => $data['vendor'] ?? 'Not reported', 'model' => $data['model'] ?? 'Not reported',
            'firmware' => $data['firmware_version'] ?? 'Not reported', 'status' => $signal->reported_status ?? 'Unknown',
            'isolation' => $isolation?->state->value, 'response' => $isolation === null ? null : $this->responseStatus($isolation),
            'restored' => $isolation !== null && $this->restored($isolation)];
    }

    public function canOperate(User $actor, ChargingSession $session): bool
    {
        return $actor->isEnabled() && config('features.ocpp') && config('features.remote_charging')
            && $session->tenant_id === app(CurrentTenant::class)->get()->tenantId
            && app(AuthorizationService::class)->allows($actor, PermissionKey::ChargingRemoteCommand, new ResourceScope(ScopeType::Site, $session->site_id))
            && app(AuthorizationService::class)->allows($actor, PermissionKey::ChargingSessionView, new ResourceScope(ScopeType::Site, $session->site_id));
    }

    private function authorize(User $actor, ChargingSession $session): void
    {
        abort_unless(config('features.pending_start_recovery') && $this->canOperate($actor, $session), 403);
        $target = app(GatewayStationQuery::class)->controlTarget($actor, $session->charging_station_id, PermissionKey::ChargingRemoteCommand);
        $this->require($session->protocol === 'ocpp1.6' && $target['protocol'] === $session->protocol && $target['identity'] === $session->charge_point_identity
            && $target['site_id'] === $session->site_id, 'This recovery currently supports a matching active OCPP 1.6 connector only.');
    }

    private function unconfirmed(ChargingSession $session): bool
    {
        if ($session->tenant_id !== app(CurrentTenant::class)->get()->tenantId
            || ! in_array($session->state->value, ['requested', 'authorizing', 'authorized', 'starting'], true)
            || $session->started_at !== null || $session->protocol_transaction_id !== null || $session->meter_start_wh !== null
            || $session->energy_wh !== 0 || $session->start_deadline_at === null || $this->otherActive($session)
            || ! CustomerChargingSession::query()->where('session_id', $session->getKey())->whereNull('settled_at')->exists()
            || MeterReading::query()->where('session_id', $session->getKey())->exists() || $this->unprocessedEvidence($session)) {
            return false;
        }
        $start = ChargerCommand::query()->where('session_id', $session->getKey())->where('type', 'remote_start')->first();

        return $start !== null && $start->dispatched_at !== null && in_array($start->state->value, ['acknowledged', 'timed_out', 'delivery_unknown'], true)
            && $start->expires_at->max($session->start_deadline_at)->addMinute()->isPast();
    }

    private function otherActive(ChargingSession $session): bool
    {
        return ChargingSession::query()->where('connector_id', $session->connector_id)->whereKeyNot($session->getKey())
            ->whereNotIn('state', ['completed', 'cancelled', 'expired', 'failed'])
            ->where(fn ($q) => $q->where('state', '!=', 'review_required')->orWhereNull('stopped_at'))->exists();
    }

    private function unprocessedEvidence(ChargingSession $session): bool
    {
        return InboundOcppEvent::query()->where('aggregate_id', $session->charging_station_id)->where('received_at', '>=', $session->requested_at)
            ->where('outcome', '!=', 'processed')->whereIn('event_type', ['gateway.ocpp.start_transaction.received.v1',
                'gateway.ocpp.stop_transaction.received.v1', 'gateway.ocpp.transaction_event.received.v1', 'gateway.ocpp.meter_values.received.v1'])->exists();
    }

    private function connection(ChargingSession $session): ?StationConnection
    {
        $connection = StationConnection::query()->where('charging_station_id', $session->charging_station_id)->first();

        return $connection !== null && app(StationConnectionQuery::class)->status($connection->connected, $connection->last_seen_at->toIso8601String()) === 'online' ? $connection : null;
    }

    private function signalAfter(ChargingSession $session, ChargerCommand $command): ?ConnectorStatus
    {
        $signal = ConnectorStatus::query()->where('connector_id', $session->connector_id)->first();
        $connection = $this->connection($session);
        $boundary = $command->expected_state['recovery_dispatched_at'] ?? null;
        if (! is_string($boundary)) {
            return null;
        }
        try {
            $dispatchedAt = CarbonImmutable::parse($boundary);
        } catch (\Throwable) {
            return null;
        }
        if ($command->dispatched_at === null || $signal === null || $connection === null || $signal->ocpp_connection_id !== $connection->connection_id
            || $signal->last_ocpp_event_at === null || $signal->last_ocpp_event_at->lte($dispatchedAt)
            || $signal->last_ocpp_event_at->isFuture() || $signal->last_ocpp_event_at->lt($connection->connected_at)
            || $signal->last_ocpp_event_at->addSeconds($signal->stale_after_seconds)->isPast()) {
            return null;
        }

        return $signal;
    }

    private function isolation(ChargingSession $session): ?ChargerCommand
    {
        return ChargerCommand::query()->where('session_id', $session->getKey())->where('type', ChargerCommandType::RecoverPendingStart)->first();
    }

    private function isolationEvidence(ChargingSession $session, ChargerCommand $command): bool
    {
        $connector = app(ConnectorSnapshotQuery::class)->byId($session->connector_id);
        $signal = $this->signalAfter($session, $command);

        return $connector !== null && $connector->connectorNumber > 0 && $this->sameTarget($session, $command)
            && $command->type === ChargerCommandType::RecoverPendingStart && $command->reason_code === 'operator.pending_start_isolate'
            && $command->ocpp_action === 'ChangeAvailability'
            && Arr::sortRecursive($command->payload) === Arr::sortRecursive(['connector_id' => $connector->connectorNumber, 'type' => 'Inoperative'])
            && $this->accepted($command) && $signal?->reported_status === 'unavailable' && $signal->status->value === 'unavailable'
            && ! AuthorizationToken::query()->where('session_id', $session->getKey())->whereNull('revoked_at')->exists();
    }

    private function mayRestore(ChargingSession $session, ?ChargerCommand $isolation): bool
    {
        if ($isolation === null || $isolation->dispatched_at === null || ! $isolation->state->isTerminal()
            || $isolation->state === ChargerCommandState::Rejected || $this->otherActive($session) || $this->unprocessedEvidence($session)) {
            return false;
        }
        $owner = CustomerChargingSession::query()->where('session_id', $session->getKey())->first();

        $settled = $owner?->settled_at !== null && in_array($session->state->value, ['completed', 'cancelled', 'failed', 'expired'], true);
        if ($settled && $this->accepted($isolation)) {
            return true;
        }
        $unused = $settled && $session->started_at === null && $session->protocol_transaction_id === null
            && $session->meter_start_wh === null && $session->energy_wh === 0
            && ! MeterReading::query()->where('session_id', $session->getKey())->exists();

        return $isolation->expires_at->addMinute()->isPast() && ($this->unconfirmed($session) || $unused);
    }

    private function completeRestore(ChargingSession $session, ChargerCommand $isolation): void
    {
        if ($this->restored($isolation) || ! $this->mayRestore($session, $isolation)) {
            return;
        }
        $commands = ChargerCommand::query()->where('session_id', $session->getKey())->where('type', ChargerCommandType::RestoreRecoveryConnector)
            ->where('expected_state->isolation_command_id', (string) $isolation->getKey())->where('state', 'acknowledged')->latest('id')->limit(3)->get();
        foreach ($commands as $command) {
            $signal = $this->signalAfter($session, $command);
            $connector = app(ConnectorSnapshotQuery::class)->byId($session->connector_id);
            if ($connector !== null && $connector->connectorNumber > 0 && $this->sameTarget($session, $command)
                && $command->ocpp_action === 'ChangeAvailability' && $command->reason_code === 'operator.pending_recovery_restore'
                && ($command->expected_state['disconnected_confirmed'] ?? null) === true
                && Arr::sortRecursive($command->payload) === Arr::sortRecursive(['connector_id' => $connector->connectorNumber, 'type' => 'Operative'])
                && $this->accepted($command) && $signal !== null && $signal->reported_status === 'available') {
                app(StateTransitionRecorder::class)->record('recovery', (string) $isolation->getKey(), 'isolated', 'restored',
                    'recovery_connector_returned', ['restore_command_id' => (string) $command->getKey(),
                        'connection_id' => $signal->ocpp_connection_id, 'observed_at' => $signal->last_ocpp_event_at?->toISOString()]);

                return;
            }
        }
    }

    private function restored(ChargerCommand $isolation): bool
    {
        return ChargingStateTransition::query()->where('aggregate_type', 'recovery')->where('aggregate_id', $isolation->getKey())->where('to_state', 'restored')->exists();
    }

    private function sameTarget(ChargingSession $session, ChargerCommand $command): bool
    {
        return $command->tenant_id === $session->tenant_id && $command->session_id === (string) $session->getKey()
            && $command->charging_station_id === $session->charging_station_id && $command->connector_id === $session->connector_id
            && $command->charge_point_identity === $session->charge_point_identity && $command->secret_payload === null
            && ($command->expected_state['protocol'] ?? null) === $session->protocol && $session->protocol === 'ocpp1.6';
    }

    private function accepted(ChargerCommand $command): bool
    {
        return $command->state === ChargerCommandState::Acknowledged && $this->responseStatus($command) === 'Accepted';
    }

    private function responseStatus(ChargerCommand $command): ?string
    {
        $transition = ChargingStateTransition::query()->where('aggregate_type', 'command')->where('aggregate_id', $command->getKey())
            ->where('to_state', 'acknowledged')->latest('id')->first();
        $status = $transition?->evidence['gateway_response']['status'] ?? null;

        return is_string($status) ? $status : null;
    }

    private function intentCurrent(ChargerCommand $command): bool
    {
        $deadline = $command->expected_state['workflow_deadline_at'] ?? null;
        if (! is_string($deadline)) {
            return false;
        }
        try {
            return CarbonImmutable::parse($deadline)->isFuture();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param array<string, mixed> $payload
     * @param array<string, mixed> $expected */
    private function create(ChargingSession $session, User $actor, ChargerCommandType $type, string $action, array $payload, string $key, string $reason, array $expected): ChargerCommand
    {
        $context = app(CurrentTenant::class)->get();
        $command = ChargerCommand::query()->create(['session_id' => $session->getKey(), 'charging_station_id' => $session->charging_station_id,
            'connector_id' => $session->connector_id, 'charge_point_identity' => $session->charge_point_identity,
            'type' => $type, 'ocpp_action' => $action, 'state' => ChargerCommandState::Requested, 'idempotency_key' => $key,
            'actor_id' => $actor->public_id, 'correlation_id' => $context->correlationId, 'reason_code' => $reason,
            'payload' => $payload, 'secret_payload' => null, 'expected_state' => $expected,
            'expires_at' => now('UTC')->addSeconds(max(10, (int) config('services.ocpp_gateway.timeout_seconds', 20) + 5))]);
        app(StateTransitionRecorder::class)->record('command', (string) $command->getKey(), null, 'requested', $reason);
        app(OutboxRecorder::class)->record('charging.command.requested.v1', 'charger_command', (string) $command->getKey(),
            ['session_id' => (string) $session->getKey(), 'type' => $type->value]);
        DispatchChargerCommand::dispatch((string) $command->getKey(), new TenantJobEnvelope(jobId: (string) Str::ulid(), schemaVersion: 1,
            tenantId: $context->tenantId, actorType: ActorType::Human, actorId: $actor->public_id, correlationId: $context->correlationId,
            causationId: (string) $command->getKey()))->onQueue('charging')->afterCommit();

        return $command;
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['reason' => $message]);
        }
    }
}
