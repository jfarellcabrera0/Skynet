<?php

namespace App\Jobs;

use App\Models\User;
use App\Observations\CollectorRegistry;
use App\Observations\CollectorRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Scheduled life-log sweep: runs every registered collector for the single
 * owner. Each collector is isolated by CollectorRunner, so one failing
 * source (e.g. Google disconnected) does not stop the rest.
 */
class RunCollectors implements ShouldQueue
{
    use Queueable;

    public function handle(CollectorRegistry $registry, CollectorRunner $runner): void
    {
        $user = User::query()->first();

        if ($user === null) {
            return;
        }

        foreach ($registry->all() as $collector) {
            $runner->run($collector, $user);
        }
    }
}
