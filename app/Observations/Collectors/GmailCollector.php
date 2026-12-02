<?php

namespace App\Observations\Collectors;

use App\Models\User;
use App\Observations\Collector;
use App\Observations\CollectorBatch;
use App\Observations\ObservationData;
use App\Services\Gmail\GmailMessagesReader;
use Carbon\CarbonImmutable;

/**
 * Records which emails arrived (sender, subject, Gmail's short snippet) into
 * the life log; never the body. Re-reads a rolling window on every run (the
 * store deduplicates), skipping spam and promotions by default.
 */
class GmailCollector implements Collector
{
    public const NAME = 'gmail';

    public function __construct(private readonly GmailMessagesReader $reader) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function collect(User $user, ?string $cursor): CollectorBatch
    {
        $messages = $this->reader->search(
            (string) config('observations.gmail.query'),
            (int) config('observations.gmail.max_messages'),
        );

        $observations = [];

        foreach ($messages as $message) {
            if ($message['id'] === '') {
                continue;
            }

            try {
                $at = $message['date'] !== null ? CarbonImmutable::parse($message['date']) : CarbonImmutable::now();
            } catch (\Throwable) {
                $at = CarbonImmutable::now();
            }

            $observations[] = new ObservationData(
                source: self::NAME,
                kind: 'email',
                subjectKey: 'gmail:'.$message['id'],
                occurredAt: $at,
                payload: [
                    'id' => $message['id'],
                    'from' => mb_substr($message['from'], 0, 200),
                    'subject' => mb_substr($message['subject'], 0, 300),
                    'snippet' => mb_substr($message['snippet'], 0, (int) config('observations.gmail.snippet_chars')),
                ],
            );
        }

        return new CollectorBatch($observations, $cursor);
    }
}
