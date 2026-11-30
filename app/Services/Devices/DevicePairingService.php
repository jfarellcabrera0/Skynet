<?php

namespace App\Services\Devices;

use App\Models\Device;
use App\Models\DevicePairing;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pairs the Android apps with the owner's Skynet.
 *
 * `device:pair` starts a pairing: a one-time code that the PC shows as a QR
 * code. The phone sends the code to POST /mobile/pair and gets back a device
 * token, which it sends as a Bearer token from then on. Only SHA-256 hashes of
 * codes and tokens are stored, so a database dump can't impersonate a phone.
 */
class DevicePairingService
{
    /**
     * @param  list<string>  $scopes
     */
    public function start(User $user, string $name, array $scopes, ?int $ttlMinutes = null): PairingCode
    {
        $code = Str::random(32);
        $expiresAt = CarbonImmutable::now()->addMinutes($ttlMinutes ?? (int) config('mobile.pairing_ttl_minutes'));

        DevicePairing::create([
            'user_id' => $user->id,
            'name' => $name,
            'code_hash' => self::hash($code),
            'scopes' => array_values(array_unique($scopes)),
            'expires_at' => $expiresAt,
        ]);

        return new PairingCode($code, self::baseUrl(), $expiresAt);
    }

    /**
     * Trade a pairing code for a new device and its token. Null when the code
     * is unknown, already used or expired.
     *
     * @return array{device: Device, token: string}|null
     */
    public function complete(string $code, ?string $deviceName = null): ?array
    {
        return DB::transaction(function () use ($code, $deviceName): ?array {
            $pairing = DevicePairing::query()
                ->where('code_hash', self::hash($code))
                ->lockForUpdate()
                ->first();

            if ($pairing === null || $pairing->used_at !== null || $pairing->expires_at->isPast()) {
                return null;
            }

            $token = Str::random(64);
            $device = Device::create([
                'user_id' => $pairing->user_id,
                'name' => filled($deviceName) ? Str::limit((string) $deviceName, 100, '') : $pairing->name,
                'token_hash' => self::hash($token),
                'scopes' => $pairing->scopes,
                'last_seen_at' => CarbonImmutable::now(),
            ]);

            $pairing->update(['used_at' => CarbonImmutable::now(), 'device_id' => $device->id]);

            return ['device' => $device, 'token' => $token];
        });
    }

    /** The active device a Bearer token belongs to, if any. */
    public function authenticate(string $token): ?Device
    {
        if ($token === '') {
            return null;
        }

        $device = Device::query()->where('token_hash', self::hash($token))->first();

        return $device !== null && ! $device->isRevoked() ? $device : null;
    }

    /** Where the phone reaches the mobile API: the public URL plus /mobile. */
    public static function baseUrl(): string
    {
        $public = trim((string) config('mobile.public_url'));
        $root = $public !== '' ? $public : (string) config('app.url');

        return rtrim($root, '/').'/mobile';
    }

    public static function usesPublicUrl(): bool
    {
        return trim((string) config('mobile.public_url')) !== '';
    }

    private static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }
}
