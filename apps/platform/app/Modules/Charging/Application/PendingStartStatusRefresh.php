<?php

declare(strict_types=1);

namespace App\Modules\Charging\Application;

use App\Foundation\Audit\AuditEntry;
use App\Foundation\Audit\AuditRecorder;
use App\Foundation\Audit\AuditResult;
use App\Modules\Assets\Application\ConnectorSnapshotQuery;
use App\Modules\Charging\Domain\ChargerCommandType;
use App\Modules\Charging\Domain\Models\ChargerCommand;
use App\Modules\Charging\Domain\Models\ChargingSession;
use App\Modules\Charging\Domain\Models\CustomerChargingSession;
use App\Modules\Charging\Domain\Models\StationConnection;
use App\Modules\Charging\Jobs\DispatchChargerCommand;
use App\Modules\Identity\Domain\ActorType;
use App\Modules\Integrations\Application\OutboxRecorder;
use App\Modules\Tenancy\Application\CurrentTenant;
use App\Modules\Tenancy\Application\Queue\TenantJobEnvelope;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class PendingStartStatusRefresh
{
    public function request(ChargingSession $session): void
    {
        DB::transaction(function () use ($session): void {
            $this->requestLocked(ChargingSession::query()->whereKey($session->getKey())->lockForUpdate()->firstOrFail());
        });
    }

    private function requestLocked(ChargingSession $session): void
    {
        if (! $this->eligible($session)) {
            return;
        }
        $commands = ChargerCommand::query()->where('session_id', $session->getKey())->where('type', 'refresh_status');
        $latest = (clone $commands)->latest('id')->first();
        if ((clone $commands)->count() >= 3 || ($latest !== null
            && (! $latest->state->isTerminal() || $latest->created_at->addMinute()->isFuture()))) {
            return;
        }
        $connection = $this->connection($session);
        $payload = $this->payload($session);
        $owner = CustomerChargingSession::query()->where('session_id', $session->getKey())->whereNull('settled_at')->first();
        if ($connection === null || $payload === null || $owner === null) {
            return;
        }
        $context = app(CurrentTenant::class)->get();
        $command = ChargerCommand::query()->create([
            'session_id' => $session->getKey(), 'charging_station_id' => $session->charging_station_id,
            'connector_id' => $session->connector_id, 'charge_point_identity' => $session->charge_point_identity,
            'type' => ChargerCommandType::RefreshStatus, 'ocpp_action' => 'TriggerMessage', 'state' => 'requested',
            'idempotency_key' => 'pending-start-status-'.$session->getKey().'-'.(clone $commands)->count(),
            'correlation_id' => $context->correlationId, 'actor_id' => $owner->subject_id,
            'reason_code' => 'prepaid.cancelled_start_status', 'payload' => $payload, 'secret_payload' => null,
            'expected_state' => ['connection_id' => $connection->connection_id, 'protocol' => $session->protocol],
            'expires_at' => now('UTC')->addSeconds(max(10, (int) config('services.ocpp_gateway.timeout_seconds', 20) + 5)),
        ]);
        app(StateTransitionRecorder::class)->record('command', (string) $command->getKey(), null, 'requested', 'pending_start_status_requested');
        app(OutboxRecorder::class)->record('charging.command.requested.v1', 'charger_command', (string) $command->getKey(), [
            'session_id' => (string) $session->getKey(), 'type' => 'refresh_status',
        ]);
        app(AuditRecorder::class)->record(new AuditEntry('charging.pending_start.status_requested', 'charging_session',
            (string) $session->getKey(), AuditResult::Succeeded, metadata: ['command_id' => (string) $command->getKey()]));
        DispatchChargerCommand::dispatch((string) $command->getKey(), new TenantJobEnvelope(
            jobId: (string) Str::ulid(), schemaVersion: 1, tenantId: $context->tenantId,
            actorType: ActorType::Service, actorId: null, correlationId: $context->correlationId,
            causationId: (string) $command->getKey(),
        ))->onQueue('charging')->afterCommit();
    }

    public function authorizes(ChargerCommand $command): bool
    {
        if ($command->type !== ChargerCommandType::RefreshStatus || $command->ocpp_action !== 'TriggerMessage'
            || $command->reason_code !== 'prepaid.cancelled_start_status' || $command->secret_payload !== null) {
            return false;
        }
        $session = ChargingSession::query()->find($command->session_id);
        if ($session === null || ! $this->eligible($session)
            || $command->tenant_id !== $session->tenant_id
            || $command->charging_station_id !== $session->charging_station_id
            || $command->connector_id !== $session->connector_id
            || $command->charge_point_identity !== $session->charge_point_identity
            || ($command->expected_state['protocol'] ?? null) !== $session->protocol) {
            return false;
        }
        $payload = $this->payload($session);
        if ($payload === null || Arr::sortRecursive($command->payload) !== Arr::sortRecursive($payload)) {
            return false;
        }
        $owner = CustomerChargingSession::query()->where('session_id', $session->getKey())->whereNull('settled_at')->first();
        $connection = $this->connection($session);

        return $owner !== null && $command->actor_id === $owner->subject_id && $connection !== null
            && ($command->expected_state['connection_id'] ?? null) === $connection->connection_id;
    }

    private function eligible(ChargingSession $session): bool
    {
        if (! config('features.pending_start_status_refresh') || ! in_array($session->cancellation_reason, PendingStartRecovery::CANCELLATION_REASONS, true)
            || ! in_array($session->state->value, ['requested', 'authorizing', 'authorized', 'starting'], true)
            || $session->started_at !== null || $session->protocol_transaction_id !== null
            || $session->meter_start_wh !== null || $session->energy_wh !== 0 || $session->start_deadline_at === null) {
            return false;
        }
        $start = ChargerCommand::query()->where('session_id', $session->getKey())->where('type', 'remote_start')->first();

        return $start !== null && $start->state->isTerminal()
            && $start->expires_at->max($session->start_deadline_at)->addMinute()->isPast();
    }

    private function connection(ChargingSession $session): ?StationConnection
    {
        $connection = StationConnection::query()->where('charging_station_id', $session->charging_station_id)->first();

        return $connection !== null && app(StationConnectionQuery::class)->status($connection->connected,
            $connection->last_seen_at->toIso8601String()) === 'online' ? $connection : null;
    }

    /** @return array<string, mixed>|null */
    private function payload(ChargingSession $session): ?array
    {
        $connector = app(ConnectorSnapshotQuery::class)->byId($session->connector_id);
        if ($connector === null || $connector->stationId !== $session->charging_station_id
            || $connector->chargePointIdentity !== $session->charge_point_identity || $connector->protocol !== $session->protocol) {
            return null;
        }

        return match ($session->protocol) {
            'ocpp1.6' => ['requested_message' => 'StatusNotification', 'connector_id' => $connector->connectorNumber],
            'ocpp2.0.1' => ['requested_message' => 'StatusNotification', 'evse' => [
                'id' => $connector->evseNumber, 'connector_id' => $connector->connectorNumber,
            ]],
            default => null,
        };
    }
}
