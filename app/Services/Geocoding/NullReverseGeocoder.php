<?php

namespace App\Services\Geocoding;

/**
 * No local geocoder configured: places stay unnamed until the owner names them.
 */
class NullReverseGeocoder implements ReverseGeocoder
{
    public function lookup(float $lat, float $lon): ?array
    {
        return null;
    }
}
