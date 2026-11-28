<?php

namespace App\Transit;

use Carbon\CarbonImmutable;

/**
 * Door-to-door public transport routing (self-hosted OpenTripPlanner).
 */
interface TripPlanner
{
    /**
     * Best itinerary arriving by $arriveBy (or leaving now when null).
     *
     * @return array{minutes: int, depart_at: CarbonImmutable, summary: string}|null null when unavailable or no route
     */
    public function plan(float $fromLat, float $fromLon, float $toLat, float $toLon, ?CarbonImmutable $arriveBy): ?array;
}
