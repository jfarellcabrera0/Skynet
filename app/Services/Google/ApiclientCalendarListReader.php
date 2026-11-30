<?php

namespace App\Services\Google;

use App\Models\GoogleToken;
use Google\Service\Calendar;
use Google\Service\Calendar\CalendarListEntry;
use Google\Service\Exception as GoogleServiceException;

class ApiclientCalendarListReader implements CalendarListReader
{
    public function __construct(private readonly GoogleClientFactory $factory) {}

    public function calendars(GoogleToken $account): array
    {
        $service = new Calendar($this->factory->resolve($account));

        try {
            $items = $service->calendarList->listCalendarList([
                'minAccessRole' => 'reader',
                'fields' => 'items(id,summary,summaryOverride,primary,backgroundColor)',
            ])->getItems();
        } catch (GoogleServiceException $e) {
            throw new GoogleApiException(
                'Google Calendar calendarList failed: '.mb_substr($e->getMessage(), 0, 300),
                previous: $e,
            );
        }

        return array_values(array_map(fn (CalendarListEntry $entry): array => [
            'id' => (string) $entry['id'],
            'summary' => (string) ($entry['summaryOverride'] ?? $entry['summary'] ?? $entry['id']),
            'primary' => (bool) ($entry['primary'] ?? false),
            'color' => is_string($entry['backgroundColor'] ?? null) ? $entry['backgroundColor'] : null,
        ], $items));
    }
}
