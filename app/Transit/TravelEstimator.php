<?php

namespace App\Transit;

use App\Location\Geo;
use App\Models\Place;
use App\Models\Trip;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * How long a door-to-door trip takes, from the best source available:
 *
 * 1. learned: the median of the owner's own trips between the same two
 *    places (their real pace and transfers), preferring trips at a similar
 *    time of day;
 * 2. planner: the local OpenTripPlanner, when configured;
 * 3. rough: straight-line distance at walking pace (short) or an average
 *    urban transit speed (longer), marked as rough.
 */
class TravelEstimator
{
    public function __construct(private readonly TripPlanner $planner) {}

    /**
     * @return array{minutes: int, source: string, detail: string, depart_at: CarbonImmutable|null}
     */
    public function estimate(User $user, float $fromLat, float $fromLon, float $toLat, float $toLon, ?CarbonImmutable $arriveBy): array
    {
        $learned = $this->learned($user, $fromLat, $fromLon, $toLat, $toLon, $arriveBy);
        $planned = $this->planner->plan($fromLat, $fromLon, $toLat, $toLon, $arriveBy);

        if ($learned !== null) {
            return [
                'minutes' => $learned['minutes'],
                'source' => 'learned',
                'detail' => "mediana de tus {$learned['trips']} trayectos anteriores"
                    .($planned !== null ? "; el planificador dice {$planned['minutes']} min ({$planned['summary']})" : ''),
                'depart_at' => $arriveBy?->subMinutes($learned['minutes']),
            ];
        }

        if ($planned !== null) {
            return [
                'minutes' => $planned['minutes'],
                'source' => 'planner',
                'detail' => $planned['summary'],
                'depart_at' => $arriveBy !== null ? $planned['depart_at'] : null,
            ];
        }

        $km = Geo::distance($fromLat, $fromLon, $toLat, $toLon) / 1000;
        // Streets aren't straight lines: ~1.3x the crow-flies distance.
        $minutes = $km <= 2.0
            ? (int) ceil($km * 1.3 / 4.5 * 60)
            : (int) ceil($km * 1.3 / (float) config('transit.rough_kmh', 18) * 60) + 10;

        return [
            'minutes' => max(1, $minutes),
            'source' => 'rough',
            'detail' => sprintf('estimación aproximada por distancia (%.1f km en línea recta)', $km),
            'depart_at' => $arriveBy?->subMinutes(max(1, $minutes)),
        ];
    }

    /**
     * @return array{minutes: int, trips: int}|null
     */
    private function learned(User $user, float $fromLat, float $fromLon, float $toLat, float $toLon, ?CarbonImmutable $arriveBy): ?array
    {
        $from = self::placeAt($user, $fromLat, $fromLon);
        $to = self::placeAt($user, $toLat, $toLon);

        if ($from === null || $to === null || $from->id === $to->id) {
            return null;
        }

        $trips = Trip::query()
            ->where('user_id', $user->id)
            ->where('from_place_id', $from->id)
            ->where('to_place_id', $to->id)
            // Ignore stretches that were really a gap in the data (phone off overnight).
            ->where('duration_seconds', '<=', (int) config('transit.max_learned_trip_minutes', 180) * 60)
            ->orderByDesc('departed_at')
            ->limit(50)
            ->get();

        if ($trips->count() < (int) config('transit.min_learned_trips', 2)) {
            return null;
        }

        // Prefer trips within two hours of the same time of day, if enough.
        if ($arriveBy !== null) {
            $timezone = (string) config('app.assistant_timezone');
            $hour = (int) $arriveBy->setTimezone($timezone)->format('G');
            $similar = $trips->filter(fn (Trip $t): bool => abs((int) $t->arrived_at->setTimezone($timezone)->format('G') - $hour) <= 2);

            if ($similar->count() >= (int) config('transit.min_learned_trips', 2)) {
                $trips = $similar;
            }
        }

        $durations = $trips->pluck('duration_seconds')->sort()->values()->all();
        $middle = intdiv(count($durations), 2);
        $median = count($durations) % 2 === 1 ? $durations[$middle] : ($durations[$middle - 1] + $durations[$middle]) / 2;

        return ['minutes' => (int) ceil($median / 60), 'trips' => count($durations)];
    }

    public static function placeAt(User $user, float $lat, float $lon): ?Place
    {
        $best = null;
        $bestDistance = INF;

        foreach (Place::query()->where('user_id', $user->id)->get() as $place) {
            $distance = Geo::distance($lat, $lon, $place->lat, $place->lon);

            if ($distance <= $place->radius_m && $distance < $bestDistance) {
                $best = $place;
                $bestDistance = $distance;
            }
        }

        return $best;
    }
}
