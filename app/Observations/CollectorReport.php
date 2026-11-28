<?php

namespace App\Observations;

/**
 * Outcome of one collector run.
 */
final readonly class CollectorReport
{
    public function __construct(
        public string $collector,
        public int $created,
        public int $unchanged,
        public ?string $error = null,
    ) {}
}
