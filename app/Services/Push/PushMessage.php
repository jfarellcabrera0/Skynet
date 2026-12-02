<?php

namespace App\Services\Push;

/**
 * One notification for the phone. Priority follows ntfy's 1 (min) to 5 (max)
 * scale; tags that match emoji shortcodes ("calendar", "package") render as
 * emoji in the ntfy app.
 */
final readonly class PushMessage
{
    public const PRIORITY_DEFAULT = 3;

    public const PRIORITY_HIGH = 4;

    /**
     * @param  list<string>  $tags
     */
    public function __construct(
        public string $title,
        public string $body,
        public int $priority = self::PRIORITY_DEFAULT,
        public array $tags = [],
        public ?string $clickUrl = null,
    ) {}
}
