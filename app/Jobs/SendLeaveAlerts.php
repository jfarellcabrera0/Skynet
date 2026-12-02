<?php

namespace App\Jobs;

use App\Models\User;
use App\Transit\LeaveAlerts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendLeaveAlerts implements ShouldQueue
{
    use Queueable;

    public function handle(LeaveAlerts $alerts): void
    {
        $user = User::query()->first();

        if ($user !== null) {
            $alerts->run($user);
        }
    }
}
