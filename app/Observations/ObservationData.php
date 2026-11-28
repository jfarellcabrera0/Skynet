<?php

namespace App\Observations;

use Carbon\CarbonImmutable;

/**
 * A fact a collector wants to record, before versioning and dedupe.
 */
final readonly class ObservationData
{
    /**
     * @param  string  $source  Collector name, e.g. calendar
     * @param  string  $kind  Type within the source, e.g. event
     * @param  string  $subjectKey  Stable identity of the thing across versions
     * @param  CarbonImmutable  $occurredAt  When the thing happens or happened
     * @param  array<string, mixed>  $payload  JSON-serialisable content
     */
    public function __construct(
        public string $source,
        public string $kind,
        public string $subjectKey,
        public CarbonImmutable $occurredAt,
        public array $payload,
    ) {}
}
