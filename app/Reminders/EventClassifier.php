<?php

namespace App\Reminders;

/**
 * Decides an event's category once per event version.
 */
interface EventClassifier
{
    /**
     * @param  array<string, mixed>  $event  Calendar event payload (title, location, all_day…)
     */
    public function classify(array $event): Classification;
}
