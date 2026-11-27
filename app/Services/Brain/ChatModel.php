<?php

namespace App\Services\Brain;

/**
 * Seam for the main LLM ("brain"). The orchestrator and the focused extractors
 * talk to this, never to a vendor client, so the backend is a config switch
 * (`brain.driver`): llama-server (local Docker stack) or Ollama.
 *
 * Messages use the orchestrator's (Ollama-style) shape: assistant tool calls are
 * `{function: {name, arguments: object}}` and tool results are
 * `{role: 'tool', content, tool_name}`. Adapters translate as needed.
 */
interface ChatModel
{
    /**
     * @param  array<int, array<string, mixed>>  $messages
     * @param  array<int, array<string, mixed>>  $tools  JSON-Schema tool definitions (`{type: 'function', function: {...}}`)
     * @return array{content: string, tool_calls: list<array{name: string, arguments: array<string, mixed>}>}
     *
     * @throws \RuntimeException when the backend is unreachable or rejects the request
     */
    public function chat(array $messages, array $tools = []): array;
}
