<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * A one-time pairing code shown by `device:pair`. Used once, never deleted.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $code_hash
 * @property list<string> $scopes
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $used_at
 * @property int|null $device_id
 */
#[Fillable(['user_id', 'name', 'code_hash', 'scopes', 'expires_at', 'used_at', 'device_id'])]
#[Hidden(['code_hash'])]
class DevicePairing extends Model
{
    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new \LogicException('Device pairings are never deleted.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'expires_at' => 'immutable_datetime',
            'used_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
