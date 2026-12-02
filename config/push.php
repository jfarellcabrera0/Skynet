<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Push to the phone
    |--------------------------------------------------------------------------
    |
    | "ntfy" sends every proactive notification to a self-hosted ntfy server
    | (docker compose --profile push), which the F-Droid ntfy app on the phone
    | subscribes to without Firebase. "null" keeps notifications in-app only,
    | so setups without ntfy are unaffected.
    */
    'driver' => env('PUSH_DRIVER') ?: 'null',

    'ntfy' => [
        // Where the app publishes. From the app container: http://ntfy.
        'base_url' => env('NTFY_BASE_URL', 'http://127.0.0.1:2586'),

        // What the phone's ntfy app subscribes to: the `tailscale serve`
        // address of the ntfy server (README, "Push to the phone"). The Android
        // app offers a one-tap subscribe link with it.
        'public_url' => env('NTFY_PUBLIC_URL', ''),

        // The topic the phone subscribes to. The server denies anonymous
        // access, so the name doesn't need to be secret.
        'topic' => env('NTFY_TOPIC', 'skynet'),

        // Access token (`ntfy token add <user>`), sent as a Bearer header.
        'token' => env('NTFY_TOKEN', ''),

        // Optional URL the phone opens when a notification is tapped.
        'click_url' => env('NTFY_CLICK_URL', ''),

        'timeout' => (int) env('NTFY_TIMEOUT', 5),
        'connect_timeout' => (int) env('NTFY_CONNECT_TIMEOUT', 3),
    ],

    /*
    | Notification budget (over-notifying is how these systems fail):
    | non-urgent pushes wait for the end of quiet hours, and stop going to the
    | phone once the daily cap is reached (they stay in the app). Urgent kinds
    | always go out at once. Each "No me sirve" tap lowers that kind's
    | priority for 30 days.
    */
    'quiet_hours' => env('PUSH_QUIET_HOURS', '23:00-08:00'),
    'daily_cap' => (int) env('PUSH_DAILY_CAP', 20),
    'urgent_types' => env('PUSH_URGENT_TYPES', 'calendar_event,leave_alert'),

    // ntfy caps a message at 4096 bytes; keep pushes short for a lock screen.
    'title_char_cap' => (int) env('PUSH_TITLE_CHAR_CAP', 120),
    'body_char_cap' => (int) env('PUSH_BODY_CHAR_CAP', 1000),

];
