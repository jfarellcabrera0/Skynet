<?php

return [

    /*
    | Nightly consolidation into Skynet's vault (Daily/ and Lugares/).
    */

    // Hour (assistant timezone) the previous day's note is written.
    'hour' => (int) env('DAILY_NOTE_HOUR', 3),

    // Ask the local brain for a 2-3 sentence summary at the top.
    'summary' => (bool) env('DAILY_NOTE_SUMMARY', true),

    // Chat messages listed per day.
    'max_messages' => (int) env('DAILY_NOTE_MAX_MESSAGES', 15),

    // Emails listed per day (sender and subject only).
    'max_emails' => (int) env('DAILY_NOTE_MAX_EMAILS', 15),

];
