<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One scheduled reminder for a calendar event version. Never deleted: a
 * reminder that no longer applies changes status.
 *
 * @property int $id
 * @property int $user_id
 * @property int $observation_id
 * @property string $subject_key
 * @property int $days_before
 * @property CarbonImmutable $remind_at
 * @property CarbonImmutable $event_start
 * @property string $title
 * @property string $body
 * @property string $status
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['user_id', 'observation_id', 'subject_key', 'days_before', 'remind_at', 'event_start', 'title', 'body', 'status', 'sent_at'])]
class Reminder extends Model
{
    public const PENDING = 'pending';

    public const SENT = 'sent';

    public const SUPERSEDED = 'superseded';

    public const CANCELLED = 'cancelled';

    protected static function booted(): void
    {
        static::deleting(function (): never {
            throw new \LogicException('Reminders are never deleted; change their status instead.');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'remind_at' => 'immutable_datetime',
            'event_start' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
