<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A workflow's graph before a repair replaced it. Immutable.
 *
 * @property int $id
 * @property int $workflow_id
 * @property int $version
 * @property array<string, mixed> $graph
 * @property list<array{name: string, description: string}> $parameters
 * @property int|null $replaced_by_plan_id
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['workflow_id', 'version', 'graph', 'parameters', 'replaced_by_plan_id'])]
class WorkflowVersion extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new \LogicException('Workflow versions are never deleted.'));
        static::updating(fn (): never => throw new \LogicException('Workflow versions are immutable.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'graph' => 'array',
            'parameters' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }
}
