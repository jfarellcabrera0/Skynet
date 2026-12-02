<?php

use App\Jobs\RunCollectors;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Observation;
use App\Models\User;
use App\Observations\CollectorRegistry;
use App\Observations\CollectorRunner;
use App\Services\Google\CalendarEventsReader;
use App\Services\Google\GoogleTokenRefreshException;
use Illuminate\Console\Scheduling\Schedule;
use Tests\Support\FakeCalendarEventsReader;

/**
 * Wiring: registry contents, the scheduled sweep, the on-demand command and
 * the failure isolation of the sweep.
 */
it('registers the calendar and conversations collectors', function () {
    expect(app(CollectorRegistry::class)->names())->toBe(['calendar', 'conversations', 'gmail']);
});

it('schedules the collector sweep', function () {
    $this->artisan('list');

    $jobs = collect(app(Schedule::class)->events())
        ->map(fn ($event): string => (string) $event->description);

    expect($jobs)->toContain(RunCollectors::class);
});

it('keeps sweeping when one collector fails', function () {
    $user = User::factory()->create();
    $fake = new FakeCalendarEventsReader;
    $fake->handler = fn (): never => throw new GoogleTokenRefreshException('not connected');
    app()->instance(CalendarEventsReader::class, $fake);
    $conversation = Conversation::create(['session_id' => 's', 'user_id' => $user->id]);
    Message::create(['conversation_id' => $conversation->id, 'role' => 'user', 'content' => 'hola']);

    (new RunCollectors)->handle(app(CollectorRegistry::class), app(CollectorRunner::class));

    expect(Observation::query()->where('source', 'conversations')->count())->toBe(1);
});

it('runs one collector on demand and reports the counts', function () {
    User::factory()->create();
    app()->instance(CalendarEventsReader::class, new FakeCalendarEventsReader);

    $this->artisan('observations:collect', ['collector' => 'calendar'])
        ->expectsOutput('calendar: 0 new, 0 unchanged')
        ->assertSuccessful();
});

it('rejects an unknown collector name', function () {
    User::factory()->create();

    $this->artisan('observations:collect', ['collector' => 'nope'])->assertFailed();
});
