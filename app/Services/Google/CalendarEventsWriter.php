<?php

namespace App\Services\Google;

/**
 * Seam for creating calendar events (the calendar.events scope). Tests bind
 * Tests\Support\FakeCalendarEventsWriter (apiclient bypasses Http::fake).
 */
interface CalendarEventsWriter
{
    /**
     * @param  array{title: string, start: string, end: string, all_day: bool, location: string|null, description: string|null, calendar: string, timezone: string}  $event
     *                                                                                                                                                                       start/end are local "Y-m-d\TH:i:s" (or "Y-m-d" for all-day; end exclusive)
     * @return array{id: string|null, link: string|null}
     *
     * @throws GoogleTokenRefreshException no connection or dead grant
     * @throws GoogleApiException transport / Google API failure, including a missing write scope
     */
    public function create(array $event): array;
}
