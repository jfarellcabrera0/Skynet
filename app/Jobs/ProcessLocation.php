<?php

namespace App\Jobs;

use App\Location\LocationProcessor;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Builds the place graph from the GPS buffer for the single owner.
 */
class ProcessLocation implements ShouldQueue
{
    use Queueable;

    public function handle(LocationProcessor $processor): void
    {
        $user = User::query()->first();

        if ($user !== null) {
            $processor->process($user);
        }
    }
}
