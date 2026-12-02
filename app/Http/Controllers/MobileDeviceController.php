<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Services\Devices\DevicePairingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Pairing and identity for the Android apps (/mobile).
 */
class MobileDeviceController extends Controller
{
    /** Trade a one-time pairing code (from the QR code) for a device token. */
    public function pair(Request $request, DevicePairingService $pairing): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:255'],
            'device_name' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $paired = $pairing->complete($validated['code'], $validated['device_name'] ?? null);

        if ($paired === null) {
            return response()->json(['error' => 'invalid_pairing_code'], 422);
        }

        return response()->json([
            'token' => $paired['token'],
            'device' => self::describe($paired['device']),
        ], 201);
    }

    /** Who this token is: the device, its scopes, and the server it reached. */
    public function me(Request $request): JsonResponse
    {
        /** @var Device $device */
        $device = $request->attributes->get('device');

        return response()->json([
            'device' => self::describe($device),
            'server' => [
                'name' => (string) config('app.name'),
                'timezone' => (string) config('app.assistant_timezone'),
            ],
        ]);
    }

    /** Unpair from the phone: the token revokes itself and stops working at once. */
    public function revoke(Request $request): Response
    {
        /** @var Device $device */
        $device = $request->attributes->get('device');
        $device->update(['revoked_at' => CarbonImmutable::now()]);

        return response()->noContent();
    }

    /**
     * @return array{id: int, name: string, scopes: list<string>, paired_at: string|null}
     */
    private static function describe(Device $device): array
    {
        return [
            'id' => $device->id,
            'name' => $device->name,
            'scopes' => $device->scopes,
            'paired_at' => $device->created_at?->toIso8601String(),
        ];
    }
}
