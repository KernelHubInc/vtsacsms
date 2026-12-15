<?php

declare(strict_types=1);

namespace App\Modules\Charging\Application;

use App\Modules\Billing\Application\PrepaidWallet;
use App\Modules\Charging\Domain\Models\AuthorizationToken;
use App\Modules\Charging\Domain\Models\ChargeDetailRecord;
use App\Modules\Charging\Domain\Models\ChargerCommand;
use App\Modules\Charging\Domain\Models\ChargingSession;
use App\Modules\Charging\Domain\Models\ChargingSessionReview;
use App\Modules\Charging\Domain\Models\ChargingStateTransition;
use App\Modules\Charging\Domain\Models\ConnectorStatus;
use App\Modules\Charging\Domain\Models\CustomerChargingSession;
use App\Modules\Charging\Domain\Models\InboundOcppEvent;
use App\Modules\Charging\Domain\Models\MeterReading;
use App\Modules\Charging\Domain\Models\StationConnection;
use App\Modules\Notifications\Application\ChargingSummaryQueue;
use App\Modules\Tariffs\Application\RatingInput;
use App\Modules\Tariffs\Application\TariffEngine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final readonly class PrepaidChargingMonitor
{
    public function __construct(private PrepaidWallet $wallet, private ChargingSummaryQueue $summaries, private PostChargeIdle $idle) {}

    public function reconcile(string $sessionId): void
    {
        DB::transaction(function () use ($sessionId): void {
            $session = ChargingSession::query()->whereKey($sessionId)->lockForUpdate()->firstOrFail();
            $owner = CustomerChargingSession::query()->where('session_id', $sessionId)->lockForUpdate()->firstOrFail();
            app(PendingStartRecovery::class)->advance($session);
            if ($owner->settled_at !== null) {
                if ($owner->payment_state === 'captured' && $session->state->value === 'completed'
                    && $session->finalization_outcome === 'complete') {
                    $cdr = ChargeDetailRecord::query()->where('session_id', $sessionId)->where('state', 'finalized')->latest('version')->first();
                    if ($cdr !== null && $cdr->currency === 'PHP' && $cdr->total_minor !== null
                        && (int) $cdr->total_minor === (int) $session->final_cost_minor
                        && (int) $cdr->total_minor <= $owner->budget_minor) {
                        $this->recordSummary($session, $owner, $cdr);
                    }
                }

                return;
            }
            if ($this->cancelConfirmedIdleStart($session) || app(PendingStartRecovery::class)->confirmIsolation($session)) {
                $this->wallet->settle((string) $owner->subject_id, 'live', $sessionId, 0, $owner->payer_account_id);
                $owner->forceFill(['payment_state' => 'not_required', 'settled_at' => now('UTC')])->save();
                app(PendingStartRecovery::class)->advance($session);

                return;
            }
            app(PendingStartStatusRefresh::class)->request($session);
            $this->retryStoppedTimeReview($session);
            if ($session->failure_reason === 'prepaid_start_unconfirmed' || $session->state->value === 'review_required') {
                $owner->forceFill(['payment_state' => 'requires_action'])->save();
            }
            if ($session->state->value === 'stopping') {
                app(AutomaticStopRecovery::class)->recover($session);

                return;
            }
            if ($session->idle_connection_id !== null) {
                $this->idle->expireUnverified($session);
                $session->refresh();
            }
            if ($session->state->value === 'completed') {
                $cdr = ChargeDetailRecord::query()->where('session_id', $sessionId)->where('state', 'finalized')->latest('version')->first();
                if ($cdr === null || $cdr->total_minor === null || $cdr->currency !== 'PHP'
                    || $cdr->total_minor > $owner->budget_minor || $session->finalization_outcome !== 'complete') {
                    $owner->forceFill(['payment_state' => 'requires_action'])->save();

                    return;
                }
                $this->wallet->settle((string) $owner->subject_id, 'live', $sessionId, (int) $cdr->total_minor, $owner->payer_account_id);
                $owner->forceFill(['payment_state' => 'captured', 'settled_at' => now('UTC')])->save();
                $this->recordSummary($session, $owner, $cdr);

                return;
            }
            if (in_array($session->state->value, ['failed', 'cancelled', 'expired'], true) && $session->started_at === null) {
                $command = ChargerCommand::query()->where('session_id', $sessionId)->where('type', 'remote_start')->first();
                $definitive = $command !== null && ($command->state->value === 'rejected'
                    || ($command->dispatched_at === null && $command->state->isTerminal()));
                if ($definitive) {
                    $this->wallet->settle((string) $owner->subject_id, 'live', $sessionId, 0, $owner->payer_account_id);
                    $owner->forceFill(['payment_state' => 'not_required', 'settled_at' => now('UTC')])->save();
                } else {
                    $owner->forceFill(['payment_state' => 'requires_action'])->save();
                }

                return;
            }
            if (in_array($session->cancellation_reason, PendingStartRecovery::CANCELLATION_REASONS, true)
                && in_array($session->state->value, ['starting', 'charging', 'suspended_by_ev', 'suspended_by_evse'], true)) {
                $attempts = ChargerCommand::query()->where('session_id', $sessionId)->where('reason_code', 'driver.cancel_pending_start')->count();
                if ($session->protocol_transaction_id === null || $attempts >= 3) {
                    $owner->forceFill(['payment_state' => 'requires_action'])->save();
                } else {
                    app(RemoteStopService::class)->request($session, 'cancel-start-stop-'.$sessionId.'-'.$attempts, cancelPendingStart: true);
                }

                return;
            }
            if (! in_array($session->state->value, ['charging', 'suspended_by_ev', 'suspended_by_evse'], true) || $session->started_at === null) {
                return;
            }
            $latest = MeterReading::query()->where('session_id', $sessionId)->where('measurand', 'Energy.Active.Import.Register')
                ->where('unit', 'Wh')->whereNull('phase')->max('sampled_at');
            $lastAt = $latest === null ? $session->started_at : CarbonImmutable::parse($latest);
            $hasMeterEvidence = $latest !== null && ! $lastAt->isFuture();
            $stale = $lastAt->addSeconds((int) config('mobile_charging.meter_timeout_seconds'))->isPast();
            $components = $session->tariff_snapshot['components'] ?? [];
            if (is_array($components) && in_array('time', array_column($components, 'dimension'), true)) {
                $lastPower = MeterReading::query()->where('session_id', $sessionId)->where('measurand', 'Power.Active.Import')
                    ->where('unit', 'W')->whereNull('phase')->max('sampled_at');
                $powerAt = $lastPower === null ? $session->started_at : CarbonImmutable::parse($lastPower);
                $hasMeterEvidence = $hasMeterEvidence && $lastPower !== null && ! $powerAt->isFuture();
                $stale = $stale || $powerAt->addSeconds((int) config('mobile_charging.meter_timeout_seconds'))->isPast();
                $lastAt = $lastAt->min($powerAt);
            }
            $readingAge = max(0, (int) $lastAt->diffInSeconds(now('UTC')));
            $queueSeconds = 0;
            foreach (ChargerCommand::query()->where('charging_station_id', $session->charging_station_id)->whereNotNull('dispatched_at')
                ->latest('id')->limit(5)->get(['created_at', 'dispatched_at']) as $recent) {
                $queueSeconds = max($queueSeconds, min(300, (int) $recent->created_at->diffInSeconds($recent->dispatched_at)));
            }
            $bufferSeconds = max((int) config('mobile_charging.stop_buffer_seconds'),
                (int) config('services.ocpp_gateway.timeout_seconds', 20) + 10) + $readingAge + $queueSeconds;
            $futureEnergy = (int) $session->energy_wh + intdiv($session->connector_maximum_power_w * $bufferSeconds + 3599, 3600);
            $future = app(TariffEngine::class)->rate($session->tariff_snapshot, new RatingInput(
                $futureEnergy, (int) $session->duration_seconds + $bufferSeconds, (int) $session->parking_seconds,
                (int) $session->idle_seconds, $session->started_at, (int) $session->energy_flow_seconds + $bufferSeconds,
            ));
            $usagePriced = is_array($components) && array_intersect(['energy', 'time'], array_column($components, 'dimension')) !== [];
            $spendingCeiling = $owner->spending_ceiling_minor;
            if ($usagePriced && ! $stale && $session->failure_reason !== 'prepaid_start_unconfirmed'
                && $hasMeterEvidence && $session->protocol_transaction_id !== null
                && $spendingCeiling !== null && $owner->budget_minor < $spendingCeiling && $future->totalMinor >= $owner->budget_minor
                && $this->hasCurrentConnection($session, $lastAt)) {
                $target = min($spendingCeiling, max($future->totalMinor + 1, $owner->budget_minor + $owner->quote->budget_minor));
                $held = $this->wallet->extendReservation($owner->subject_id, $sessionId, $target, $owner->payer_account_id, $owner->vehicle_id);
                if ($held > $owner->budget_minor) {
                    $owner->update(['budget_minor' => $held]);
                }
            }

            if (! $stale && $session->failure_reason !== 'prepaid_start_unconfirmed' && (! $usagePriced || $future->totalMinor < $owner->budget_minor)) {
                return;
            }
            $attempts = ChargerCommand::query()->where('session_id', $sessionId)->where('idempotency_key', 'like', 'budget-stop-%')->count();
            if ($attempts >= max(1, (int) config('mobile_charging.stop_maximum_attempts', 3))) {
                app(AutomaticStopRecovery::class)->recover($session);

                return;
            }
            if ($session->protocol_transaction_id === null) {
                $owner->forceFill(['payment_state' => 'requires_action'])->save();

                return;
            }
            if ($attempts > 0 && ! app(AutomaticStopRecovery::class)->retryable($session)) {
                return;
            }
            // This service identity acts under the driver's recorded spending-limit consent.
            $result = app(RemoteStopService::class)->request($session, 'budget-stop-'.$sessionId.'-'.$attempts, true);
            app(StateTransitionRecorder::class)->record('command', (string) $result->command->getKey(), 'requested', 'requested',
                'prepaid_stop_forecast', ['budget_minor' => $owner->budget_minor, 'projected_cost_minor' => $future->totalMinor,
                    'lookahead_seconds' => $bufferSeconds, 'reading_age_seconds' => $readingAge, 'queue_delay_seconds' => $queueSeconds,
                    'stale_meter' => $stale]);
        });
    }

    private function retryStoppedTimeReview(ChargingSession $session): void
    {
        if ($session->state->value !== 'review_required' || $session->started_at === null || $session->stopped_at === null
            || $session->stopped_at->lt($session->started_at) || $session->meter_start_wh === null || $session->meter_stop_wh === null
            || $session->anomaly_flags !== [] || ($session->tariff_snapshot['time_basis'] ?? null) !== 'energy_flow'
            || ChargingSessionReview::query()->where('session_id', $session->getKey())->exists()) {
            return;
        }
        $cdr = ChargeDetailRecord::query()->where('session_id', $session->getKey())->latest('version')->first();
        if ($cdr === null || $cdr->state->value !== 'review_required') {
            return;
        }
        $cause = ChargingStateTransition::query()->where('aggregate_type', 'cdr')->where('aggregate_id', $cdr->getKey())
            ->where('to_state', 'review_required')->latest('id')->first();
        if ($cause?->reason !== 'cdr_blocking_anomaly' || ($cause->evidence['anomalies'] ?? []) !== ['missing_energy_flow_evidence']
            || ! app(EnergyFlowDuration::class)->measure($session)['complete']) {
            return;
        }
        // Re-run every quality gate; this is not a manual approval or a replacement tariff.
        app(ChargeDetailRecordGenerator::class)->generate($session);
        $session->refresh();
    }

    private function hasCurrentConnection(ChargingSession $session, CarbonImmutable $meteredAt): bool
    {
        $connection = app(StationConnectionQuery::class)->forStations([(string) $session->charging_station_id])[$session->charging_station_id] ?? null;

        return $connection !== null && $connection['status'] === 'online'
            && $meteredAt->gte(CarbonImmutable::parse($connection['connected_at']));
    }

    private function recordSummary(ChargingSession $session, CustomerChargingSession $owner, ChargeDetailRecord $cdr): void
    {
        $owner->loadMissing('quote');
        $target = $owner->quote->disclosure['target'] ?? [];
        $idle = $cdr->snapshot['post_charge_idle'] ?? null;
        $grace = $idle === null ? null : (int) ($cdr->snapshot['tariff_snapshot']['idle_grace_seconds'] ?? 0);
        $this->summaries->record((string) $session->getKey(), (string) $owner->subject_id, [
            'station' => (string) ($target['station_name'] ?? $session->charge_point_identity),
            'connector' => (string) ($target['connector_name'] ?? $session->connector_id),
            'started_at' => $session->started_at?->utc()->toISOString(),
            'stopped_at' => $session->stopped_at?->utc()->toISOString(),
            'energy_wh' => (int) $cdr->energy_wh,
            'duration_seconds' => (int) $cdr->duration_seconds,
            'amount_minor' => (int) $cdr->total_minor,
            'platform_fee_minor' => (int) ($cdr->snapshot['rating']['platform_fee_minor'] ?? 0),
            'platform_fee_tax_minor' => (int) ($cdr->snapshot['rating']['platform_fee_tax_minor'] ?? 0),
            'idle_fee_minor' => (int) ($idle['fee_minor'] ?? 0),
            'idle_grace_seconds' => $grace,
            'billable_idle_seconds' => max(0, (int) ($idle['rated_seconds'] ?? 0) - (int) $grace),
            'currency' => (string) $cdr->currency,
            'payment_method' => (string) ($owner->quote->disclosure['attribution']['payer'] ?? 'Prepaid wallet'),
        ]);
    }

    private function cancelConfirmedIdleStart(ChargingSession $session): bool
    {
        if (! in_array($session->cancellation_reason, PendingStartRecovery::CANCELLATION_REASONS, true)
            || ! in_array($session->state->value, ['requested', 'authorizing', 'authorized', 'starting'], true)
            || $session->started_at !== null || $session->protocol_transaction_id !== null
            || $session->meter_start_wh !== null || $session->energy_wh !== 0
            || $session->start_deadline_at === null) {
            return false;
        }
        $command = ChargerCommand::query()->where('session_id', $session->getKey())->where('type', 'remote_start')->first();
        if ($command === null || ! $command->state->isTerminal()) {
            return false;
        }
        // An elapsed deadline alone cannot prove the charger stayed idle. Allow time for queued evidence, too.
        $after = $command->expires_at->max($session->start_deadline_at)->addMinute();
        $signal = ConnectorStatus::query()->where('connector_id', $session->connector_id)->lockForUpdate()->first();
        $connection = StationConnection::query()->where('charging_station_id', $session->charging_station_id)->first();
        if ($after->isFuture() || $signal === null || $connection === null
            || $signal->status->value !== 'available' || $signal->reported_status !== 'available'
            || $signal->ocpp_connection_id !== $connection->connection_id
            || $signal->last_ocpp_event_at === null || $signal->last_ocpp_event_at->lte($after)
            || $signal->last_ocpp_event_at->isFuture() || $signal->last_ocpp_event_at->lt($connection->connected_at)
            || app(StationConnectionQuery::class)->status($connection->connected, $connection->last_seen_at->toIso8601String()) !== 'online'
            || MeterReading::query()->where('session_id', $session->getKey())->exists()
            || InboundOcppEvent::query()->where('aggregate_id', $session->charging_station_id)
                ->where('received_at', '>=', $session->requested_at)->where('outcome', '!=', 'processed')
                ->whereIn('event_type', ['gateway.ocpp.start_transaction.received.v1', 'gateway.ocpp.stop_transaction.received.v1',
                    'gateway.ocpp.transaction_event.received.v1', 'gateway.ocpp.meter_values.received.v1'])->exists()) {
            return false;
        }
        AuthorizationToken::query()->where('session_id', $session->getKey())->whereNull('revoked_at')
            ->update(['status' => 'revoked', 'revoked_at' => now('UTC')]);
        app(SessionLifecycleService::class)->cancel($session, 'customer_cancelled_after_idle_confirmation', [
            'command_id' => (string) $command->getKey(), 'command_state' => $command->state->value,
            'connection_id' => $connection->connection_id, 'idle_observed_at' => $signal->last_ocpp_event_at->toIso8601String(),
        ]);

        return true;
    }
}
