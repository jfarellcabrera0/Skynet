<?php

return [

    /*
    | Importance-based calendar reminders. Every calendar event version is
    | classified once (keyword rules; "model" also asks the local brain about
    | events the rules call routine) and reminders are scheduled from the
    | category's lead times or the owner's own rules (configurar_avisos).
    */

    // rules | model. "model" costs one short brain call per unrecognised event.
    'classifier' => env('REMINDERS_CLASSIFIER', 'rules'),

    // Hour of the day (assistant timezone) that "N days before" reminders go out.
    'send_hour' => (int) env('REMINDERS_SEND_HOUR', 9),

    // Upper bounds for configurar_avisos.
    'max_days_before' => (int) env('REMINDERS_MAX_DAYS_BEFORE', 365),
    'max_reminders_per_rule' => (int) env('REMINDERS_MAX_PER_RULE', 5),

];
