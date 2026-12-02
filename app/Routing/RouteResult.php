<?php

namespace App\Routing;

/**
 * The tools chosen for one turn and why.
 *
 * $tools null means "every registered tool" (routing off, or an explicit
 * tool list from the lab took over). An empty list means no tools at all:
 * Laya judged the message to be plain chat.
 *
 * Reasons: routed, continued (follow-up to the previous turn), decomposed
 * (several requests, routed one by one), none (plain chat), and the
 * widening ones: fallback_uncertain, fallback_unavailable, fallback_empty_tree;
 * plus disabled and manual when routing didn't run.
 */
final class RouteResult
{
    /**
     * @param  list<string>|null  $tools
     * @param  list<string>  $leaves  tree paths chosen, e.g. ['agenda.crear']
     * @param  list<string>  $requests  the sub-requests, when the message was split
     */
    public function __construct(
        public readonly ?array $tools,
        public readonly array $leaves,
        public readonly string $reason,
        public readonly int $decisionCalls = 0,
        public readonly float $decisionMs = 0.0,
        public readonly array $requests = [],
    ) {}

    public static function untouched(string $reason): self
    {
        return new self(null, [], $reason);
    }

    /**
     * @return array{reason: string, leaves: list<string>, tools: list<string>|null, decision_calls: int, decision_ms: float, requests?: list<string>}
     */
    public function toArray(): array
    {
        $out = [
            'reason' => $this->reason,
            'leaves' => $this->leaves,
            'tools' => $this->tools,
            'decision_calls' => $this->decisionCalls,
            'decision_ms' => round($this->decisionMs, 1),
        ];

        if ($this->requests !== []) {
            $out['requests'] = $this->requests;
        }

        return $out;
    }
}
