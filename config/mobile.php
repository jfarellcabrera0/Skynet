<?php

return [

    /*
    | Android apps (android/): the production app and the test lab reach the
    | app under /mobile only, over Tailscale, with a per-device token.
    */

    // Base URL the phone uses, without /mobile: the address of a
    // `tailscale serve --set-path=/mobile` mapping, e.g.
    // https://<your-pc>.<tailnet>.ts.net:8446. Goes into the pairing QR code.
    // Empty = APP_URL, which only works on the PC itself.
    'public_url' => env('MOBILE_PUBLIC_URL', ''),

    // How long a pairing code shown by `device:pair` stays valid.
    'pairing_ttl_minutes' => (int) env('MOBILE_PAIRING_TTL_MINUTES', 10),

    // The model lab server (tools/model-lab, `lab` in docker/models). The
    // Android test lab reaches its model tabs through /mobile/lab/*, behind the
    // device token, so the lab itself stays on loopback.
    'lab_url' => env('LAB_URL', 'http://127.0.0.1:5180'),
    // A brain benchmark or long TTS can take a while.
    'lab_timeout' => (int) env('LAB_TIMEOUT', 300),

];
