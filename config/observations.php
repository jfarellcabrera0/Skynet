<?php

return [

    /*
    | Life-log memory (observation store). Observations are append-only: rows
    | are never deleted or rewritten, only superseded by a newer version or
    | soft-retracted. Database triggers enforce this at the storage level.
    */

    // Block migrate:fresh / refresh / reset / rollback and db:wipe outside
    // production too, because the dev database holds the real life log until
    // the home server exists. Set to false only on a throwaway database.
    'prohibit_destructive_commands' => (bool) env('PROHIBIT_DESTRUCTIVE_DB_COMMANDS', true),

    // Collector failures are stored on the cursor row, trimmed to this length.
    'error_char_cap' => (int) env('OBSERVATIONS_ERROR_CHAR_CAP', 500),

    'calendar' => [
        // Window polled on every run: a little history (late edits) plus far
        // enough ahead for preparation reminders (a wedding needs ~30 days).
        'lookback_days' => (int) env('OBSERVATIONS_CALENDAR_LOOKBACK_DAYS', 1),
        'horizon_days' => (int) env('OBSERVATIONS_CALENDAR_HORIZON_DAYS', 60),
        'max_events' => (int) env('OBSERVATIONS_CALENDAR_MAX_EVENTS', 250),
    ],

    'conversations' => [
        // Messages copied per run; the cursor resumes where the last run stopped.
        'batch_size' => (int) env('OBSERVATIONS_CONVERSATIONS_BATCH_SIZE', 500),
    ],

];
