<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A node in the place graph: somewhere the owner stays.
 *
 * @property int $id
 * @property int $user_id
 * @property float $lat
 * @property float $lon
 * @property int $radius_m
 * @property string|null $name
 * @property string|null $name_source
 * @property string|null $category
 * @property string|null $address
 * @property string|null $ssid
 * @property CarbonImmutable $first_seen_at
 * @property CarbonImmutable $last_seen_at
 * @property int $visit_count
 * @property int $total_seconds
 */
#[Fillable(['user_id', 'lat', 'lon', 'radius_m', 'name', 'name_source', 'category', 'address', 'ssid', 'first_seen_at', 'last_seen_at', 'visit_count', 'total_seconds'])]
class Place extends Model
{
    protected static function booted(): void
    {
        static::deleting(function (): never {
            throw new \LogicException('Places are never deleted.');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lon' => 'float',
            'first_seen_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
        ];
    }

    /** Name for people: the owner's or geocoder's name, else coordinates. */
    public function label(): string
    {
        return $this->name ?? sprintf('Lugar sin nombre (%.4f, %.4f)', $this->lat, $this->lon);
    }
}
