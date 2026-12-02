<?php

namespace App\Http\Controllers;

use App\Models\LocationPoint;
use App\Models\User;
use App\Observations\ObservationData;
use App\Observations\ObservationStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * OwnTracks HTTP mode endpoint (https://owntracks.org/booklet/tech/http/).
 *
 * - location messages go into the GPS buffer;
 * - transition messages (entering or leaving a region set up in the app) are
 *   recorded straight into the life log;
 * - everything else is acknowledged and ignored.
 *
 * The app expects 200 with a JSON array (messages to hand back to the phone);
 * we never send any. Auth is HTTP Basic against config/location.php.
 */
class OwntracksController extends Controller
{
    public function store(Request $request, ObservationStore $store): JsonResponse
    {
        if (! $this->authorised($request)) {
            return response()->json(['error' => 'unauthorized'], 401, ['WWW-Authenticate' => 'Basic realm="skynet"']);
        }

        $user = User::query()->first();

        if ($user === null) {
            return response()->json([]);
        }

        $message = $request->json()->all();
        $device = $this->device($request, $message);

        match ($message['_type'] ?? null) {
            'location' => $this->location($user, $message, $device),
            'transition' => $this->transition($user, $store, $message, $device),
            default => null,
        };

        return response()->json([]);
    }

    private function authorised(Request $request): bool
    {
        $password = (string) config('location.owntracks.password', '');

        if ($password === '') {
            return false;
        }

        return hash_equals((string) config('location.owntracks.username'), (string) $request->getUser())
            && hash_equals($password, (string) $request->getPassword());
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function device(Request $request, array $message): ?string
    {
        $device = $request->header('X-Limit-D') ?? ($message['tid'] ?? null);

        return is_string($device) && $device !== '' ? mb_substr($device, 0, 32) : null;
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function location(User $user, array $message, ?string $device): void
    {
        $lat = $message['lat'] ?? null;
        $lon = $message['lon'] ?? null;
        $tst = $message['tst'] ?? null;

        if (! is_numeric($lat) || ! is_numeric($lon) || ! is_numeric($tst)
            || abs((float) $lat) > 90 || abs((float) $lon) > 180) {
            return;
        }

        $accuracy = is_numeric($message['acc'] ?? null) ? (int) $message['acc'] : null;

        if ($accuracy !== null && $accuracy > (int) config('location.max_accuracy_m', 1000)) {
            return;
        }

        try {
            LocationPoint::create([
                'user_id' => $user->id,
                'recorded_at' => CarbonImmutable::createFromTimestampUTC((int) $tst),
                'lat' => round((float) $lat, 6),
                'lon' => round((float) $lon, 6),
                'accuracy_m' => $accuracy,
                'altitude_m' => is_numeric($message['alt'] ?? null) ? (int) $message['alt'] : null,
                'speed_kmh' => is_numeric($message['vel'] ?? null) ? max(0, (int) $message['vel']) : null,
                'battery' => is_numeric($message['batt'] ?? null) ? max(0, min(100, (int) $message['batt'])) : null,
                'connection' => is_string($message['conn'] ?? null) ? mb_substr($message['conn'], 0, 1) : null,
                'ssid' => is_string($message['SSID'] ?? null) ? mb_substr($message['SSID'], 0, 64) : null,
                'device' => $device,
            ]);
        } catch (UniqueConstraintViolationException) {
            // The phone re-sent a fix it had queued offline.
        }
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function transition(User $user, ObservationStore $store, array $message, ?string $device): void
    {
        $event = $message['event'] ?? null;
        $tst = $message['tst'] ?? null;

        if (! in_array($event, ['enter', 'leave'], true) || ! is_numeric($tst)) {
            return;
        }

        $region = is_string($message['desc'] ?? null) ? mb_substr($message['desc'], 0, 100) : 'region';

        $store->record($user, new ObservationData(
            source: 'location',
            kind: 'region_'.$event,
            subjectKey: 'region:'.$region.':'.(int) $tst,
            occurredAt: CarbonImmutable::createFromTimestampUTC((int) $tst),
            payload: [
                'region' => $region,
                'event' => $event,
                'lat' => is_numeric($message['lat'] ?? null) ? (float) $message['lat'] : null,
                'lon' => is_numeric($message['lon'] ?? null) ? (float) $message['lon'] : null,
                'device' => $device,
            ],
        ));
    }
}
