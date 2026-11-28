<?php

use App\Events\NotificationCreated;
use App\Jobs\ProcessReminders;
use App\Models\EventClassification;
use App\Models\Notification;
use App\Models\Observation;
use App\Models\Reminder;
use App\Models\User;
use App\Observations\Collectors\CalendarCollector;
use App\Observations\ObservationData;
use App\Observations\ObservationStore;
use App\Reminders\EventCategory;
use App\Reminders\EventClassifier;
use App\Reminders\ModelEventClassifier;
use App\Reminders\ReminderPlanner;
use App\Reminders\ReminderSender;
use App\Reminders\RuleBasedEventClassifier;
use App\Services\Brain\ChatModel;
use App\Services\Google\CalendarEventsReader;
use App\Services\Google\GoogleTokenRefreshException;
use App\Tools\ToolRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Tests\Support\FakeCalendarEventsReader;

beforeEach(function () {
    config(['app.assistant_timezone' => 'Europe/Madrid', 'reminders.send_hour' => 9]);
    CarbonImmutable::setTestNow('2026-12-01T10:00:00+01:00');
    $this->user = User::factory()->create();
    $this->calendar = new FakeCalendarEventsReader;
    app()->instance(CalendarEventsReader::class, $this->calendar);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function calendar_observation(User $user, array $overrides = []): Observation
{
    $event = [
        'id' => 'evt1',
        'title' => 'Boda de Ana',
        'start' => '2027-01-09T17:00:00+01:00',
        'end' => '2027-01-09T23:00:00+01:00',
        'all_day' => false,
        'location' => 'Masia Can Ribas',
        ...$overrides,
    ];

    return app(ObservationStore::class)->record($user, new ObservationData(
        source: CalendarCollector::NAME,
        kind: 'event',
        subjectKey: 'gcal:'.$event['id'],
        occurredAt: CarbonImmutable::parse($event['start'], 'Europe/Madrid'),
        payload: $event,
    ))->observation;
}

function pending_days(): array
{
    return Reminder::query()->where('status', Reminder::PENDING)->orderByDesc('days_before')->pluck('days_before')->all();
}

it('classifies titles with the keyword rules', function (string $title, EventCategory $expected) {
    expect(RuleBasedEventClassifier::categoryFor($title))->toBe($expected);
})->with([
    ['Boda de Ana', EventCategory::Celebration],
    ['Vuelo a Lisboa', EventCategory::Trip],
    ['Dentista', EventCategory::Medical],
    ['Cena de cumpleaños de Marta', EventCategory::Birthday],
    ['Examen de conducir', EventCategory::Important],
    ['Sync semanal', EventCategory::Routine],
    ['Recoger el capó', EventCategory::Routine],
]);

it('schedules the category defaults at the send hour, once per event version', function () {
    $event = calendar_observation($this->user);

    app(ReminderPlanner::class)->plan($this->user);
    app(ReminderPlanner::class)->plan($this->user);

    expect(pending_days())->toBe([30, 7, 1])
        ->and(EventClassification::query()->count())->toBe(1)
        ->and(EventClassification::query()->first()->category)->toBe('celebracion');

    $thirty = Reminder::query()->where('days_before', 30)->first();

    expect($thirty->remind_at->setTimezone('Europe/Madrid')->format('Y-m-d H:i'))->toBe('2026-12-10 09:00')
        ->and($thirty->observation_id)->toBe($event->id)
        ->and($thirty->body)->toContain('Faltan 30 días')
        ->and($thirty->body)->toContain('Masia Can Ribas')
        ->and($thirty->body)->toContain('regalo');
});

it('skips reminder times that have already passed', function () {
    calendar_observation($this->user, ['start' => '2026-12-05T17:00:00+01:00']);

    app(ReminderPlanner::class)->plan($this->user);

    // 30 and 7 days before are in the past; only "mañana" remains.
    expect(pending_days())->toBe([1]);
});

it('does not remind about routine events', function () {
    calendar_observation($this->user, ['title' => 'Sync semanal']);

    app(ReminderPlanner::class)->plan($this->user);

    expect(Reminder::query()->count())->toBe(0);
});

it('replaces the schedule when the event moves, without deleting anything', function () {
    calendar_observation($this->user);
    app(ReminderPlanner::class)->plan($this->user);

    calendar_observation($this->user, ['start' => '2027-01-16T17:00:00+01:00']);
    app(ReminderPlanner::class)->plan($this->user);

    expect(Reminder::query()->count())->toBe(6)
        ->and(Reminder::query()->where('status', Reminder::SUPERSEDED)->count())->toBe(3)
        ->and(Reminder::query()->where('status', Reminder::PENDING)->where('days_before', 30)->first()
            ->remind_at->setTimezone('Europe/Madrid')->format('Y-m-d'))->toBe('2026-12-17');
});

it('follows the owner rule from configurar_avisos over the defaults', function () {
    calendar_observation($this->user);
    app(ReminderPlanner::class)->plan($this->user);

    $result = app(ToolRegistry::class)->get('configurar_avisos')->execute(['patron' => 'boda', 'dias_antes' => [21, 2]]);

    expect($result['status'])->toBe('saved')
        ->and($result['dias_antes'])->toBe([21, 2])
        ->and(pending_days())->toBe([21, 2]);
});

it('matches rules by category too, and an empty rule turns reminders off', function () {
    calendar_observation($this->user, ['title' => 'Dentista']);
    app(ToolRegistry::class)->get('configurar_avisos')->execute(['patron' => 'medico', 'dias_antes' => [3]]);

    expect(pending_days())->toBe([3]);

    app(ToolRegistry::class)->get('configurar_avisos')->execute(['patron' => 'dentista', 'dias_antes' => []]);

    expect(pending_days())->toBe([]);
});

it('rejects invalid configurar_avisos arguments', function (array $args) {
    app(ToolRegistry::class)->get('configurar_avisos')->execute($args);
})->with([
    [['patron' => '', 'dias_antes' => [1]]],
    [['patron' => 'boda', 'dias_antes' => [-1]]],
    [['patron' => 'boda', 'dias_antes' => [1.5]]],
    [['patron' => 'boda', 'dias_antes' => [1, 2, 3, 4, 5, 6]]],
])->throws(InvalidArgumentException::class);

it('sends a due reminder as a notification once', function () {
    Event::fake([NotificationCreated::class]);
    calendar_observation($this->user);
    app(ReminderPlanner::class)->plan($this->user);
    $this->calendar->handler = fn (): array => [[
        'id' => 'evt1', 'title' => 'Boda de Ana', 'start' => '2027-01-09T17:00:00+01:00',
        'end' => null, 'all_day' => false, 'location' => null,
    ]];

    CarbonImmutable::setTestNow('2026-12-10T09:01:00+01:00');
    $first = app(ReminderSender::class)->sendDue($this->user);
    $second = app(ReminderSender::class)->sendDue($this->user);

    expect($first['sent'])->toBe(1)
        ->and($second['sent'])->toBe(0)
        ->and(Notification::query()->where('type', 'event_reminder')->count())->toBe(1)
        ->and(Reminder::query()->where('days_before', 30)->first()->status)->toBe(Reminder::SENT);

    Event::assertDispatched(NotificationCreated::class, fn (NotificationCreated $e): bool => $e->payload['title'] === 'Boda de Ana'
        && str_contains($e->payload['body'], 'Faltan 30 días'));
});

it('cancels reminders of an event that disappeared and records the cancellation', function () {
    Event::fake([NotificationCreated::class]);
    calendar_observation($this->user);
    app(ReminderPlanner::class)->plan($this->user);
    $this->calendar->handler = fn (): array => [];

    CarbonImmutable::setTestNow('2026-12-10T09:01:00+01:00');
    $result = app(ReminderSender::class)->sendDue($this->user);

    expect($result['cancelled'])->toBe(1)
        ->and(Reminder::query()->where('status', Reminder::CANCELLED)->count())->toBe(3)
        ->and(Observation::query()->where('kind', 'event_cancelled')->count())->toBe(1);

    Event::assertNotDispatched(NotificationCreated::class);

    // The planner leaves a cancelled event alone.
    app(ReminderPlanner::class)->plan($this->user);

    expect(pending_days())->toBe([]);
});

it('waits when the event moved and sends anyway when the calendar is unreachable', function () {
    Event::fake([NotificationCreated::class]);
    calendar_observation($this->user);
    app(ReminderPlanner::class)->plan($this->user);
    CarbonImmutable::setTestNow('2026-12-10T09:01:00+01:00');

    $this->calendar->handler = fn (): array => [[
        'id' => 'evt1', 'title' => 'Boda de Ana', 'start' => '2027-01-16T17:00:00+01:00',
        'end' => null, 'all_day' => false, 'location' => null,
    ]];

    expect(app(ReminderSender::class)->sendDue($this->user)['waiting'])->toBe(1);

    $this->calendar->handler = fn () => throw new GoogleTokenRefreshException('not connected');

    expect(app(ReminderSender::class)->sendDue($this->user)['sent'])->toBe(1);
});

it('asks the model only about events the rules call routine, and falls back on failure', function () {
    $model = new class implements ChatModel
    {
        public int $calls = 0;

        public string $reply = 'medico';

        public bool $down = false;

        public function chat(array $messages, array $tools = []): array
        {
            $this->calls++;

            if ($this->down) {
                throw new RuntimeException('brain down');
            }

            return ['content' => $this->reply, 'tool_calls' => []];
        }
    };
    app()->instance(ChatModel::class, $model);
    $classifier = app(ModelEventClassifier::class);

    expect($classifier->classify(['title' => 'Boda de Ana'])->category)->toBe(EventCategory::Celebration)
        ->and($model->calls)->toBe(0)
        ->and($classifier->classify(['title' => 'Cita con la Dra. López'])->category)->toBe(EventCategory::Medical)
        ->and($model->calls)->toBe(1);

    $model->down = true;

    expect($classifier->classify(['title' => 'Cita con la Dra. López'])->classifiedBy)->toBe('rules');
});

it('wires the classifier by config, the tool, the job and the push tag', function () {
    expect(app(EventClassifier::class))->toBeInstanceOf(RuleBasedEventClassifier::class);

    config(['reminders.classifier' => 'model']);

    expect(app(EventClassifier::class))->toBeInstanceOf(ModelEventClassifier::class)
        ->and(app(ToolRegistry::class)->get('configurar_avisos'))->not->toBeNull();

    Event::fake([NotificationCreated::class]);
    calendar_observation($this->user, ['start' => '2026-12-02T17:00:00+01:00', 'title' => 'Dentista']);
    CarbonImmutable::setTestNow('2026-12-01T10:00:00+01:00');
    $this->calendar->handler = fn (): array => [[
        'id' => 'evt1', 'title' => 'Dentista', 'start' => '2026-12-02T17:00:00+01:00',
        'end' => null, 'all_day' => false, 'location' => null,
    ]];
    config(['reminders.classifier' => 'rules']);

    // The "1 day before" reminder was due at 09:00 today; planned at 10:00, it still goes out today.
    (new ProcessReminders)->handle(app(ReminderPlanner::class), app(ReminderSender::class));

    Event::assertDispatched(NotificationCreated::class);
});
