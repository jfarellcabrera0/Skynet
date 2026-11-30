<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One live or dry run of a workflow graph and its step log. Never deleted.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $workflow_id null for a plan not saved yet
 * @property int|null $resumed_from_id
 * @property string $mode live | dry
 * @property string $status running | done | stopped | failed
 * @property array<string, mixed> $graph
 * @property array<string, mixed> $parameters
 * @property list<array<string, mixed>>|null $steps
 * @property array<string, mixed>|null $failure
 * @property string|null $message
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['user_id', 'workflow_id', 'resumed_from_id', 'mode', 'status', 'graph', 'parameters', 'steps', 'failure', 'message', 'finished_at'])]
class WorkflowRun extends Model
{
    public const LIVE = 'live';

    public const DRY = 'dry';

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new \LogicException('Workflow runs are never deleted.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'graph' => 'array',
            'parameters' => 'array',
            'steps' => 'array',
            'failure' => 'array',
            'finished_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
