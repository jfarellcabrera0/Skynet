<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Reminders\ReminderPlanner;
use App\Reminders\ReminderSender;
use Illuminate\Console\Command;

/**
 * Plans and sends reminders now, instead of waiting for the scheduler.
 */
class RemindersRun extends Command
{
    protected $signature = 'reminders:run';

    protected $description = 'Plan calendar reminders and send the ones that are due';

    public function handle(ReminderPlanner $planner, ReminderSender $sender): int
    {
        $user = User::query()->first();

        if ($user === null) {
            $this->error('No user yet.');

            return self::FAILURE;
        }

        $planned = $planner->plan($user);
        $sent = $sender->sendDue($user);

        $this->info("Planned {$planned['created']} new, superseded {$planned['superseded']}.");
        $this->info("Sent {$sent['sent']}, cancelled {$sent['cancelled']}, waiting for a moved event {$sent['waiting']}.");

        return self::SUCCESS;
    }
}
