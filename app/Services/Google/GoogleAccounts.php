<?php

namespace App\Services\Google;

use App\Models\GoogleToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Stores the tokens of a finished Google consent as an account of the owner.
 *
 * - The same email again updates that account (a reconnect).
 * - A primary account from before emails were stored is claimed by the
 *   first consent (upgrading single-account installs in place).
 * - Otherwise it's a new account; the first one is primary.
 */
class GoogleAccounts
{
    /**
     * @param  array{access_token: string, refresh_token?: string, expires_in: int, scope?: string, id_token?: string}  $payload
     */
    public function link(User $user, array $payload): GoogleToken
    {
        $email = self::emailFrom($payload['id_token'] ?? null);

        return DB::transaction(function () use ($user, $payload, $email): GoogleToken {
            $existing = ($email !== null
                ? GoogleToken::query()->where('user_id', $user->id)->where('email', $email)->first()
                : null)
                ?? GoogleToken::query()->where('user_id', $user->id)->where('is_primary', true)->whereNull('email')->first()
                ?? ($email === null ? GoogleToken::primary() : null);

            $attributes = [
                'access_token' => $payload['access_token'],
                'expires_at' => now()->addSeconds($payload['expires_in']),
                'scopes' => array_values(array_filter(explode(' ', $payload['scope'] ?? ''))),
            ];
            if ($email !== null) {
                $attributes['email'] = $email;
            }

            if ($existing !== null) {
                // Google omits refresh_token on a repeat consent; keep the stored one.
                if (isset($payload['refresh_token'])) {
                    $attributes['refresh_token'] = $payload['refresh_token'];
                }
                $existing->update($attributes);

                return $existing;
            }

            return GoogleToken::create([
                ...$attributes,
                'user_id' => $user->id,
                'refresh_token' => $payload['refresh_token'] ?? '',
                'is_primary' => ! GoogleToken::query()->where('user_id', $user->id)->exists(),
            ]);
        });
    }

    /**
     * The email claim of an id_token. It comes straight from Google's token
     * endpoint over TLS in the same exchange, so the signature isn't checked.
     */
    public static function emailFrom(?string $idToken): ?string
    {
        $parts = explode('.', (string) $idToken);
        if (count($parts) !== 3) {
            return null;
        }

        $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);
        $email = is_array($claims) ? ($claims['email'] ?? null) : null;

        return is_string($email) && $email !== '' ? mb_strtolower($email) : null;
    }
}
