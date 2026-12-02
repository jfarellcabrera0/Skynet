<?php

namespace App\Jobs;

use App\DailyNotes\DailyNoteWriter;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Writes yesterday's daily note (and its place notes) into Skynet's vault.
 */
class WriteDailyNote implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public function __construct(public readonly ?string $date = null) {}

    public function handle(DailyNoteWriter $writer): void
    {
        $user = User::query()->first();

        if ($user === null) {
            return;
        }

        $timezone = (string) config('app.assistant_timezone');
        $day = $this->date !== null
            ? CarbonImmutable::parse($this->date, $timezone)
            : CarbonImmutable::now($timezone)->subDay();

        $writer->write($user, $day);
    }
}
