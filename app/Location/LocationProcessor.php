<?php

namespace App\Location;

use App\Models\LocationPoint;
use App\Models\Place;
use App\Models\Trip;
use App\Models\User;
use App\Models\Visit;
use App\Services\Geocoding\ReverseGeocoder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Turns the GPS buffer into the place graph, then wipes what it used.
 *
 * Each closed stay becomes a visit to a place (an existing one when the stay
 * falls inside it, else a new one, named by the local geocoder when there is
 * one) and a trip from the previous visit. Fixes before the unresolved tail
 * are deleted: the buffer is working input, not memory.
 */
class LocationProcessor
{
    public function __construct(private readonly ReverseGeocoder $geocoder) {}

    /**
     * @return array{visits: int, trips: int, places: int, wiped: int, kept: int}
     */
    public function process(User $user): array
    {
        /** @var list<LocationPoint> $points */
        $points = LocationPoint::query()
            ->where('user_id', $user->id)
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->limit((int) config('location.process_batch', 20000))
            ->get()
            ->all();

        $detector = new StayDetector(
            (int) config('location.stay_radius_m', 100),
            (int) config('location.min_stay_minutes', 8) * 60,
        );

        $result = $detector->detect($points);
        $summary = ['visits' => 0, 'trips' => 0, 'places' => 0, 'wiped' => 0, 'kept' => count($points) - $result['tail']];

        DB::transaction(function () use ($user, $points, $result, &$summary): void {
            foreach ($result['stays'] as $stay) {
                $this->record($user, $stay, $summary);
            }

            $consumed = array_map(fn (LocationPoint $p): int => $p->id, array_slice($points, 0, $result['tail']));

            foreach (array_chunk($consumed, 500) as $ids) {
                $summary['wiped'] += LocationPoint::query()->whereIn('id', $ids)->delete();
            }
        });

        return $summary;
    }

    /**
     * @param  array{arrived: CarbonImmutable, departed: CarbonImmutable, lat: float, lon: float, points: int, ssid: string|null}  $stay
     * @param  array{visits: int, trips: int, places: int, wiped: int, kept: int}  $summary
     */
    private function record(User $user, array $stay, array &$summary): void
    {
        $exists = Visit::query()->where('user_id', $user->id)->where('arrived_at', $stay['arrived']->utc())->exists();

        if ($exists) {
            return;
        }

        $place = $this->placeFor($user, $stay, $summary);
        $duration = $stay['departed']->getTimestamp() - $stay['arrived']->getTimestamp();

        $previous = Visit::query()
            ->where('user_id', $user->id)
            ->where('departed_at', '<=', $stay['arrived']->utc())
            ->orderByDesc('departed_at')
            ->first();

        $visit = Visit::create([
            'user_id' => $user->id,
            'place_id' => $place->id,
            'arrived_at' => $stay['arrived']->utc(),
            'departed_at' => $stay['departed']->utc(),
            'duration_seconds' => $duration,
            'point_count' => min($stay['points'], 65535),
            'ssid' => $stay['ssid'],
        ]);
        $summary['visits']++;

        $place->visit_count++;
        $place->total_seconds += $duration;
        $place->last_seen_at = $stay['departed']->utc();
        $place->ssid ??= $stay['ssid'];
        $place->save();

        if ($previous === null || $previous->place_id === $place->id) {
            return;
        }

        $from = Place::query()->findOrFail($previous->place_id);

        Trip::create([
            'user_id' => $user->id,
            'from_visit_id' => $previous->id,
            'to_visit_id' => $visit->id,
            'from_place_id' => $from->id,
            'to_place_id' => $place->id,
            'departed_at' => $previous->departed_at,
            'arrived_at' => $visit->arrived_at,
            'duration_seconds' => max(0, $visit->arrived_at->getTimestamp() - $previous->departed_at->getTimestamp()),
            'distance_m' => (int) round(Geo::distance($from->lat, $from->lon, $place->lat, $place->lon)),
        ]);
        $summary['trips']++;
    }

    /**
     * @param  array{arrived: CarbonImmutable, departed: CarbonImmutable, lat: float, lon: float, points: int, ssid: string|null}  $stay
     * @param  array{visits: int, trips: int, places: int, wiped: int, kept: int}  $summary
     */
    private function placeFor(User $user, array $stay, array &$summary): Place
    {
        $nearest = null;
        $nearestDistance = INF;

        foreach (Place::query()->where('user_id', $user->id)->get() as $place) {
            $distance = Geo::distance($stay['lat'], $stay['lon'], $place->lat, $place->lon);

            if ($distance <= $place->radius_m && $distance < $nearestDistance) {
                $nearest = $place;
                $nearestDistance = $distance;
            }
        }

        if ($nearest !== null) {
            return $nearest;
        }

        $named = $this->geocoder->lookup($stay['lat'], $stay['lon']);
        $summary['places']++;

        return Place::create([
            'user_id' => $user->id,
            'lat' => round($stay['lat'], 6),
            'lon' => round($stay['lon'], 6),
            'radius_m' => (int) config('location.place_radius_m', 120),
            'name' => $named['name'] ?? null,
            'name_source' => $named === null ? null : 'geocoder',
            'category' => $named['category'] ?? null,
            'address' => $named['address'] ?? null,
            'ssid' => $stay['ssid'],
            'first_seen_at' => $stay['arrived']->utc(),
            'last_seen_at' => $stay['arrived']->utc(),
        ]);
    }
}
