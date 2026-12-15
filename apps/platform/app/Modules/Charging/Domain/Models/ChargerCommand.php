<?php

declare(strict_types=1);

namespace App\Modules\Charging\Domain\Models;

use App\Modules\Charging\Domain\ChargerCommandState;
use App\Modules\Charging\Domain\ChargerCommandType;
use App\Modules\Tenancy\Infrastructure\Eloquent\BelongsToTenant;
use Carbon\CarbonImmutable;
use Database\Factories\Modules\Charging\Domain\Models\ChargerCommandFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string|null $session_id
 * @property string $charging_station_id
 * @property string|null $connector_id
 * @property string $charge_point_identity
 * @property ChargerCommandType $type
 * @property string $ocpp_action
 * @property ChargerCommandState $state
 * @property string $idempotency_key
 * @property string $correlation_id
 * @property string $actor_id
 * @property string $reason_code
 * @property array<string, mixed> $payload
 * @property array<string, mixed>|null $secret_payload
 * @property array<string, mixed> $expected_state
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $dispatched_at
 * @property CarbonImmutable|null $acknowledged_at
 * @property string|null $error_code
 * @property string|null $error_message
 */
final class ChargerCommand extends Model
{
    /** @use HasFactory<ChargerCommandFactory> */
    use BelongsToTenant, HasFactory, HasUlids;

    protected $table = 'charging_commands';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'type' => ChargerCommandType::class,
            'state' => ChargerCommandState::class,
            'payload' => 'array',
            'secret_payload' => 'encrypted:array',
            'expected_state' => 'array',
            'expires_at' => 'immutable_datetime',
            'dispatched_at' => 'immutable_datetime',
            'acknowledged_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<ChargingSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(ChargingSession::class, 'session_id');
    }

    /** @return HasMany<ChargingStateTransition, $this> */
    public function recoveryTransitions(): HasMany
    {
        return $this->hasMany(ChargingStateTransition::class, 'aggregate_id')->where('aggregate_type', 'recovery');
    }

    public function targetsTransaction(ChargingSession $session): bool
    {
        $transaction = $this->payload['transaction_id'] ?? null;

        return $this->type === ChargerCommandType::RemoteStop
            && $this->tenant_id === $session->tenant_id
            && $this->session_id === (string) $session->getKey()
            && $this->charging_station_id === $session->charging_station_id
            && $this->connector_id === $session->connector_id
            && $this->charge_point_identity === $session->charge_point_identity
            && $this->ocpp_action === ($session->protocol === 'ocpp1.6' ? 'RemoteStopTransaction' : 'RequestStopTransaction')
            && (is_int($transaction) || is_string($transaction))
            && $session->protocol_transaction_id !== null
            && (string) $transaction === $session->protocol_transaction_id;
    }
}
