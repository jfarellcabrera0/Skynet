<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Stateful conversation thread persistence (D1/D2/D3).
 *
 * resolve() maps an optional client session id to a Conversation, falling back
 * to a fixed 'default' session when the id is omitted or blank so stateless
 * single-turn behaviour is unchanged. history() returns the thread oldest to
 * newest (ORDER BY created_at,id) so the orchestrator can rebuild multi-turn
 * context. append() records one message (user or assistant) with an optional
 * JSON tool trace. Single tenant: ownership is pinned by the passed user id
 * (User::query()->first() precedent).
 */
class ConversationService
{
    public function __construct(
        private readonly Conversation $conversation,
    ) {}

    /**
     * Resolve (or create) the conversation for a session id.
     *
     * '' and null both map to the fixed 'default' session (spec: omitted id ->
     * default; backward compatible).
     */
    public function resolve(?string $sessionId, int $userId): Conversation
    {
        $key = ($sessionId === null || $sessionId === '') ? 'default' : $sessionId;

        return $this->conversation->firstOrCreate([
            'session_id' => $key,
            'user_id' => $userId,
        ]);
    }

    /**
     * The full thread for a conversation, oldest to newest. `route` holds the
     * routing-tree leaves of assistant turns (ToolRouter follow-ups).
     *
     * @return list<array{role: string, content: string, tool_trace: array<int, mixed>|null, route: list<string>|null}>
     */
    public function history(Conversation $conversation): array
    {
        return array_values($conversation->messages()
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (Message $message): array => [
                'role' => $message->role,
                'content' => $message->content,
                'tool_trace' => $message->tool_trace,
                'route' => $message->route,
            ])
            ->all());
    }

    /**
     * The last $limit messages for a conversation, oldest to newest.
     *
     * Read-only display cap (ORDER BY created_at DESC, id DESC LIMIT $limit,
     * then reversed). Returns the same {role, content, tool_trace} shape as
     * history(), but never caps the full-thread contract history() provides
     * for model-context rebuilds.
     *
     * @return list<array{role: string, content: string, tool_trace: array<int, mixed>|null}>
     */
    public function recent(Conversation $conversation, int $limit = 10): array
    {
        return $conversation->messages()
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->take($limit)
            ->get()
            ->reverse()
            ->values()
            ->map(fn (Message $message): array => [
                'role' => $message->role,
                'content' => $message->content,
                'tool_trace' => $message->tool_trace,
            ])
            ->all();
    }

    /**
     * The owner's threads, most recently active first, each with its first
     * user message as a title and the last message as a preview.
     *
     * @return list<array{session_id: string, title: string, preview: string, message_count: int, updated_at: string|null}>
     */
    public function sessions(int $userId, int $limit = 50): array
    {
        $conversations = $this->conversation->newQuery()
            ->where('user_id', $userId)
            ->whereHas('messages')
            ->withCount('messages')
            ->withMax('messages', 'created_at')
            ->orderByDesc('messages_max_created_at')
            ->orderByDesc('id')
            ->take($limit)
            ->get();

        return array_values($conversations->map(function (Conversation $conversation): array {
            $first = $conversation->messages()->where('role', 'user')->orderBy('created_at')->orderBy('id')->value('content');
            $last = $conversation->messages()->orderByDesc('created_at')->orderByDesc('id')->value('content');
            $updatedAt = $conversation->getAttribute('messages_max_created_at');

            return [
                'session_id' => $conversation->session_id,
                'title' => Str::limit(trim((string) $first), 80),
                'preview' => Str::limit(trim((string) $last), 120),
                'message_count' => (int) $conversation->getAttribute('messages_count'),
                'updated_at' => $updatedAt !== null ? CarbonImmutable::parse((string) $updatedAt)->toIso8601String() : null,
            ];
        })->all());
    }

    /**
     * Append a message to a conversation.
     *
     * @param  array<int, mixed>|null  $trace
     * @param  list<string>|null  $route  routing-tree leaves (assistant turns)
     */
    public function append(Conversation $conversation, string $role, string $content, ?array $trace = null, ?array $route = null): void
    {
        $conversation->messages()->create([
            'role' => $role,
            'content' => $content,
            'tool_trace' => $trace,
            'route' => $route,
        ]);
    }
}
