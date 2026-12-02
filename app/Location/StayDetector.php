<?php

namespace App\Location;

use App\Models\LocationPoint;
use Carbon\CarbonImmutable;

/**
 * Stay-point detection over time-ordered GPS fixes.
 *
 * From an anchor fix, extend while the next fixes stay within `radius_m` of
 * it. If the phone then leaves and the stay lasted at least `min_stay`, it is
 * a closed stay. A stay the phone hasn't left yet is not closed: those fixes
 * (the "tail") stay in the buffer for the next run.
 */
final class StayDetector
{
    public function __construct(
        private readonly int $radiusM,
        private readonly int $minStaySeconds,
    ) {}

    /**
     * @param  list<LocationPoint>  $points  ordered by recorded_at
     * @return array{stays: list<array{arrived: CarbonImmutable, departed: CarbonImmutable, lat: float, lon: float, points: int, ssid: string|null}>, tail: int}
     *                                                                                                                                                           tail = index of the first fix to keep
     */
    public function detect(array $points): array
    {
        $count = count($points);
        $stays = [];
        $i = 0;

        while ($i < $count) {
            $anchor = $points[$i];
            $j = $i + 1;

            while ($j < $count && Geo::distance($anchor->lat, $anchor->lon, $points[$j]->lat, $points[$j]->lon) <= $this->radiusM) {
                $j++;
            }

            if ($j === $count) {
                // Still within the anchor's radius at the newest fix: maybe
                // an ongoing stay. Keep it for the next run.
                break;
            }

            $duration = $points[$j - 1]->recorded_at->getTimestamp() - $anchor->recorded_at->getTimestamp();

            if ($duration >= $this->minStaySeconds) {
                $stays[] = self::stay(array_slice($points, $i, $j - $i));
                $i = $j;
            } else {
                $i++;
            }
        }

        return ['stays' => $stays, 'tail' => $i];
    }

    /**
     * @param  list<LocationPoint>  $points
     * @return array{arrived: CarbonImmutable, departed: CarbonImmutable, lat: float, lon: float, points: int, ssid: string|null}
     */
    private static function stay(array $points): array
    {
        $lat = array_sum(array_map(fn (LocationPoint $p): float => $p->lat, $points)) / count($points);
        $lon = array_sum(array_map(fn (LocationPoint $p): float => $p->lon, $points)) / count($points);

        $ssids = array_filter(array_map(fn (LocationPoint $p): ?string => $p->ssid, $points));
        $ssid = null;

        if ($ssids !== []) {
            $counts = array_count_values($ssids);
            arsort($counts);
            $ssid = (string) array_key_first($counts);
        }

        return [
            'arrived' => $points[0]->recorded_at,
            'departed' => $points[count($points) - 1]->recorded_at,
            'lat' => $lat,
            'lon' => $lon,
            'points' => count($points),
            'ssid' => $ssid,
        ];
    }
}
