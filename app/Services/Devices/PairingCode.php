<?php

namespace App\Services\Devices;

use Carbon\CarbonImmutable;

/**
 * A freshly started pairing: the plain code (shown once, never stored) and
 * where the phone should send it.
 */
final readonly class PairingCode
{
    public function __construct(
        public string $code,
        public string $baseUrl,
        public CarbonImmutable $expiresAt,
    ) {}

    /** What the QR code holds; the Android apps parse this URI. */
    public function uri(): string
    {
        return 'skynet://pair?'.http_build_query(['url' => $this->baseUrl, 'code' => $this->code], '', '&', PHP_QUERY_RFC3986);
    }
}
