<?php

namespace App\Models;

use App\Observations\AppendOnlyViolation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An edge of the place graph: from one visit to the next. Append-only.
 *
 * @property int $id
 * @property int $user_id
 * @property int $from_visit_id
 * @property int $to_visit_id
 * @property int $from_place_id
 * @property int $to_place_id
 * @property CarbonImmutable $departed_at
 * @property CarbonImmutable $arrived_at
 * @property int $duration_seconds
 * @property int $distance_m
 * @property string|null $mode
 * @property-read Place $fromPlace
 * @property-read Place $toPlace
 */
#[Fillable(['user_id', 'from_visit_id', 'to_visit_id', 'from_place_id', 'to_place_id', 'departed_at', 'arrived_at', 'duration_seconds', 'distance_m', 'mode'])]
class Trip extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new AppendOnlyViolation('Trips are append-only.'));
        static::updating(fn (): never => throw new AppendOnlyViolation('Trips are append-only.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'departed_at' => 'immutable_datetime',
            'arrived_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Place, $this>
     */
    public function fromPlace(): BelongsTo
    {
        return $this->belongsTo(Place::class, 'from_place_id');
    }

    /**
     * @return BelongsTo<Place, $this>
     */
    public function toPlace(): BelongsTo
    {
        return $this->belongsTo(Place::class, 'to_place_id');
    }
}
