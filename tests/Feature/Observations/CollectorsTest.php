<?php

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Observation;
use App\Models\User;
use App\Observations\CollectorRunner;
use App\Observations\Collectors\CalendarCollector;
use App\Observations\Collectors\ConversationCollector;
use App\Services\Google\CalendarEventsReader;
use Illuminate\Support\Carbon;
use Tests\Support\FakeCalendarEventsReader;

/**
 * The two first life-log sources: calendar (rolling window, versioned by
 * Google id) and conversations (incremental by message id).
 */
function calendar_collector_with(array $events): FakeCalendarEventsReader
{
    $fake = new FakeCalendarEventsReader;
    $fake->handler = function () use (&$events): array {
        return $events;
    };
    app()->instance(CalendarEventsReader::class, $fake);

    return $fake;
}

function gcal_event(array $overrides = []): array
{
    return [
        'id' => 'evt1',
        'title' => 'Boda de Ana',
        'start' => '2026-12-20T12:00:00+01:00',
        'end' => '2026-12-20T23:00:00+01:00',
        'all_day' => false,
        'location' => 'Girona',
        ...$overrides,
    ];
}

it('reads the configured window from a day back to the horizon', function () {
    Carbon::setTestNow('2026-11-27T10:00:00+01:00');
    config(['app.assistant_timezone' => 'Europe/Madrid']);
    $fake = calendar_collector_with([]);

    app(CalendarCollector::class)->collect(User::factory()->create(), null);

    expect($fake->calls)->toBe([[
        '2026-11-26T10:00:00+01:00',
        '2027-01-26T10:00:00+01:00',
        250,
    ]]);
});

it('versions a moved event under the same Google id', function () {
    $user = User::factory()->create();
    $runner = app(CollectorRunner::class);

    calendar_collector_with([gcal_event()]);
    $runner->run(app(CalendarCollector::class), $user);
    $runner->run(app(CalendarCollector::class), $user);

    calendar_collector_with([gcal_event(['start' => '2026-12-21T12:00:00+01:00'])]);
    $runner->run(app(CalendarCollector::class), $user);

    $versions = Observation::query()->where('subject_key', 'gcal:evt1')->orderBy('id')->get();

    expect($versions)->toHaveCount(2)
        ->and($versions[1]->supersedes_id)->toBe($versions[0]->id)
        ->and($versions[1]->payload['start'])->toBe('2026-12-21T12:00:00+01:00')
        ->and($versions[0]->kind)->toBe('event');
});

it('falls back to a title and start hash when the event has no id', function () {
    $user = User::factory()->create();
    calendar_collector_with([gcal_event(['id' => null])]);

    app(CollectorRunner::class)->run(app(CalendarCollector::class), $user);

    expect(Observation::query()->value('subject_key'))->toStartWith('gcal-hash:');
});

it('copies only new messages on each run and keeps their tool trace', function () {
    $user = User::factory()->create();
    $conversation = Conversation::create(['session_id' => 'phone', 'user_id' => $user->id]);
    Message::create(['conversation_id' => $conversation->id, 'role' => 'user', 'content' => '¿Qué tengo hoy?']);
    Message::create([
        'conversation_id' => $conversation->id,
        'role' => 'assistant',
        'content' => 'Nada.',
        'tool_trace' => [['name' => 'listar_eventos_calendario']],
    ]);
    $runner = app(CollectorRunner::class);

    $first = $runner->run(app(ConversationCollector::class), $user);
    Message::create(['conversation_id' => $conversation->id, 'role' => 'user', 'content' => 'Gracias']);
    $second = $runner->run(app(ConversationCollector::class), $user);

    $assistant = Observation::query()->where('kind', 'assistant_message')->firstOrFail();

    expect($first->created)->toBe(2)
        ->and($second->created)->toBe(1)
        ->and($second->unchanged)->toBe(0)
        ->and($assistant->payload['session_id'])->toBe('phone')
        ->and($assistant->payload['tool_trace'])->toBe([['name' => 'listar_eventos_calendario']]);
});

it('ignores messages from another user', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $conversation = Conversation::create(['session_id' => 'x', 'user_id' => $other->id]);
    Message::create(['conversation_id' => $conversation->id, 'role' => 'user', 'content' => 'hola']);

    $batch = app(ConversationCollector::class)->collect($owner, null);

    expect($batch->observations)->toBe([])->and($batch->cursor)->toBeNull();
});
