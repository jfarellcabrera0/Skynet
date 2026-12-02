<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string|null $email
 * @property bool $is_primary
 * @property string|null $access_token
 * @property string $refresh_token
 * @property Carbon|null $expires_at
 * @property array<int, string> $scopes
 */
#[Fillable(['user_id', 'email', 'is_primary', 'access_token', 'refresh_token', 'expires_at', 'scopes'])]
#[Hidden(['access_token', 'refresh_token'])]
class GoogleToken extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * Encrypted casts store AES-256-GCM ciphertext under APP_KEY. Rotating
     * APP_KEY bricks every stored token (loud DecryptException) — back up the
     * key before rotation.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'expires_at' => 'datetime',
            'scopes' => 'array',
            'is_primary' => 'boolean',
        ];
    }

    /**
     * The main account: Gmail and crear_evento use it. The first connected
     * account is primary; older single-account installs have one row.
     */
    public static function primary(): ?self
    {
        return self::query()->orderByDesc('is_primary')->orderBy('id')->first();
    }

    /**
     * @return HasMany<GoogleCalendar, $this>
     */
    public function calendars(): HasMany
    {
        return $this->hasMany(GoogleCalendar::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
