<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A reminder correction the owner dictated. Append-only: the newest rule
 * matching an event wins.
 *
 * @property int $id
 * @property int $user_id
 * @property string $pattern
 * @property list<int> $days_before
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['user_id', 'pattern', 'days_before'])]
class ReminderRule extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::deleting(function (): never {
            throw new \LogicException('Reminder rules are append-only.');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'days_before' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }
}
