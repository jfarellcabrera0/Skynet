<?php

return [

    /*
    | Phone location (OwnTracks, HTTP mode). The phone posts each fix to
    | POST /ingest/owntracks with HTTP Basic auth. Leave the password empty to
    | turn ingestion off; the endpoint then refuses every request.
    */
    'owntracks' => [
        'username' => env('OWNTRACKS_USERNAME', 'skynet'),
        'password' => env('OWNTRACKS_PASSWORD', ''),
        // Address of `tailscale serve --set-path=/ingest/owntracks` (without the
        // path), e.g. https://<your-pc>.<tailnet>.ts.net:8444. The Android app's
        // "Configurar OwnTracks" button fills OwnTracks in with it.
        'public_url' => env('OWNTRACKS_PUBLIC_URL', ''),
    ],

    // Fixes less precise than this are dropped at ingestion (indoor drift).
    'max_accuracy_m' => (int) env('LOCATION_MAX_ACCURACY_M', 1000),

    // Visit detection: staying within stay_radius_m for min_stay_minutes is
    // a visit. A visit within a known place's radius_m counts for that place.
    'stay_radius_m' => (int) env('LOCATION_STAY_RADIUS_M', 100),
    'min_stay_minutes' => (int) env('LOCATION_MIN_STAY_MINUTES', 8),
    'place_radius_m' => (int) env('LOCATION_PLACE_RADIUS_M', 120),
    'process_batch' => (int) env('LOCATION_PROCESS_BATCH', 20000),

    // Cap on visits / trips returned by donde_estuve.
    'tool_max_items' => (int) env('LOCATION_TOOL_MAX_ITEMS', 40),

    // Local reverse geocoding (docker compose --profile geo). Empty = places
    // stay unnamed until the owner names them. Never point this at a public
    // Nominatim: coordinates must not leave the machine.
    'nominatim' => [
        'base_url' => env('NOMINATIM_BASE_URL', ''),
        'timeout' => (int) env('NOMINATIM_TIMEOUT', 10),
    ],

];
