<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * A phone paired with Skynet (the Android apps). Revoked, never deleted.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $token_hash
 * @property list<string> $scopes
 * @property CarbonImmutable|null $last_seen_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['user_id', 'name', 'token_hash', 'scopes', 'last_seen_at', 'revoked_at'])]
#[Hidden(['token_hash'])]
class Device extends Model
{
    /** Chat, voice and history: what the production app needs. */
    public const SCOPE_CHAT = 'chat';

    /** The test lab's direct tool runs, on top of chat. */
    public const SCOPE_LAB = 'lab';

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new \LogicException('Devices are revoked, never deleted.'));
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'last_seen_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
