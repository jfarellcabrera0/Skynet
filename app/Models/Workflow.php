<?php

namespace App\Models;

use App\Workflows\Graph\WorkflowGraph;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A saved recipe, replayed as the tool flujo_<name>. Never deleted.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $workflow_offer_id
 * @property string $name
 * @property string $description
 * @property list<array{name: string, description: string}> $parameters
 * @property list<array{tool: string, arguments: array<string, mixed>}> $steps
 * @property array<string, mixed>|null $graph
 * @property int $version
 * @property string $signature
 * @property string $status
 * @property int $runs
 * @property int $consecutive_failures
 * @property CarbonImmutable|null $last_run_at
 */
#[Fillable(['user_id', 'workflow_offer_id', 'name', 'description', 'parameters', 'steps', 'graph', 'version', 'signature', 'status', 'runs', 'consecutive_failures', 'last_run_at'])]
class Workflow extends Model
{
    public const ACTIVE = 'active';

    public const BROKEN = 'broken';

    /** Failed workflows.failures_before_repair runs in a row; hidden until repaired. */
    public const NEEDS_REPAIR = 'needs_repair';

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new \LogicException('Workflows are never deleted; turn them off instead.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'parameters' => 'array',
            'steps' => 'array',
            'graph' => 'array',
            'last_run_at' => 'immutable_datetime',
        ];
    }

    /**
     * The workflow as a graph. Rows saved before graphs existed are read as
     * a linear graph built from their steps.
     *
     * @return array<string, mixed>
     */
    public function graph(): array
    {
        return $this->graph ?? WorkflowGraph::fromLegacy($this->steps);
    }

    /** @return list<string> */
    public function parameterNames(): array
    {
        return array_map(fn (array $p): string => (string) $p['name'], $this->parameters);
    }

    public function toolName(): string
    {
        return 'flujo_'.$this->name;
    }
}
