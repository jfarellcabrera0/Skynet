<?php

namespace App\Http\Middleware;

use App\Models\Device;
use App\Services\Devices\DevicePairingService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards /mobile/*: the request must carry an active device token
 * (`Authorization: Bearer …`) with the scope the route asks for, as in
 * `device:lab`. A browser can't attach that header cross-site without a
 * CORS preflight, which the app never answers, so a web page can't drive
 * these routes even when the phone's browser can reach them.
 *
 * The device is available to controllers as `$request->attributes->get('device')`.
 */
class AuthenticateDevice
{
    /** Refresh last_seen_at at most this often, to keep reads cheap. */
    private const SEEN_RESOLUTION_SECONDS = 60;

    public function __construct(private readonly DevicePairingService $pairing) {}

    public function handle(Request $request, Closure $next, string $scope = Device::SCOPE_CHAT): Response
    {
        $device = $this->pairing->authenticate((string) $request->bearerToken());

        if ($device === null) {
            return response()->json(['error' => 'unauthenticated'], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        if (! $device->hasScope($scope)) {
            return response()->json(['error' => 'forbidden_scope', 'scope' => $scope], 403);
        }

        $now = CarbonImmutable::now();
        if ($device->last_seen_at === null || $device->last_seen_at->diffInSeconds($now) >= self::SEEN_RESOLUTION_SECONDS) {
            $device->forceFill(['last_seen_at' => $now])->save();
        }

        $request->attributes->set('device', $device);

        return $next($request);
    }
}
