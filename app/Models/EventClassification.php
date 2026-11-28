<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * The category given to one calendar event version, written once.
 *
 * @property int $id
 * @property int $user_id
 * @property int $observation_id
 * @property string $subject_key
 * @property string $category
 * @property int $importance
 * @property string $classified_by
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['user_id', 'observation_id', 'subject_key', 'category', 'importance', 'classified_by'])]
class EventClassification extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }
}
