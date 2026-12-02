<?php

namespace App\Transit;

use App\Location\Geo;
use App\Models\LocationPoint;
use App\Models\Place;
use App\Models\User;
use App\Models\Visit;
use App\Reminders\RuleBasedEventClassifier;
use App\Services\Geocoding\ForwardGeocoder;

/**
 * Turns "casa", "la oficina", "41.39,2.17" or an address into coordinates:
 * a named place first, then raw coordinates, then the local geocoder.
 * Also knows where the owner is now.
 */
class DestinationResolver
{
    public function __construct(private readonly ForwardGeocoder $geocoder) {}

    /**
     * @return array{lat: float, lon: float, name: string}|null
     */
    public function resolve(User $user, string $text): ?array
    {
        $text = trim($text);

        if ($text === '') {
            return null;
        }

        if (preg_match('/^\s*(-?\d{1,2}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', $text, $m) === 1) {
            return ['lat' => (float) $m[1], 'lon' => (float) $m[2], 'name' => $text];
        }

        $place = $this->namedPlace($user, $text);

        if ($place !== null) {
            return ['lat' => $place->lat, 'lon' => $place->lon, 'name' => $place->label()];
        }

        return $this->geocoder->search($text);
    }

    /**
     * The latest fix if it's recent, else the place of the last visit.
     *
     * @return array{lat: float, lon: float, name: string}|null
     */
    public function current(User $user): ?array
    {
        $point = LocationPoint::query()->where('user_id', $user->id)->orderByDesc('recorded_at')->first();

        if ($point !== null && $point->recorded_at->greaterThan(now()->subMinutes((int) config('transit.current_location_max_age_minutes', 45)))) {
            $place = TravelEstimator::placeAt($user, $point->lat, $point->lon);

            return ['lat' => $point->lat, 'lon' => $point->lon, 'name' => $place?->label() ?? 'tu ubicación actual'];
        }

        $visit = Visit::query()->with('place')->where('user_id', $user->id)->orderByDesc('departed_at')->first();

        return $visit === null ? null : ['lat' => $visit->place->lat, 'lon' => $visit->place->lon, 'name' => $visit->place->label()];
    }

    private function namedPlace(User $user, string $text): ?Place
    {
        $wanted = self::normalise($text);

        foreach (Place::query()->where('user_id', $user->id)->whereNotNull('name')->orderByDesc('visit_count')->get() as $place) {
            $name = self::normalise((string) $place->name);

            if ($name !== '' && ($name === $wanted || str_contains($wanted, $name) || str_contains($name, $wanted))) {
                return $place;
            }
        }

        return null;
    }

    private static function normalise(string $text): string
    {
        $text = RuleBasedEventClassifier::fold($text);

        // "la oficina", "mi casa", "el gimnasio" → the bare name.
        return trim(preg_replace('/^(a |al |hasta |hacia )?(la |el |mi |los |las )?/u', '', $text) ?? $text);
    }

    public static function distanceM(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        return Geo::distance($lat1, $lon1, $lat2, $lon2);
    }
}
