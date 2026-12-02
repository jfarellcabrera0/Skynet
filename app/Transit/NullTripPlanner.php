<?php

namespace App\Transit;

use Carbon\CarbonImmutable;

/**
 * No OpenTripPlanner configured: estimates come from learned trip times.
 */
class NullTripPlanner implements TripPlanner
{
    public function plan(float $fromLat, float $fromLon, float $toLat, float $toLon, ?CarbonImmutable $arriveBy): ?array
    {
        return null;
    }
}
