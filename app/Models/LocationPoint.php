<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One raw GPS fix in the temporary buffer (see the migration).
 *
 * @property int $id
 * @property int $user_id
 * @property CarbonImmutable $recorded_at
 * @property float $lat
 * @property float $lon
 * @property int|null $accuracy_m
 * @property int|null $altitude_m
 * @property int|null $speed_kmh
 * @property int|null $battery
 * @property string|null $connection
 * @property string|null $ssid
 * @property string|null $device
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['user_id', 'recorded_at', 'lat', 'lon', 'accuracy_m', 'altitude_m', 'speed_kmh', 'battery', 'connection', 'ssid', 'device'])]
class LocationPoint extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'recorded_at' => 'immutable_datetime',
            'lat' => 'float',
            'lon' => 'float',
            'created_at' => 'immutable_datetime',
        ];
    }
}
