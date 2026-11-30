<?php

namespace App\Services\Brain;

use Illuminate\Http\Client\ConnectionException as HttpClientConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Thin transport to llama-server's OpenAI-compatible chat API (the `brain`
 * service in docker/models, reached through the loopback gateway).
 *
 * Translates the orchestrator's Ollama-style messages to OpenAI's: assistant
 * tool calls get ids and JSON-string arguments, and each tool result is paired
 * with the id of the call it answers (results follow their calls in order).
 * Typed exception on connect failure or non-2xx, never a silent fallback.
 */
class LlamaServerChatClient implements ChatModel, StructuredChatModel
{
    public function chat(array $messages, array $tools = []): array
    {
        return self::parseMessage($this->complete($messages, $tools));
    }

    public function chatJson(array $messages, array $schema): array
    {
        // A plan is longer than a chat answer; json_schema also needs room.
        $message = $this->complete($messages, [], [
            'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'answer', 'schema' => $schema]],
            'max_tokens' => max(2048, (int) config('brain.llama.max_tokens')),
        ]);
        $decoded = json_decode((string) ($message['content'] ?? ''), true);

        if (! is_array($decoded)) {
            throw new BrainConnectionException('The brain did not answer JSON: '.mb_substr((string) ($message['content'] ?? ''), 0, 200));
        }

        return $decoded;
    }

    /**
     * @param  array<int, array<string, mixed>>  $messages
     * @param  array<int, array<string, mixed>>  $tools
     * @param  array<string, mixed>  $extra  payload overrides
     * @return array<string, mixed> the raw assistant message
     */
    private function complete(array $messages, array $tools, array $extra = []): array
    {
        $payload = [
            'model' => config('brain.llama.model'),
            'messages' => self::toOpenAiMessages($messages),
            'stream' => false,
            'max_tokens' => (int) config('brain.llama.max_tokens'),
            'temperature' => (float) config('brain.llama.temperature'),
            'top_p' => (float) config('brain.llama.top_p'),
            'top_k' => (int) config('brain.llama.top_k'),
            'presence_penalty' => (float) config('brain.llama.presence_penalty'),
            // Qwen3.5 thinks by default; a voice/chat turn wants the answer, not the trace.
            'chat_template_kwargs' => ['enable_thinking' => (bool) config('brain.llama.thinking')],
        ];

        if ($tools !== []) {
            $payload['tools'] = $tools;
        }

        $payload = [...$payload, ...$extra];
        $url = rtrim((string) config('brain.llama.base_url'), '/').'/v1/chat/completions';

        try {
            $response = Http::timeout((int) config('brain.llama.timeout'))
                ->connectTimeout(5)
                ->post($url, $payload);
        } catch (HttpClientConnectionException $e) {
            throw new BrainConnectionException(
                "The brain (llama-server) is not reachable at {$url}. Start docker/models: {$e->getMessage()}",
                previous: $e,
            );
        }

        if (! $response->successful()) {
            throw new BrainConnectionException(
                "The brain (llama-server) answered HTTP {$response->status()}: ".mb_substr($response->body(), 0, 300),
            );
        }

        return (array) $response->json('choices.0.message', []);
    }

    /**
     * @param  array<int, array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    public static function toOpenAiMessages(array $messages): array
    {
        $out = [];
        /** @var list<string> $pendingIds ids of tool calls still waiting for their result */
        $pendingIds = [];

        foreach (array_values($messages) as $index => $message) {
            $role = (string) ($message['role'] ?? 'user');

            if ($role === 'assistant' && ! empty($message['tool_calls'])) {
                $calls = [];

                foreach (array_values((array) $message['tool_calls']) as $i => $call) {
                    $function = (array) ($call['function'] ?? []);
                    $id = (string) ($call['id'] ?? "call_{$index}_{$i}");
                    $pendingIds[] = $id;

                    $calls[] = [
                        'id' => $id,
                        'type' => 'function',
                        'function' => [
                            'name' => (string) ($function['name'] ?? ''),
                            'arguments' => self::encodeArguments($function['arguments'] ?? []),
                        ],
                    ];
                }

                $out[] = ['role' => 'assistant', 'content' => (string) ($message['content'] ?? ''), 'tool_calls' => $calls];

                continue;
            }

            if ($role === 'tool') {
                $out[] = [
                    'role' => 'tool',
                    'tool_call_id' => array_shift($pendingIds) ?? "call_orphan_{$index}",
                    'content' => (string) ($message['content'] ?? ''),
                ];

                continue;
            }

            $out[] = ['role' => $role, 'content' => (string) ($message['content'] ?? '')];
        }

        return $out;
    }

    private static function encodeArguments(mixed $arguments): string
    {
        if (is_string($arguments)) {
            return $arguments;
        }

        $array = is_object($arguments) ? (array) $arguments : (is_array($arguments) ? $arguments : []);

        // An empty argument set must encode as a JSON object, not `[]`.
        return $array === [] ? '{}' : (string) json_encode($array, JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array{content: string, tool_calls: list<array{name: string, arguments: array<string, mixed>}>}
     */
    private static function parseMessage(array $message): array
    {
        $toolCalls = [];

        foreach ((array) ($message['tool_calls'] ?? []) as $call) {
            $function = (array) ($call['function'] ?? []);
            $arguments = $function['arguments'] ?? [];
            $decoded = is_string($arguments) ? json_decode($arguments, true) : $arguments;

            $toolCalls[] = [
                'name' => (string) ($function['name'] ?? ''),
                'arguments' => is_array($decoded) ? $decoded : [],
            ];
        }

        return [
            'content' => (string) ($message['content'] ?? ''),
            'tool_calls' => $toolCalls,
        ];
    }
}
