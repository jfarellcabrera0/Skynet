<?php

namespace App\Reminders;

final readonly class Classification
{
    /**
     * @param  string  $classifiedBy  rules | model
     */
    public function __construct(
        public EventCategory $category,
        public string $classifiedBy,
    ) {}
}
