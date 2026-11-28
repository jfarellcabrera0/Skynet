<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * An external action waiting for approval. Never deleted.
 *
 * @property int $id
 * @property int $user_id
 * @property string $tool
 * @property array<string, mixed> $arguments
 * @property string $summary
 * @property string $token
 * @property string|null $session_id
 * @property string $status
 * @property string|null $decided_via
 * @property array<string, mixed>|null $result
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $decided_at
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['user_id', 'tool', 'arguments', 'summary', 'token', 'session_id', 'status', 'decided_via', 'result', 'expires_at', 'decided_at'])]
#[Hidden(['token'])]
class PendingAction extends Model
{
    public const PENDING = 'pending';

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new \LogicException('Pending actions are never deleted.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'arguments' => 'array',
            'result' => 'array',
            'expires_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
