<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** @property CarbonImmutable $expires_at */
final class ChargingCompletionDelivery extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected $hidden = ['installation_hash'];

    protected function casts(): array
    {
        return ['attempts' => 'integer', 'available_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime', 'attempted_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime'];
    }
}
