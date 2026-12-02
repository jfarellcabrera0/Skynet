<?php

namespace App\Models;

use App\Observations\AppendOnlyViolation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A closed stay at a place. Append-only.
 *
 * @property int $id
 * @property int $user_id
 * @property int $place_id
 * @property CarbonImmutable $arrived_at
 * @property CarbonImmutable $departed_at
 * @property int $duration_seconds
 * @property int $point_count
 * @property string|null $ssid
 * @property-read Place $place
 */
#[Fillable(['user_id', 'place_id', 'arrived_at', 'departed_at', 'duration_seconds', 'point_count', 'ssid'])]
class Visit extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new AppendOnlyViolation('Visits are append-only.'));
        static::updating(fn (): never => throw new AppendOnlyViolation('Visits are append-only.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'arrived_at' => 'immutable_datetime',
            'departed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Place, $this>
     */
    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }
}
