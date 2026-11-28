<?php

namespace App\Services\Google;

use Google\Service\Calendar;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventDateTime;
use Google\Service\Exception as GoogleServiceException;

/**
 * google/apiclient adapter for events.insert. Needs the calendar.events
 * scope: connections made before it was added must reconnect at /connect.
 */
class ApiclientCalendarEventsWriter implements CalendarEventsWriter
{
    public function __construct(private readonly GoogleClientFactory $factory) {}

    public function create(array $event): array
    {
        $service = new Calendar($this->factory->resolve());

        $start = new EventDateTime;
        $end = new EventDateTime;

        if ($event['all_day']) {
            $start->setDate($event['start']);
            $end->setDate($event['end']);
        } else {
            $start->setDateTime($event['start']);
            $start->setTimeZone($event['timezone']);
            $end->setDateTime($event['end']);
            $end->setTimeZone($event['timezone']);
        }

        $model = new Event;
        $model->setSummary($event['title']);
        $model->setStart($start);
        $model->setEnd($end);

        if ($event['location'] !== null) {
            $model->setLocation($event['location']);
        }

        if ($event['description'] !== null) {
            $model->setDescription($event['description']);
        }

        try {
            $created = $service->events->insert($event['calendar'], $model, ['fields' => 'id,htmlLink']);
        } catch (GoogleServiceException $e) {
            throw new GoogleApiException(
                'Google Calendar insert failed: '.mb_substr($e->getMessage(), 0, 300),
                previous: $e,
            );
        }

        $id = $created['id'] ?? null;
        $link = $created['htmlLink'] ?? null;

        return ['id' => is_string($id) ? $id : null, 'link' => is_string($link) ? $link : null];
    }
}
