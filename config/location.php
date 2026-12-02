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
    ],

    // Fixes less precise than this are dropped at ingestion (indoor drift).
    'max_accuracy_m' => (int) env('LOCATION_MAX_ACCURACY_M', 1000),

];
