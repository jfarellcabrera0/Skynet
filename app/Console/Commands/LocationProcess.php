<?php

namespace App\Console\Commands;

use App\Location\LocationProcessor;
use App\Models\User;
use Illuminate\Console\Command;

class LocationProcess extends Command
{
    protected $signature = 'location:process';

    protected $description = 'Turn buffered GPS fixes into visits, places and trips now';

    public function handle(LocationProcessor $processor): int
    {
        $user = User::query()->first();

        if ($user === null) {
            $this->error('No user yet.');

            return self::FAILURE;
        }

        $r = $processor->process($user);

        $this->info("{$r['visits']} visits, {$r['trips']} trips, {$r['places']} new places; wiped {$r['wiped']} fixes, kept {$r['kept']}.");

        return self::SUCCESS;
    }
}
