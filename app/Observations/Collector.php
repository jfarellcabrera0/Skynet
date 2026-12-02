<?php

namespace App\Observations;

use App\Models\User;

/**
 * A source of life-log facts (calendar, conversations, later location...).
 *
 * collect() returns what it saw since $cursor plus the cursor to resume from.
 * It may return facts it already returned before: the store deduplicates, so
 * window-based sources (the calendar) can simply re-read their window.
 *
 * Run modes: CollectorRunner runs every registered collector on the schedule
 * (regular fetch) and on demand (`php artisan observations:collect`). Push
 * sources (a phone posting location) write through ObservationStore directly.
 */
interface Collector
{
    /** Stable name, used as the observation source and the cursor key. */
    public function name(): string;

    public function collect(User $user, ?string $cursor): CollectorBatch;
}
