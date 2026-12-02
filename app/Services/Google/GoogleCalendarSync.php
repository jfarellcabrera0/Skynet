<?php

namespace App\Services\Google;

use App\Models\GoogleCalendar;
use App\Models\GoogleToken;

/**
 * Refreshes an account's calendar list. A calendar seen for the first time
 * is read only if it's the account's own main calendar; the owner picks the
 * rest from the phone. Calendars that disappeared from Google are removed.
 */
class GoogleCalendarSync
{
    public function __construct(private readonly CalendarListReader $reader) {}

    public function sync(GoogleToken $account): void
    {
        $calendars = $this->reader->calendars($account);
        $seen = [];

        foreach ($calendars as $calendar) {
            $seen[] = $calendar['id'];
            $row = GoogleCalendar::query()->firstOrNew([
                'google_token_id' => $account->id,
                'calendar_id' => $calendar['id'],
            ]);

            if (! $row->exists) {
                $row->selected = $calendar['primary'];
            }

            $row->fill([
                'summary' => mb_substr($calendar['summary'], 0, 255),
                'color' => $calendar['color'],
                'is_primary' => $calendar['primary'],
            ])->save();
        }

        GoogleCalendar::query()
            ->where('google_token_id', $account->id)
            ->whereNotIn('calendar_id', $seen)
            ->delete();
    }
}
