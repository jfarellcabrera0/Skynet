<?php

use App\Events\NotificationCreated;
use App\Listeners\SendNotificationToPhone;
use App\Models\Notification;
use App\Models\User;
use App\Notifications\Rules\CalendarEventRule;
use App\Services\Google\CalendarEventsReader;
use App\Services\Push\NtfyPushChannel;
use App\Services\Push\NullPushChannel;
use App\Services\Push\PushChannel;
use App\Services\Push\PushMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\FakeCalendarEventsReader;
use Tests\Support\FakePushChannel;

/**
 * Push to the phone: every in-app notification is mirrored to ntfy through
 * the PushChannel seam. Offline: FakePushChannel or Http::fake.
 */
function push_fake(bool $unavailable = false): FakePushChannel
{
    config(['push.driver' => 'ntfy']);
    $fake = new FakePushChannel($unavailable);
    app()->instance(PushChannel::class, $fake);

    return $fake;
}

function push_notification(string $type, User $user): NotificationCreated
{
    $notification = Notification::create([
        'user_id' => $user->id,
        'type' => $type,
        'dedupe_key' => $type.':1',
        'payload' => [],
    ]);

    return new NotificationCreated($user->id, [
        'id' => $notification->id,
        'title' => 'Team Sync',
        'body' => 'Starts at 12:30',
        'created_at' => null,
    ]);
}

it('binds the null channel by default and ntfy when PUSH_DRIVER=ntfy', function () {
    expect(app(PushChannel::class))->toBeInstanceOf(NullPushChannel::class);

    config(['push.driver' => 'ntfy']);

    expect(app(PushChannel::class))->toBeInstanceOf(NtfyPushChannel::class);
});

it('listens for NotificationCreated', function () {
    Event::fake();

    Event::assertListening(NotificationCreated::class, SendNotificationToPhone::class);
});

it('pushes a calendar notification created by the rule, with high priority', function () {
    Carbon::setTestNow('2026-08-22T12:00:00-03:00');
    $push = push_fake();
    $user = User::factory()->create();
    $reader = new FakeCalendarEventsReader;
    $reader->handler = fn (): array => [[
        'title' => 'Team Sync',
        'start' => '2026-08-22T12:30:00-03:00',
        'end' => '2026-08-22T12:45:00-03:00',
        'all_day' => false,
        'location' => 'Room 1',
    ]];
    app()->instance(CalendarEventsReader::class, $reader);
    config(['broadcasting.default' => 'null']);

    app(CalendarEventRule::class)->run($user);
    // A second sweep finds the same event and must not push it again.
    app(CalendarEventRule::class)->run($user);

    expect($push->sent)->toHaveCount(1)
        ->and($push->sent[0]->title)->toBe('Team Sync')
        ->and($push->sent[0]->body)->toBe('Starts at 2026-08-22T12:30:00-03:00 — Room 1')
        ->and($push->sent[0]->priority)->toBe(PushMessage::PRIORITY_HIGH)
        ->and($push->sent[0]->tags)->toBe(['calendar']);
});

it('tags package updates with the default priority', function () {
    $push = push_fake();
    $user = User::factory()->create();

    app(SendNotificationToPhone::class)->handle(push_notification('package_update', $user));

    expect($push->sent)->toHaveCount(1)
        ->and($push->sent[0]->priority)->toBe(PushMessage::PRIORITY_DEFAULT)
        ->and($push->sent[0]->tags)->toBe(['package']);
});

it('does not queue anything when push is off', function () {
    $user = User::factory()->create();

    expect(app(SendNotificationToPhone::class)->shouldQueue(push_notification('calendar_event', $user)))->toBeFalse();

    config(['push.driver' => 'ntfy']);

    expect(app(SendNotificationToPhone::class)->shouldQueue(push_notification('package_update', $user)))->toBeTrue();
});

it('logs a failed push on the last attempt instead of throwing', function () {
    push_fake(unavailable: true);
    Log::spy();
    $user = User::factory()->create();

    // Outside a queue job, attempts() is 1; make this the last attempt.
    $listener = app(SendNotificationToPhone::class);
    $listener->tries = 1;
    $listener->handle(push_notification('calendar_event', $user));

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => $message === 'Push to phone failed');
});

it('sends a test push with push:test', function () {
    $push = push_fake();

    $this->artisan('push:test', ['message' => 'Hola'])->assertSuccessful();

    expect($push->sent)->toHaveCount(1)
        ->and($push->sent[0]->body)->toBe('Hola');
});

it('reports push:test failures and the off state', function () {
    $this->artisan('push:test')->assertFailed();

    push_fake(unavailable: true);

    $this->artisan('push:test')->expectsOutputToContain('ntfy unreachable')->assertFailed();
});

it('sends through ntfy end to end with the real adapter', function () {
    config([
        'push.driver' => 'ntfy',
        'push.ntfy.base_url' => 'http://ntfy.test',
        'push.ntfy.token' => 'tk_test',
    ]);
    Http::fake(['ntfy.test/*' => Http::response(['id' => 'abc'])]);
    $user = User::factory()->create();

    app(SendNotificationToPhone::class)->handle(push_notification('calendar_event', $user));

    Http::assertSentCount(1);
});
