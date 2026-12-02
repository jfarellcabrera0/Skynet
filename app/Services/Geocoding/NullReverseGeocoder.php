<?php

namespace App\Services\Geocoding;

/**
 * No local geocoder configured: places stay unnamed until the owner names them.
 */
class NullReverseGeocoder implements ForwardGeocoder, ReverseGeocoder
{
    public function lookup(float $lat, float $lon): ?array
    {
        return null;
    }

    public function search(string $query): ?array
    {
        return null;
    }
}
