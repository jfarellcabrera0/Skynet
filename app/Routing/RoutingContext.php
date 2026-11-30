<?php

namespace App\Routing;

/**
 * What the router knows about the conversation besides the new message.
 */
final class RoutingContext
{
    /**
     * @param  list<string>  $previousLeaves  leaves routed for the previous turn
     */
    public function __construct(
        public readonly ?string $sessionId = null,
        public readonly ?int $userId = null,
        public readonly ?string $previousUser = null,
        public readonly ?string $previousAssistant = null,
        public readonly array $previousLeaves = [],
    ) {}
}
