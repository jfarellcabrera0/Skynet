<?php

namespace App\Services\Google;

use App\Models\GoogleToken;

/**
 * Vendor seam around Google Calendar calendarList.list for one account
 * (google/apiclient bypasses Http::fake, so tests bind a fake here).
 */
interface CalendarListReader
{
    /**
     * @return list<array{id: string, summary: string, primary: bool, color: string|null}>
     *
     * @throws GoogleTokenRefreshException dead grant
     * @throws GoogleApiException transport / Google API failure
     */
    public function calendars(GoogleToken $account): array;
}
