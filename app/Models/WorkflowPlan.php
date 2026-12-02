<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A planned workflow waiting for the user's approval. With a workflow_id
 * it is a repair of that workflow. Never deleted.
 *
 * @property int $id
 * @property int $user_id
 * @property string|null $session_id
 * @property int|null $workflow_id
 * @property int|null $dry_run_id
 * @property string $objective
 * @property string $name
 * @property string $description
 * @property list<array{name: string, description: string, ejemplo: string}> $parameters
 * @property array<string, mixed> $graph
 * @property string $status
 * @property CarbonImmutable|null $decided_at
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['user_id', 'session_id', 'workflow_id', 'dry_run_id', 'objective', 'name', 'description', 'parameters', 'graph', 'status', 'decided_at'])]
class WorkflowPlan extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const SUPERSEDED = 'superseded';

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new \LogicException('Workflow plans are never deleted.'));
    }

    /**
     * The latest pending plan of a session, if recent enough to answer.
     */
    public static function pendingFor(?string $sessionId, ?int $userId = null): ?self
    {
        if ($sessionId === null) {
            return null;
        }

        return self::query()
            ->where('session_id', $sessionId)
            ->when($userId !== null, fn ($query) => $query->where('user_id', $userId))
            ->where('status', self::PENDING)
            ->where('created_at', '>=', CarbonImmutable::now()->subDay())
            ->orderByDesc('id')
            ->first();
    }

    /** @return array<string, string> parameter name => the value from the request */
    public function parameterValues(): array
    {
        $values = [];

        foreach ($this->parameters as $param) {
            $values[$param['name']] = (string) $param['ejemplo'];
        }

        return $values;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'parameters' => 'array',
            'graph' => 'array',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
