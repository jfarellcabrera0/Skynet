<?php

namespace App\Observations\Collectors;

use App\Models\Message;
use App\Models\User;
use App\Observations\Collector;
use App\Observations\CollectorBatch;
use App\Observations\ObservationData;
use Carbon\CarbonImmutable;

/**
 * Copies chat messages into the life log, resuming after the last message id
 * it saw. The messages table cascades on conversation delete; this copy is
 * the permanent one.
 */
class ConversationCollector implements Collector
{
    public const NAME = 'conversations';

    public function name(): string
    {
        return self::NAME;
    }

    public function collect(User $user, ?string $cursor): CollectorBatch
    {
        $afterId = (int) ($cursor ?? 0);

        $messages = Message::query()
            ->with('conversation')
            ->whereHas('conversation', fn ($query) => $query->where('user_id', $user->id))
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit(config('observations.conversations.batch_size'))
            ->get();

        $observations = [];

        foreach ($messages as $message) {
            $observations[] = new ObservationData(
                source: self::NAME,
                kind: $message->role.'_message',
                subjectKey: 'message:'.$message->id,
                occurredAt: CarbonImmutable::parse($message->created_at ?? 'now'),
                payload: [
                    'message_id' => $message->id,
                    'session_id' => $message->conversation?->session_id,
                    'role' => $message->role,
                    'content' => $message->content,
                    'tool_trace' => $message->tool_trace,
                ],
            );
        }

        $last = $messages->last();

        return new CollectorBatch($observations, $last !== null ? (string) $last->id : $cursor);
    }
}
