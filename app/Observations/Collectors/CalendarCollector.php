<?php

namespace App\Observations\Collectors;

use App\Models\User;
use App\Observations\Collector;
use App\Observations\CollectorBatch;
use App\Observations\ObservationData;
use App\Services\Google\CalendarEventsReader;
use Carbon\CarbonImmutable;

/**
 * Records every event in a rolling window (a day back, ~60 days ahead) on
 * each run. Unchanged events cost nothing (the store deduplicates); a moved
 * or renamed event becomes a new version of the same subject, keyed by the
 * Google event id.
 *
 * Events that disappear (cancelled) are not recorded yet; the reminders work
 * re-checks the live calendar before sending.
 */
class CalendarCollector implements Collector
{
    public const NAME = 'calendar';

    public function __construct(private readonly CalendarEventsReader $reader) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function collect(User $user, ?string $cursor): CollectorBatch
    {
        $timezone = config('app.assistant_timezone');
        $now = CarbonImmutable::now($timezone);

        $events = $this->reader->eventsBetween(
            $now->subDays(config('observations.calendar.lookback_days'))->format(DATE_ATOM),
            $now->addDays(config('observations.calendar.horizon_days'))->format(DATE_ATOM),
            config('observations.calendar.max_events'),
        );

        $observations = [];

        foreach ($events as $event) {
            if ($event['start'] === null) {
                continue;
            }

            $observations[] = new ObservationData(
                source: self::NAME,
                kind: 'event',
                subjectKey: self::subjectKey($event),
                occurredAt: CarbonImmutable::parse($event['start'], $timezone),
                payload: $event,
            );
        }

        return new CollectorBatch($observations);
    }

    /**
     * The Google event id when the reader provides it. Without one, fall back
     * to title + start, so a moved event then looks like a new one.
     *
     * @param  array{id?: string|null, title: string, start: string|null}  $event
     */
    private static function subjectKey(array $event): string
    {
        $id = $event['id'] ?? null;

        return is_string($id) && $id !== ''
            ? 'gcal:'.$id
            : 'gcal-hash:'.hash('sha256', mb_strtolower(trim($event['title'])).'|'.$event['start']);
    }
}
