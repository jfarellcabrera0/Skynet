<?php

namespace App\Observations;

use App\Models\Observation;

/**
 * Result of ObservationStore::record(): the current version of the subject
 * and whether this call wrote it.
 */
final readonly class RecordOutcome
{
    public function __construct(
        public Observation $observation,
        public bool $created,
    ) {}
}
