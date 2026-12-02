<?php

namespace Tests\Support;

use App\Models\GoogleToken;
use App\Services\Google\CalendarListReader;
use App\Services\Google\GoogleApiException;

/**
 * Calendar lists per account email, for tests (google/apiclient bypasses
 * Http::fake). An account with no entry has just its primary calendar.
 */
class FakeCalendarListReader implements CalendarListReader
{
    /** @var array<string, list<array{id: string, summary: string, primary: bool, color: string|null}>> */
    public array $lists = [];

    public bool $failing = false;

    public function calendars(GoogleToken $account): array
    {
        if ($this->failing) {
            throw new GoogleApiException('Google Calendar calendarList failed: test');
        }

        return $this->lists[(string) $account->email]
            ?? [['id' => (string) ($account->email ?? 'primary'), 'summary' => (string) ($account->email ?? 'Principal'), 'primary' => true, 'color' => null]];
    }
}
