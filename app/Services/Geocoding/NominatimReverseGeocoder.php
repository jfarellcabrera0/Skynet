<?php

namespace App\Services\Geocoding;

use Illuminate\Support\Facades\Http;

/**
 * Self-hosted Nominatim (docker compose --profile geo) /reverse endpoint.
 * Plain Laravel Http, so Http::fake works. Any failure means "no name": a
 * place can always be named later.
 */
class NominatimReverseGeocoder implements ForwardGeocoder, ReverseGeocoder
{
    public function lookup(float $lat, float $lon): ?array
    {
        $base = rtrim((string) config('location.nominatim.base_url'), '/');

        try {
            $response = Http::connectTimeout(3)
                ->timeout((int) config('location.nominatim.timeout', 10))
                ->acceptJson()
                ->get($base.'/reverse', [
                    'format' => 'jsonv2',
                    'lat' => $lat,
                    'lon' => $lon,
                    'zoom' => 18,
                    'addressdetails' => 1,
                    'accept-language' => 'es',
                ]);
        } catch (\Throwable) {
            return null;
        }

        $data = $response->json();

        if ($response->failed() || ! is_array($data) || isset($data['error'])) {
            return null;
        }

        $address = is_array($data['address'] ?? null) ? $data['address'] : [];
        $road = $address['road'] ?? $address['pedestrian'] ?? null;
        $number = $address['house_number'] ?? null;
        $street = is_string($road) ? trim($road.' '.(is_string($number) ? $number : '')) : null;

        $name = is_string($data['name'] ?? null) && $data['name'] !== '' ? $data['name'] : $street;

        if (! is_string($name) || $name === '') {
            return null;
        }

        return [
            'name' => mb_substr($name, 0, 255),
            'category' => is_string($data['type'] ?? null) ? mb_substr($data['type'], 0, 64) : null,
            'address' => is_string($data['display_name'] ?? null) ? mb_substr($data['display_name'], 0, 500) : null,
        ];
    }

    public function search(string $query): ?array
    {
        $base = rtrim((string) config('location.nominatim.base_url'), '/');

        try {
            $response = Http::connectTimeout(3)
                ->timeout((int) config('location.nominatim.timeout', 10))
                ->acceptJson()
                ->get($base.'/search', ['format' => 'jsonv2', 'q' => mb_substr($query, 0, 200), 'limit' => 1, 'accept-language' => 'es']);
        } catch (\Throwable) {
            return null;
        }

        $hit = $response->json('0');

        if ($response->failed() || ! is_array($hit) || ! is_numeric($hit['lat'] ?? null) || ! is_numeric($hit['lon'] ?? null)) {
            return null;
        }

        return [
            'lat' => (float) $hit['lat'],
            'lon' => (float) $hit['lon'],
            'name' => is_string($hit['display_name'] ?? null) ? mb_substr($hit['display_name'], 0, 255) : $query,
        ];
    }
}
