<?php

namespace App\Transit;

use App\Events\NotificationCreated;
use App\Models\Notification;
use App\Models\Observation;
use App\Models\User;
use App\Observations\Collectors\CalendarCollector;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "Time to leave" alerts for upcoming events that have a location.
 *
 * Each run re-estimates the trip from where the owner is now, and pushes
 * once per event version when it's (almost) time to leave. Already at the
 * destination, or nowhere known, means no alert.
 */
class LeaveAlerts
{
    public function __construct(
        private readonly DestinationResolver $resolver,
        private readonly TravelEstimator $estimator,
    ) {}

    /**
     * @return array{checked: int, sent: int}
     */
    public function run(User $user): array
    {
        $result = ['checked' => 0, 'sent' => 0];

        if (! (bool) config('transit.alerts', true)) {
            return $result;
        }

        $now = CarbonImmutable::now();
        $timezone = (string) config('app.assistant_timezone');
        $origin = null;

        foreach ($this->upcoming($user, $now) as $event) {
            $location = $event->payload['location'] ?? null;

            if (! is_string($location) || trim($location) === '' || (bool) ($event->payload['all_day'] ?? false)) {
                continue;
            }

            $result['checked']++;
            $origin ??= $this->resolver->current($user);
            $destination = $this->resolver->resolve($user, $location);

            if ($origin === null || $destination === null
                || DestinationResolver::distanceM($origin['lat'], $origin['lon'], $destination['lat'], $destination['lon']) < 150) {
                continue;
            }

            $start = $event->occurred_at;
            $estimate = $this->estimator->estimate($user, $origin['lat'], $origin['lon'], $destination['lat'], $destination['lon'], $start);
            $leaveAt = ($estimate['depart_at'] ?? $start->subMinutes($estimate['minutes']))
                ->subMinutes((int) config('transit.leave_buffer_minutes', 5));

            if ($now->lessThan($leaveAt->subMinutes((int) config('transit.alert_advance_minutes', 5)))) {
                continue;
            }

            if ($this->send($user, $event, $leaveAt, $estimate, $destination['name'], $timezone)) {
                $result['sent']++;
            }
        }

        return $result;
    }

    /**
     * @return iterable<Observation>
     */
    private function upcoming(User $user, CarbonImmutable $now): iterable
    {
        $latest = Observation::query()->selectRaw('max(id)')->where('user_id', $user->id)
            ->where('source', CalendarCollector::NAME)->groupBy('subject_key');

        return Observation::query()->whereIn('id', $latest)
            ->where('kind', 'event')
            ->whereNull('retracted_at')
            ->where('occurred_at', '>', $now->utc())
            ->where('occurred_at', '<=', $now->addMinutes((int) config('transit.alert_lookahead_minutes', 240))->utc())
            ->whereNotIn('id', DB::table('leave_alerts')->select('observation_id'))
            ->orderBy('occurred_at')
            ->get();
    }

    /**
     * @param  array{minutes: int, source: string, detail: string, depart_at: CarbonImmutable|null}  $estimate
     */
    private function send(User $user, Observation $event, CarbonImmutable $leaveAt, array $estimate, string $place, string $timezone): bool
    {
        $inserted = DB::table('leave_alerts')->insertOrIgnore([
            'user_id' => $user->id,
            'observation_id' => $event->id,
            'leave_at' => $leaveAt->utc(),
            'minutes' => min($estimate['minutes'], 65535),
            'source' => $estimate['source'],
            'created_at' => now(),
        ]);

        if ($inserted === 0) {
            return false;
        }

        $title = (string) ($event->payload['title'] ?? 'Evento');
        $leave = $leaveAt->setTimezone($timezone)->format('H:i');
        $start = $event->occurred_at->setTimezone($timezone)->format('H:i');
        $source = match ($estimate['source']) {
            'learned' => 'según tus trayectos anteriores',
            'planner' => $estimate['detail'],
            default => 'estimación aproximada',
        };

        $body = ($leaveAt->lessThanOrEqualTo(CarbonImmutable::now()) ? 'Sal ya' : "Sal a las {$leave}")
            ." para llegar a las {$start} a {$place}. Unos {$estimate['minutes']} min ({$source}).";

        $notification = Notification::create([
            'user_id' => $user->id,
            'type' => 'leave_alert',
            'dedupe_key' => 'leave:'.$event->id,
            'payload' => ['title' => $title, 'body' => $body, 'leave_at' => $leaveAt->toIso8601String()],
        ]);

        NotificationCreated::dispatch($user->id, [
            'id' => $notification->id,
            'title' => $title,
            'body' => $body,
            'created_at' => $notification->created_at?->toISOString(),
        ]);

        return true;
    }
}
