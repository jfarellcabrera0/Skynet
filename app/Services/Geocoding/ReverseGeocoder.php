<?php

namespace App\Services\Geocoding;

/**
 * Coordinates to a place name. Must be local (self-hosted Nominatim): the
 * owner's coordinates never leave the machine.
 */
interface ReverseGeocoder
{
    /**
     * @return array{name: string, category: string|null, address: string|null}|null null when unknown or unavailable
     */
    public function lookup(float $lat, float $lon): ?array;
}
