<?php

namespace App\Models;

use App\Observations\AppendOnlyViolation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Append-only record of an external action and how it was decided.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $pending_action_id
 * @property string $tool
 * @property string $effect
 * @property array<string, mixed> $arguments
 * @property string $decision
 * @property array<string, mixed>|null $result
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['user_id', 'pending_action_id', 'tool', 'effect', 'arguments', 'decision', 'result'])]
class ActionAudit extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'action_audit';

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new AppendOnlyViolation('The action audit is append-only.'));
        static::updating(fn (): never => throw new AppendOnlyViolation('The action audit is append-only.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'arguments' => 'array',
            'result' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }
}
