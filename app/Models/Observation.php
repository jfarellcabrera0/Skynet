<?php

namespace App\Models;

use App\Observations\AppendOnlyViolation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One append-only life-log fact (see the observations migration).
 *
 * Write through ObservationStore, which handles versioning and dedupe. The
 * model refuses deletes and any update other than a single retraction, and
 * database triggers back that up for query-builder writes.
 *
 * @property int $id
 * @property int $user_id
 * @property string $source
 * @property string $kind
 * @property string $subject_key
 * @property CarbonImmutable $occurred_at
 * @property array<string, mixed> $payload
 * @property string $dedupe_key
 * @property int|null $supersedes_id
 * @property CarbonImmutable|null $retracted_at
 * @property string|null $retraction_reason
 * @property CarbonImmutable|null $created_at
 */
#[Fillable([
    'user_id', 'source', 'kind', 'subject_key', 'occurred_at', 'payload',
    'dedupe_key', 'supersedes_id', 'retracted_at', 'retraction_reason',
])]
class Observation extends Model
{
    public const UPDATED_AT = null;

    /** The only columns a retraction may set. */
    private const RETRACTION_COLUMNS = ['retracted_at', 'retraction_reason'];

    protected static function booted(): void
    {
        static::deleting(function (): never {
            throw new AppendOnlyViolation('Observations are append-only: delete is not allowed.');
        });

        static::updating(function (Observation $observation): void {
            $changed = array_keys($observation->getDirty());

            if (array_diff($changed, self::RETRACTION_COLUMNS) !== []) {
                throw new AppendOnlyViolation('Observations are append-only: only retraction may change a row.');
            }

            if ($observation->getOriginal('retracted_at') !== null) {
                throw new AppendOnlyViolation('Observations are append-only: a retraction is final.');
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'occurred_at' => 'immutable_datetime',
            'retracted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The previous version of the same subject, if any.
     *
     * @return BelongsTo<Observation, $this>
     */
    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(Observation::class, 'supersedes_id');
    }
}
