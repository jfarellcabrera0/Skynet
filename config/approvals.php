<?php

return [

    /*
    | Approval gate for tools with an external effect (crear_evento…).
    */

    // Pre-approved external actions that skip the question, as
    // "tool" or "tool:arg=value,arg2=value" entries separated by ";",
    // e.g. "crear_evento:calendario=primary". Empty = always ask.
    'preapproved' => env('APPROVALS_PREAPPROVED', ''),

    // Google calendar ids crear_evento may write to, comma-separated.
    // Anything else is refused before it reaches the approval question.
    'calendar_writable_ids' => env('CALENDAR_WRITABLE_IDS', 'primary'),

    // How long an approval request stays open.
    'ttl_minutes' => (int) env('APPROVALS_TTL_MINUTES', 120),

    // Base URL the phone uses to reach POST /approvals/… (a `tailscale serve
    // --set-path=/approvals` address). Empty = no buttons on the push; approve
    // in chat instead.
    'public_url' => env('APPROVALS_PUBLIC_URL', ''),

];
