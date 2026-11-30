<?php

namespace App\Services\Google;

use App\Models\GoogleCalendar;
use App\Models\GoogleToken;
use Google\Service\Calendar;
use Google\Service\Calendar\Event;
use Google\Service\Exception as GoogleServiceException;
use Illuminate\Support\Facades\Log;

/**
 * google/apiclient adapter: reads every calendar the owner selected, across
 * their Google accounts, with trimmed fields, and merges the events by start.
 *
 * Before any calendar list was synced (single-account installs), it reads the
 * primary account's main calendar, as it always did. Event ids of that main
 * calendar stay plain Google ids (reminders and observations key on them);
 * events from any other calendar get "<calendar id>|<event id>" so ids can't
 * collide. A failing extra account is logged and skipped; a failing main
 * calendar still throws, so tools report the reconnect as before.
 */
class ApiclientCalendarEventsReader implements CalendarEventsReader
{
    /** Server-side field trimming keeps event payload out of the LLM context. */
    public const FIELDS = 'items(id,summary,start,end,location)';

    public function __construct(private readonly GoogleClientFactory $factory) {}

    public function eventsBetween(string $timeMinAtom, string $timeMaxAtom, int $maxResults): array
    {
        $events = [];

        foreach ($this->sources() as [$account, $calendarId, $main]) {
            try {
                $items = $this->list($account, $calendarId, $timeMinAtom, $timeMaxAtom, $maxResults);
            } catch (GoogleApiException $e) {
                if ($main) {
                    throw $e;
                }
                Log::warning('Skipping a Google calendar that failed to load.', ['calendar' => $calendarId, 'error' => $e->getMessage()]);

                continue;
            }

            foreach ($items as $item) {
                $event = self::mapEvent($item);
                if (! $main && $event['id'] !== null) {
                    $event['id'] = $calendarId.'|'.$event['id'];
                }
                $events[] = $event;
            }
        }

        usort($events, fn (array $a, array $b): int => self::startKey($a) <=> self::startKey($b));

        return array_slice($events, 0, $maxResults);
    }

    /**
     * Which calendars to read: [account (null = primary), calendar id, is the main calendar].
     *
     * @return list<array{0: GoogleToken|null, 1: string, 2: bool}>
     */
    private function sources(): array
    {
        if (! GoogleCalendar::query()->exists()) {
            return [[null, 'primary', true]];
        }

        return array_values(GoogleCalendar::query()
            ->with('account')
            ->where('selected', true)
            ->orderBy('id')
            ->get()
            ->filter(fn (GoogleCalendar $calendar): bool => $calendar->account !== null)
            ->map(fn (GoogleCalendar $calendar): array => [
                $calendar->account,
                $calendar->calendar_id,
                $calendar->is_primary && $calendar->account->is_primary,
            ])
            ->all());
    }

    /**
     * @return list<Event>
     *
     * @throws GoogleApiException
     */
    protected function list(?GoogleToken $account, string $calendarId, string $timeMinAtom, string $timeMaxAtom, int $maxResults): array
    {
        $service = new Calendar($this->factory->resolve($account));

        try {
            return array_values($service->events->listEvents($calendarId, [
                'singleEvents' => true,
                'orderBy' => 'startTime',
                'timeMin' => $timeMinAtom,
                'timeMax' => $timeMaxAtom,
                'maxResults' => $maxResults,
                'fields' => self::FIELDS,
            ])->getItems());
        } catch (GoogleServiceException $e) {
            throw new GoogleApiException(
                'Google Calendar listEvents failed: '.mb_substr($e->getMessage(), 0, 300),
                previous: $e,
            );
        }
    }

    /**
     * @param  array{start: string|null}  $event
     */
    private static function startKey(array $event): int
    {
        $time = $event['start'] !== null ? strtotime($event['start']) : false;

        return $time === false ? PHP_INT_MAX : $time;
    }

    /**
     * Pure DTO mapping (offline unit-testable): date-only events → all_day.
     *
     * Reads raw model data instead of vendor getters because their PHPDoc
     * claims non-nullable returns while unset fields resolve to null at
     * runtime; offsetGet yields mixed and is narrowed explicitly below.
     *
     * @return array{id: string|null, title: string, start: string|null, end: string|null, all_day: bool, location: string|null}
     */
    public static function mapEvent(Event $event): array
    {
        $start = self::node($event, 'start');
        $end = self::node($event, 'end');
        $startDateTime = self::text($start, 'dateTime');

        return [
            'id' => self::text($event, 'id'),
            'title' => self::text($event, 'summary') ?? '',
            'start' => $startDateTime ?? self::text($start, 'date'),
            'end' => self::text($end, 'dateTime') ?? self::text($end, 'date'),
            'all_day' => $startDateTime === null,
            'location' => self::text($event, 'location'),
        ];
    }

    /**
     * Null-safe string leaf from a Google model node (or the event itself).
     * Handles both raw decoded arrays and hydrated Model objects.
     *
     * @param  \ArrayAccess<array-key, mixed>|array<array-key, mixed>  $source
     */
    private static function text(\ArrayAccess|array $source, string $key): ?string
    {
        $value = $source[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * Raw start/end node as an addressable map ([] when absent).
     *
     * @return \ArrayAccess<array-key, mixed>|array<array-key, mixed>
     */
    private static function node(Event $event, string $key): \ArrayAccess|array
    {
        $node = $event[$key];

        if ($node instanceof \ArrayAccess || is_array($node)) {
            return $node;
        }

        return [];
    }
}
