<?php

namespace App\Observations;

use App\Models\Observation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * The only writer of the life log.
 *
 * record() compares a fact with the latest version of its subject:
 *  - same content → nothing is written (repeated polls are free);
 *  - new subject or changed content → a new row, linked to the previous
 *    version through supersedes_id.
 *
 * The dedupe key hashes the content plus the superseded version id, so two
 * concurrent runs that see the same latest version compute the same key and
 * the UNIQUE index lets only one of them insert.
 */
class ObservationStore
{
    public function record(User $user, ObservationData $data): RecordOutcome
    {
        $latest = $this->current($user, $data->source, $data->subjectKey);
        $dedupeKey = self::dedupeKey($data, $latest?->id);

        if ($latest !== null && $latest->dedupe_key === self::dedupeKey($data, $latest->supersedes_id)) {
            return new RecordOutcome($latest, created: false);
        }

        try {
            $observation = Observation::create([
                'user_id' => $user->id,
                'source' => $data->source,
                'kind' => $data->kind,
                'subject_key' => $data->subjectKey,
                // Stored in UTC (app.timezone); Eloquent writes the wall clock as-is.
                'occurred_at' => $data->occurredAt->utc(),
                'payload' => $data->payload,
                'dedupe_key' => $dedupeKey,
                'supersedes_id' => $latest?->id,
            ]);
        } catch (UniqueConstraintViolationException) {
            // A concurrent run recorded the same version first.
            $existing = Observation::query()
                ->where('user_id', $user->id)
                ->where('source', $data->source)
                ->where('dedupe_key', $dedupeKey)
                ->firstOrFail();

            return new RecordOutcome($existing, created: false);
        }

        return new RecordOutcome($observation, created: true);
    }

    /**
     * Latest version of a subject (retracted or not), or null if never seen.
     */
    public function current(User $user, string $source, string $subjectKey): ?Observation
    {
        return Observation::query()
            ->where('user_id', $user->id)
            ->where('source', $source)
            ->where('subject_key', $subjectKey)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Soft-retract a wrong fact. Final: a retraction cannot be undone or edited.
     */
    public function retract(Observation $observation, string $reason): Observation
    {
        $observation->retracted_at = CarbonImmutable::now();
        $observation->retraction_reason = mb_substr($reason, 0, 255);
        $observation->save();

        return $observation;
    }

    private static function dedupeKey(ObservationData $data, ?int $supersedesId): string
    {
        return hash('sha256', (string) json_encode([
            $data->kind,
            $data->subjectKey,
            $data->occurredAt->utc()->format(DATE_ATOM),
            self::canonical($data->payload),
            $supersedesId,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Sort map keys recursively so key order never creates a new version.
     */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::canonical(...), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
