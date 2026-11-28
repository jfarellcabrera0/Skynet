<?php

namespace Tests\Support;

use App\Services\Google\CalendarEventsWriter;
use Closure;

class FakeCalendarEventsWriter implements CalendarEventsWriter
{
    /** @var list<array<string, mixed>> */
    public array $created = [];

    public ?Closure $handler = null;

    public function create(array $event): array
    {
        if ($this->handler !== null) {
            ($this->handler)($event);
        }

        $this->created[] = $event;

        return ['id' => 'evt'.count($this->created), 'link' => 'https://calendar.test/evt'.count($this->created)];
    }
}
