<?php

namespace App\Console\Commands;

use App\DailyNotes\DailyNoteWriter;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class DailyNoteWrite extends Command
{
    protected $signature = 'daily-note:write {date? : YYYY-MM-DD; today when omitted}';

    protected $description = 'Write the daily note for a day into Skynet\'s vault now';

    public function handle(DailyNoteWriter $writer): int
    {
        $user = User::query()->first();

        if ($user === null) {
            $this->error('No user yet.');

            return self::FAILURE;
        }

        $timezone = (string) config('app.assistant_timezone');
        $date = $this->argument('date');
        $day = is_string($date) ? CarbonImmutable::parse($date, $timezone) : CarbonImmutable::now($timezone);

        $result = $writer->write($user, $day);

        $this->info("Wrote {$result['path']} and {$result['places']} place notes".($result['committed'] ? ', committed.' : '.'));

        return self::SUCCESS;
    }
}
