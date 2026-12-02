<?php

namespace App\Models;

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
 * @property string $signature
 * @property string $status
 * @property int $runs
 * @property CarbonImmutable|null $last_run_at
 */
#[Fillable(['user_id', 'workflow_offer_id', 'name', 'description', 'parameters', 'steps', 'signature', 'status', 'runs', 'last_run_at'])]
class Workflow extends Model
{
    public const ACTIVE = 'active';

    public const BROKEN = 'broken';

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
            'last_run_at' => 'immutable_datetime',
        ];
    }

    public function toolName(): string
    {
        return 'flujo_'.$this->name;
    }
}
