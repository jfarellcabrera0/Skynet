<?php

namespace App\Services\Geocoding;

/**
 * Text to coordinates ("Carrer de Mallorca 401, Barcelona"). Local only, like
 * ReverseGeocoder: the destination text never leaves the machine.
 */
interface ForwardGeocoder
{
    /**
     * @return array{lat: float, lon: float, name: string}|null
     */
    public function search(string $query): ?array;
}
