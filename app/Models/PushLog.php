<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $notification_id
 * @property string $type
 * @property string $title
 * @property string $status
 * @property int $priority
 * @property string|null $token
 * @property string|null $feedback
 * @property CarbonImmutable|null $feedback_at
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['user_id', 'notification_id', 'type', 'title', 'status', 'priority', 'token', 'feedback', 'feedback_at'])]
#[Hidden(['token'])]
class PushLog extends Model
{
    protected $table = 'push_log';

    public const NOT_USEFUL = 'not_useful';

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new \LogicException('The push log is never deleted.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'feedback_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
