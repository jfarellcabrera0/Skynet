<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Jobs\CheckForNotifications;
use App\Jobs\IndexObsidianNotes;
use App\Jobs\ProcessLocation;
use App\Jobs\ProcessReminders;
use App\Jobs\RunCollectors;
use App\Jobs\SendLeaveAlerts;
use App\Jobs\WriteDailyNote;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: '',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    // Fase 5 proactive notifications (Roadmap §12): dispatch the sweep job
    // every polling_interval_minutes. Laravel 13 has no Console Kernel — the
    // schedule lives here. Dev runtime requires BOTH processes for delivery:
    //   php artisan schedule:work   (scheduler dispatcher)
    //   php artisan queue:work      (drains the database queue)
    // Plus Reverb for realtime push: `php artisan reverb:start` needs the
    // `websockets` PECL extension (Reverb 1.x) — see config/reverb.php. Without
    // it the server won't boot, but offline tests (Event::fake) stay green.
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->job(new CheckForNotifications)
            ->everyFifteenMinutes();

        // Fase 5+ scheduled indexer: re-vectorize the local Obsidian vault on
        // the same 15-min tick. Incremental (hash-cheap) so cost stays flat.
        $schedule->job(new IndexObsidianNotes)
            ->everyFifteenMinutes();

        // Life-log sweep: every registered collector records what it sees
        // into the append-only observations table.
        $schedule->job(new RunCollectors)
            ->everyFifteenMinutes();

        // Calendar reminders: plan from the life log, send the due ones.
        $schedule->job(new ProcessReminders)
            ->everyFiveMinutes();

        // Place graph: closed stays in the GPS buffer become visits and
        // trips, then the used fixes are wiped.
        $schedule->job(new ProcessLocation)
            ->everyFifteenMinutes();

        // "Time to leave" pushes for upcoming events with a location.
        $schedule->job(new SendLeaveAlerts)
            ->everyFiveMinutes();

        // Nightly consolidation: yesterday's daily note into Skynet's vault.
        $schedule->job(new WriteDailyNote)
            ->dailyAt(sprintf('%02d:30', (int) config('daily_notes.hour', 3)))
            ->timezone((string) config('app.assistant_timezone'));
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
