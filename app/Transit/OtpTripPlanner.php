<?php

namespace App\Transit;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/**
 * OpenTripPlanner 2 adapter (GTFS GraphQL API, `plan` query), for a local
 * OTP loaded with the Catalonia OSM extract and the FGC, Rodalies, TMB and
 * AMB timetables. Plain Laravel Http, so Http::fake works. Any failure means
 * "no plan": the estimator falls back to learned trip times.
 *
 * Checked against a live OTP 2.7.0 (2026-11-28): the `plan` query returns
 * itineraries for this schema. Recheck it when bumping the OTP image.
 */
class OtpTripPlanner implements TripPlanner
{
    private const QUERY = <<<'GRAPHQL'
query Plan($from: InputCoordinates!, $to: InputCoordinates!, $date: String!, $time: String!, $arriveBy: Boolean!) {
  plan(from: $from, to: $to, date: $date, time: $time, arriveBy: $arriveBy, numItineraries: 3) {
    itineraries {
      startTime
      endTime
      legs { mode startTime endTime route { shortName } from { name } to { name } }
    }
  }
}
GRAPHQL;

    public function plan(float $fromLat, float $fromLon, float $toLat, float $toLon, ?CarbonImmutable $arriveBy): ?array
    {
        $timezone = (string) config('app.assistant_timezone');
        $at = ($arriveBy ?? CarbonImmutable::now())->setTimezone($timezone);

        try {
            $response = Http::connectTimeout(3)
                ->timeout((int) config('transit.otp.timeout', 15))
                ->acceptJson()
                ->post(rtrim((string) config('transit.otp.base_url'), '/').'/otp/gtfs/v1', [
                    'query' => self::QUERY,
                    'variables' => [
                        'from' => ['lat' => $fromLat, 'lon' => $fromLon],
                        'to' => ['lat' => $toLat, 'lon' => $toLon],
                        'date' => $at->format('Y-m-d'),
                        'time' => $at->format('H:i'),
                        'arriveBy' => $arriveBy !== null,
                    ],
                ]);
        } catch (\Throwable) {
            return null;
        }

        $itineraries = $response->json('data.plan.itineraries');

        if ($response->failed() || ! is_array($itineraries) || $itineraries === []) {
            return null;
        }

        // Arriving by a time: the latest departure that still makes it.
        usort($itineraries, fn (array $a, array $b): int => ($b['startTime'] ?? 0) <=> ($a['startTime'] ?? 0));
        $best = $itineraries[0];

        if (! is_numeric($best['startTime'] ?? null) || ! is_numeric($best['endTime'] ?? null)) {
            return null;
        }

        $depart = CarbonImmutable::createFromTimestampMsUTC((int) $best['startTime']);
        $minutes = (int) ceil(((int) $best['endTime'] - (int) $best['startTime']) / 60000);

        return [
            'minutes' => $minutes,
            'depart_at' => $depart,
            'summary' => self::summary(is_array($best['legs'] ?? null) ? $best['legs'] : []),
        ];
    }

    /**
     * "A pie 6 min → L3 → A pie 4 min"
     *
     * @param  array<int, mixed>  $legs
     */
    private static function summary(array $legs): string
    {
        $parts = [];

        foreach ($legs as $leg) {
            if (! is_array($leg)) {
                continue;
            }

            $minutes = is_numeric($leg['endTime'] ?? null) && is_numeric($leg['startTime'] ?? null)
                ? (int) round(((int) $leg['endTime'] - (int) $leg['startTime']) / 60000) : null;

            if (($leg['mode'] ?? '') === 'WALK') {
                $parts[] = 'a pie'.($minutes !== null ? " {$minutes} min" : '');

                continue;
            }

            $route = is_array($leg['route'] ?? null) && is_string($leg['route']['shortName'] ?? null) ? $leg['route']['shortName'] : (string) ($leg['mode'] ?? '');
            $from = is_array($leg['from'] ?? null) && is_string($leg['from']['name'] ?? null) ? ' desde '.$leg['from']['name'] : '';
            $parts[] = trim($route.$from);
        }

        return implode(' → ', $parts);
    }
}
