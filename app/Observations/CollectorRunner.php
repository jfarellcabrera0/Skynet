<?php

namespace App\Observations;

use App\Models\CollectorCursor;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs one collector: resume from its cursor, record what it returns, then
 * save the new cursor. Never throws. A failure is stored on the cursor row
 * (and logged) so the other collectors in the same sweep still run, and the
 * cursor only advances after every observation was recorded.
 */
class CollectorRunner
{
    public function __construct(private readonly ObservationStore $store) {}

    public function run(Collector $collector, User $user): CollectorReport
    {
        $cursor = CollectorCursor::firstOrCreate(['collector' => $collector->name()]);
        $cursor->last_run_at = CarbonImmutable::now();

        $created = 0;
        $unchanged = 0;

        try {
            $batch = $collector->collect($user, $cursor->cursor);

            foreach ($batch->observations as $data) {
                $this->store->record($user, $data)->created ? $created++ : $unchanged++;
            }
        } catch (Throwable $e) {
            $error = mb_substr($e::class.': '.$e->getMessage(), 0, config('observations.error_char_cap'));
            $cursor->last_error = $error;
            $cursor->save();

            Log::warning('Collector failed', ['collector' => $collector->name(), 'error' => $error]);

            return new CollectorReport($collector->name(), $created, $unchanged, $error);
        }

        $cursor->cursor = $batch->cursor ?? $cursor->cursor;
        $cursor->last_success_at = $cursor->last_run_at;
        $cursor->last_error = null;
        $cursor->save();

        return new CollectorReport($collector->name(), $created, $unchanged);
    }
}
