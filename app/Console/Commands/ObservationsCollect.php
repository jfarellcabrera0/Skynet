<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Observations\CollectorRegistry;
use App\Observations\CollectorRunner;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * On-demand life-log collection: run one collector, or all of them, now.
 */
class ObservationsCollect extends Command
{
    protected $signature = 'observations:collect {collector? : Collector name; all when omitted}';

    protected $description = 'Run life-log collectors now and record what they see';

    public function handle(CollectorRegistry $registry, CollectorRunner $runner): int
    {
        $user = User::query()->first();

        if ($user === null) {
            $this->error('No user yet: connect Google first.');

            return self::FAILURE;
        }

        $name = $this->argument('collector');

        try {
            $collectors = is_string($name) ? [$registry->get($name)] : $registry->all();
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage().' Known: '.implode(', ', $registry->names()));

            return self::FAILURE;
        }

        $failed = false;

        foreach ($collectors as $collector) {
            $report = $runner->run($collector, $user);

            if ($report->error !== null) {
                $failed = true;
                $this->error("{$report->collector}: {$report->error}");

                continue;
            }

            $this->info("{$report->collector}: {$report->created} new, {$report->unchanged} unchanged");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
