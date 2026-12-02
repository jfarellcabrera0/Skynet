<?php

namespace App\Jobs;

use App\Models\User;
use App\Reminders\ReminderPlanner;
use App\Reminders\ReminderSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Plans reminders from the life log's calendar events, then sends the due
 * ones. Both steps are idempotent, so it runs every few minutes.
 */
class ProcessReminders implements ShouldQueue
{
    use Queueable;

    public function handle(ReminderPlanner $planner, ReminderSender $sender): void
    {
        $user = User::query()->first();

        if ($user === null) {
            return;
        }

        $planner->plan($user);
        $sender->sendDue($user);
    }
}
