<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 * @property string|null $session_id
 * @property list<array{tool: string, arguments: array<string, mixed>, result?: array<string, mixed>}> $steps (results let the saved graph reference them)
 * @property CarbonImmutable|null $accepted_at
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['user_id', 'session_id', 'steps', 'accepted_at'])]
class WorkflowOffer extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'steps' => 'array',
            'accepted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
