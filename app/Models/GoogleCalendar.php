<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One calendar of a connected Google account, and whether Skynet reads it.
 *
 * @property int $id
 * @property int $google_token_id
 * @property string $calendar_id
 * @property string $summary
 * @property string|null $color
 * @property bool $is_primary
 * @property bool $selected
 */
#[Fillable(['google_token_id', 'calendar_id', 'summary', 'color', 'is_primary', 'selected'])]
class GoogleCalendar extends Model
{
    /**
     * @return BelongsTo<GoogleToken, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(GoogleToken::class, 'google_token_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'selected' => 'boolean',
        ];
    }
}
