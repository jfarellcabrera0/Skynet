<?php

use App\Jobs\DeliverDeferredPush;
use App\Models\Notification;
use App\Models\PushLog;
use App\Models\User;
use App\Services\Push\PhonePusher;
use App\Services\Push\PushChannel;
use App\Services\Push\PushMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakePushChannel;

beforeEach(function () {
    config([
        'app.assistant_timezone' => 'Europe/Madrid',
        'push.driver' => 'ntfy',
        'push.quiet_hours' => '23:00-08:00',
        'push.daily_cap' => 3,
        'approvals.public_url' => 'https://pc.ts.net:8445',
    ]);
    $this->push = new FakePushChannel;
    app()->instance(PushChannel::class, $this->push);
    $this->user = User::factory()->create();
});

function budget_notification(User $user, string $type): int
{
    return Notification::create(['user_id' => $user->id, 'type' => $type, 'dedupe_key' => uniqid($type), 'payload' => []])->id;
}

it('works out the quiet window, across midnight too', function (string $now, ?string $until) {
    $result = PhonePusher::quietUntil(CarbonImmutable::parse($now, 'Europe/Madrid'));

    expect($result?->setTimezone('Europe/Madrid')->format('Y-m-d H:i'))->toBe($until);
})->with([
    ['2026-12-01 23:30', '2026-12-02 08:00'],
    ['2026-12-02 06:00', '2026-12-02 08:00'],
    ['2026-12-02 08:00', null],
    ['2026-12-02 15:00', null],
]);

it('holds a reminder until quiet hours end, but lets "time to leave" through', function () {
    Queue::fake();
    CarbonImmutable::setTestNow('2026-12-02T06:30:00+01:00');
    $pusher = app(PhonePusher::class);

    expect($pusher->deliver(budget_notification($this->user, 'event_reminder'), 'Boda', 'Falta una semana'))->toBe('deferred')
        ->and($pusher->deliver(budget_notification($this->user, 'leave_alert'), 'Dentista', 'Sal ya'))->toBe('sent')
        ->and($this->push->sent)->toHaveCount(1)
        ->and($this->push->sent[0]->priority)->toBe(PushMessage::PRIORITY_HIGH);

    Queue::assertPushed(DeliverDeferredPush::class, fn (DeliverDeferredPush $job): bool => $job->title === 'Boda'
        && $job->delay->setTimezone('Europe/Madrid')->format('H:i') === '08:00');
});

it('sends the deferred push when its job runs', function () {
    CarbonImmutable::setTestNow('2026-12-02T08:00:00+01:00');
    $id = budget_notification($this->user, 'event_reminder');

    (new DeliverDeferredPush($id, 'Boda', 'Falta una semana'))->handle(app(PhonePusher::class));

    expect($this->push->sent[0]->title)->toBe('Boda');
});

it('stops non-urgent pushes at the daily cap, keeping urgent ones', function () {
    CarbonImmutable::setTestNow('2026-12-02T12:00:00+01:00');
    $pusher = app(PhonePusher::class);

    $results = collect(range(1, 4))->map(fn () => $pusher->deliver(budget_notification($this->user, 'package_update'), 'Paquete', 'En reparto'))->all();

    expect($results)->toBe(['sent', 'sent', 'sent', 'dropped_cap'])
        ->and($pusher->deliver(budget_notification($this->user, 'leave_alert'), 'Sal', 'ya'))->toBe('sent')
        ->and(PushLog::query()->where('status', 'dropped_cap')->count())->toBe(1);
});

it('lowers the priority of a kind of notification after "No me sirve"', function () {
    CarbonImmutable::setTestNow('2026-12-02T12:00:00+01:00');
    $pusher = app(PhonePusher::class);

    $pusher->deliver(budget_notification($this->user, 'package_update'), 'Paquete', 'En reparto');
    $first = $this->push->sent[0];

    expect($first->actions[0]['label'])->toBe('No me sirve')
        ->and($first->priority)->toBe(PushMessage::PRIORITY_DEFAULT);

    $url = $first->actions[0]['url'];
    $token = substr($url, strrpos($url, '/') + 1);

    $this->postJson("/approvals/feedback/{$token}")->assertOk()->assertJsonPath('status', 'recorded');
    $this->postJson("/approvals/feedback/{$token}")->assertJsonPath('status', 'already_recorded');
    $this->postJson('/approvals/feedback/'.str_repeat('z', 48))->assertNotFound();

    $pusher->deliver(budget_notification($this->user, 'package_update'), 'Paquete', 'Entregado');
    $pusher->deliver(budget_notification($this->user, 'event_reminder'), 'Boda', 'Mañana');

    expect($this->push->sent[1]->priority)->toBe(2)
        ->and($this->push->sent[2]->priority)->toBe(PushMessage::PRIORITY_DEFAULT);
});
