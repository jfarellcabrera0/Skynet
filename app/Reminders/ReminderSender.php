<?php

namespace App\Reminders;

use App\Events\NotificationCreated;
use App\Models\Notification;
use App\Models\Observation;
use App\Models\Reminder;
use App\Models\User;
use App\Observations\Collectors\CalendarCollector;
use App\Observations\ObservationData;
use App\Observations\ObservationStore;
use App\Services\Google\CalendarEventsReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Sends reminders that are due, as notifications (and so to the phone).
 *
 * Before sending, the live calendar is checked once per sweep:
 *  - event gone → the reminder is cancelled and the cancellation is recorded
 *    in the life log as a new version of the event;
 *  - event moved → the reminder waits; the next planner run replaces it;
 *  - calendar unreachable → send anyway (a stale reminder beats a missed one).
 */
class ReminderSender
{
    public function __construct(
        private readonly CalendarEventsReader $calendar,
        private readonly ObservationStore $store,
    ) {}

    /**
     * @return array{sent: int, cancelled: int, waiting: int}
     */
    public function sendDue(User $user): array
    {
        $now = CarbonImmutable::now();

        /** @var Collection<int, Reminder> $due */
        $due = Reminder::query()
            ->where('user_id', $user->id)
            ->where('status', Reminder::PENDING)
            ->where('remind_at', '<=', $now->utc())
            ->orderBy('remind_at')
            ->get();

        $result = ['sent' => 0, 'cancelled' => 0, 'waiting' => 0];

        if ($due->isEmpty()) {
            return $result;
        }

        $live = $this->liveEvents($now);

        foreach ($due as $reminder) {
            $state = $live === null ? 'unknown' : $this->liveState($reminder, $live);

            if ($state === 'gone') {
                $this->cancel($user, $reminder, $now);
                $result['cancelled']++;

                continue;
            }

            if ($state === 'moved') {
                $result['waiting']++;

                continue;
            }

            $this->send($user, $reminder, $now);
            $result['sent']++;
        }

        return $result;
    }

    /**
     * @return list<array<string, mixed>>|null null when the calendar can't be read
     */
    private function liveEvents(CarbonImmutable $now): ?array
    {
        $timezone = (string) config('app.assistant_timezone');

        try {
            return $this->calendar->eventsBetween(
                $now->setTimezone($timezone)->subDay()->format(DATE_ATOM),
                $now->setTimezone($timezone)->addDays((int) config('observations.calendar.horizon_days', 60) + 1)->format(DATE_ATOM),
                (int) config('observations.calendar.max_events', 250),
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $live
     * @return 'present'|'moved'|'gone'
     */
    private function liveState(Reminder $reminder, array $live): string
    {
        $timezone = (string) config('app.assistant_timezone');

        foreach ($live as $event) {
            if (! is_string($event['start'] ?? null)) {
                continue;
            }

            $start = CarbonImmutable::parse($event['start'], $timezone)->utc();
            $id = $event['id'] ?? null;

            if (is_string($id) && $id !== '' && $reminder->subject_key === 'gcal:'.$id) {
                return $start->equalTo($reminder->event_start) ? 'present' : 'moved';
            }

            if ($start->equalTo($reminder->event_start)
                && RuleBasedEventClassifier::fold((string) ($event['title'] ?? '')) === RuleBasedEventClassifier::fold($reminder->title)) {
                return 'present';
            }
        }

        return 'gone';
    }

    private function cancel(User $user, Reminder $reminder, CarbonImmutable $now): void
    {
        $event = Observation::query()->find($reminder->observation_id);

        if ($event !== null) {
            $this->store->record($user, new ObservationData(
                source: CalendarCollector::NAME,
                kind: 'event_cancelled',
                subjectKey: $reminder->subject_key,
                occurredAt: $event->occurred_at,
                payload: [...$event->payload, 'cancelled' => true],
            ));
        }

        Reminder::query()
            ->where('subject_key', $reminder->subject_key)
            ->where('user_id', $user->id)
            ->where('status', Reminder::PENDING)
            ->update(['status' => Reminder::CANCELLED, 'updated_at' => $now]);
    }

    private function send(User $user, Reminder $reminder, CarbonImmutable $now): void
    {
        $notification = Notification::firstOrCreate(
            ['user_id' => $user->id, 'dedupe_key' => 'reminder:'.$reminder->id],
            [
                'type' => 'event_reminder',
                'payload' => [
                    'title' => $reminder->title,
                    'body' => $reminder->body,
                    'event_start' => $reminder->event_start->toIso8601String(),
                    'days_before' => $reminder->days_before,
                ],
            ],
        );

        $reminder->status = Reminder::SENT;
        $reminder->sent_at = $now;
        $reminder->save();

        if ($notification->wasRecentlyCreated) {
            NotificationCreated::dispatch($user->id, [
                'id' => $notification->id,
                'title' => $reminder->title,
                'body' => $reminder->body,
                'created_at' => $notification->created_at?->toISOString(),
            ]);
        }
    }
}
