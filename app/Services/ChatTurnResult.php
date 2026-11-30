<?php

namespace App\Services;

/**
 * Immutable outcome of one chat turn.
 *
 * @param  list<array{name: string, arguments: array<string, mixed>, result: array<string, mixed>, duration_ms?: float}>  $toolCalls
 * @param  list<array{role: string, content: string, tool_trace: array<int, mixed>|null}>  $history
 * @param  array{brain_calls: int, brain_ms: float, tools_ms: float, route?: array<string, mixed>}|null  $metrics  where the turn's time went, and the tool route
 */
final class ChatTurnResult
{
    /**
     * @param  list<array{name: string, arguments: array<string, mixed>, result: array<string, mixed>, duration_ms?: float}>  $toolCalls
     * @param  list<array{role: string, content: string, tool_trace: array<int, mixed>|null}>  $history
     * @param  array{brain_calls: int, brain_ms: float, tools_ms: float, route?: array<string, mixed>}|null  $metrics
     */
    public function __construct(
        public readonly string $reply,
        public readonly array $toolCalls = [],
        public readonly array $history = [],
        public readonly ?string $sessionId = null,
        public readonly ?array $metrics = null,
    ) {}

    /** Contract shape for POST /chat responses. */
    public function toArray(): array
    {
        return [
            'reply' => $this->reply,
            'tool_calls' => $this->toolCalls,
            'session_id' => $this->sessionId,
            'history' => $this->history,
            'metrics' => $this->metrics,
        ];
    }
}
