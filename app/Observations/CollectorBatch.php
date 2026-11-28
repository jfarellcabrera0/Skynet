<?php

namespace App\Observations;

/**
 * What one collector run saw, and where the next run should resume.
 */
final readonly class CollectorBatch
{
    /**
     * @param  list<ObservationData>  $observations
     * @param  string|null  $cursor  Opaque resume point; null keeps none
     */
    public function __construct(
        public array $observations,
        public ?string $cursor = null,
    ) {}
}
