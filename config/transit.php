<?php

return [

    /*
    | Travel times and "time to leave" alerts. Estimates come from the owner's
    | own trips first, then a local OpenTripPlanner (if configured), then a
    | rough distance-based guess.
    */

    'otp' => [
        // Local OpenTripPlanner 2 (docker compose --profile transit). Empty = off.
        'base_url' => env('OTP_BASE_URL', ''),
        'timeout' => (int) env('OTP_TIMEOUT', 15),
    ],

    // Learned times need at least this many past trips between two places.
    'min_learned_trips' => (int) env('TRANSIT_MIN_LEARNED_TRIPS', 2),
    'max_learned_trip_minutes' => (int) env('TRANSIT_MAX_LEARNED_TRIP_MINUTES', 180),

    // Average door-to-door speed for the rough estimate beyond walking range.
    'rough_kmh' => (float) env('TRANSIT_ROUGH_KMH', 18),

    // Extra minutes before the estimated departure.
    'leave_buffer_minutes' => (int) env('TRANSIT_LEAVE_BUFFER_MINUTES', 5),

    // Alerts: look this far ahead for events with a location, and push this
    // many minutes before it's time to leave.
    'alerts' => (bool) env('LEAVE_ALERTS', true),
    'alert_lookahead_minutes' => (int) env('LEAVE_ALERT_LOOKAHEAD_MINUTES', 240),
    'alert_advance_minutes' => (int) env('LEAVE_ALERT_ADVANCE_MINUTES', 5),

    // A phone fix older than this isn't "where you are now".
    'current_location_max_age_minutes' => (int) env('TRANSIT_CURRENT_LOCATION_MAX_AGE_MINUTES', 45),

];
