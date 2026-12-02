<?php

namespace App\Reminders;

use App\Models\EventClassification;
use App\Models\Observation;
use App\Models\Reminder;
use App\Models\ReminderRule;
use App\Models\User;
use App\Observations\Collectors\CalendarCollector;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Turns the calendar part of the life log into a reminder schedule.
 *
 * For every upcoming event (the latest version of each calendar subject):
 *  1. classify it once (per version);
 *  2. work out the wanted reminders from the newest matching owner rule, or
 *     the category defaults;
 *  3. reconcile: create wanted reminders that don't exist yet, and mark
 *     pending reminders that are no longer wanted (older version, changed
 *     rule) as superseded. Nothing is deleted.
 *
 * Idempotent, so it simply runs on every sweep.
 */
class ReminderPlanner
{
    public function __construct(private readonly EventClassifier $classifier) {}

    /**
     * @return array{created: int, superseded: int}
     */
    public function plan(User $user): array
    {
        $now = CarbonImmutable::now();
        $rules = ReminderRule::query()->where('user_id', $user->id)->orderByDesc('id')->get();
        $created = 0;
        $superseded = 0;

        foreach ($this->currentEvents($user, $now) as $event) {
            $wanted = $event->kind === 'event' ? $this->wantedDaysBefore($user, $event, $rules) : [];

            $superseded += Reminder::query()
                ->where('user_id', $user->id)
                ->where('subject_key', $event->subject_key)
                ->where('status', Reminder::PENDING)
                ->where(fn ($query) => $query
                    ->where('observation_id', '!=', $event->id)
                    ->orWhereNotIn('days_before', $wanted === [] ? [-1] : $wanted))
                ->update(['status' => Reminder::SUPERSEDED, 'updated_at' => $now]);

            foreach ($wanted as $daysBefore) {
                $created += $this->schedule($user, $event, $daysBefore, $now) ? 1 : 0;
            }
        }

        return ['created' => $created, 'superseded' => $superseded];
    }

    /**
     * Latest non-retracted version of each calendar subject that starts in
     * the future.
     *
     * @return Collection<int, Observation>
     */
    private function currentEvents(User $user, CarbonImmutable $now): Collection
    {
        $latestIds = Observation::query()
            ->selectRaw('max(id)')
            ->where('user_id', $user->id)
            ->where('source', CalendarCollector::NAME)
            ->groupBy('subject_key');

        return Observation::query()
            ->whereIn('id', $latestIds)
            ->whereNull('retracted_at')
            ->where('occurred_at', '>', $now->utc())
            ->orderBy('occurred_at')
            ->get();
    }

    /**
     * @param  Collection<int, ReminderRule>  $rules  newest first
     * @return list<int>
     */
    private function wantedDaysBefore(User $user, Observation $event, Collection $rules): array
    {
        $category = $this->classification($user, $event);
        $title = RuleBasedEventClassifier::fold((string) ($event->payload['title'] ?? ''));

        foreach ($rules as $rule) {
            $pattern = RuleBasedEventClassifier::fold($rule->pattern);

            if ($pattern !== '' && ($pattern === $category->value || str_contains($title, $pattern))) {
                return array_values(array_unique(array_map('intval', $rule->days_before)));
            }
        }

        return $category->defaultDaysBefore();
    }

    private function classification(User $user, Observation $event): EventCategory
    {
        $existing = EventClassification::query()->where('observation_id', $event->id)->value('category');

        if (is_string($existing)) {
            return EventCategory::from($existing);
        }

        $classification = $this->classifier->classify($event->payload);

        EventClassification::create([
            'user_id' => $user->id,
            'observation_id' => $event->id,
            'subject_key' => $event->subject_key,
            'category' => $classification->category->value,
            'importance' => $classification->category->importance(),
            'classified_by' => $classification->classifiedBy,
        ]);

        return $classification->category;
    }

    private function schedule(User $user, Observation $event, int $daysBefore, CarbonImmutable $now): bool
    {
        $exists = Reminder::query()
            ->where('observation_id', $event->id)
            ->where('days_before', $daysBefore)
            ->exists();

        if ($exists) {
            return false;
        }

        $remindAt = self::remindAt($event, $daysBefore);

        // A reminder whose time has passed (the event was added or planned
        // late) still goes out later the same day, when its wording ("Es
        // mañana") is still true; on a later day it is skipped.
        if ($remindAt->lessThan($now->subMinutes(15))) {
            $timezone = (string) config('app.assistant_timezone');

            if ($remindAt->setTimezone($timezone)->toDateString() !== $now->setTimezone($timezone)->toDateString()) {
                return false;
            }

            $remindAt = $now;
        }

        $category = EventCategory::tryFrom((string) EventClassification::query()
            ->where('observation_id', $event->id)->value('category')) ?? EventCategory::Routine;

        Reminder::create([
            'user_id' => $user->id,
            'observation_id' => $event->id,
            'subject_key' => $event->subject_key,
            'days_before' => $daysBefore,
            'remind_at' => $remindAt->utc(),
            'event_start' => $event->occurred_at->utc(),
            'title' => mb_substr((string) ($event->payload['title'] ?? 'Evento'), 0, 255),
            'body' => mb_substr(self::body($event, $daysBefore, $category), 0, 500),
            'status' => Reminder::PENDING,
        ]);

        return true;
    }

    /**
     * N days before, at the configured hour in the owner's timezone. A
     * same-day reminder for an event earlier than that hour goes an hour
     * before the event instead.
     */
    public static function remindAt(Observation $event, int $daysBefore): CarbonImmutable
    {
        $timezone = (string) config('app.assistant_timezone');
        $start = $event->occurred_at->setTimezone($timezone);
        $at = $start->subDays($daysBefore)->setTime((int) config('reminders.send_hour', 9), 0);

        if ($daysBefore === 0 && $at->greaterThanOrEqualTo($start)) {
            return $start->subHour();
        }

        return $at;
    }

    private static function body(Observation $event, int $daysBefore, EventCategory $category): string
    {
        $timezone = (string) config('app.assistant_timezone');
        $start = $event->occurred_at->setTimezone($timezone)->locale('es');
        assert($start instanceof CarbonImmutable);
        $allDay = (bool) ($event->payload['all_day'] ?? false);

        $when = match (true) {
            $daysBefore === 0 => 'Es hoy',
            $daysBefore === 1 => 'Es mañana',
            $daysBefore === 7 => 'Falta una semana',
            $daysBefore === 14 => 'Faltan dos semanas',
            default => "Faltan {$daysBefore} días",
        };

        $date = $start->isoFormat($allDay ? 'dddd D [de] MMMM' : 'dddd D [de] MMMM, HH:mm');
        $body = "{$when} ({$date}).";

        $location = $event->payload['location'] ?? null;

        if (is_string($location) && $location !== '') {
            $body .= ' '.$location.'.';
        }

        $task = $category->task($daysBefore);

        return $task === null ? $body : $body.' '.$task;
    }
}
