<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Mutable per-collector bookkeeping (resume cursor and last run outcome).
 * Not part of the append-only memory.
 *
 * @property int $id
 * @property string $collector
 * @property string|null $cursor
 * @property CarbonImmutable|null $last_run_at
 * @property CarbonImmutable|null $last_success_at
 * @property string|null $last_error
 */
#[Fillable(['collector', 'cursor', 'last_run_at', 'last_success_at', 'last_error'])]
class CollectorCursor extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_run_at' => 'immutable_datetime',
            'last_success_at' => 'immutable_datetime',
        ];
    }
}
