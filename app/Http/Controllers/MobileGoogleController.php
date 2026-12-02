<?php

namespace App\Http\Controllers;

use App\Models\GoogleCalendar;
use App\Models\GoogleToken;
use App\Models\User;
use App\Services\Devices\DevicePairingService;
use App\Services\Google\GoogleAccounts;
use App\Services\Google\GoogleApiException;
use App\Services\Google\GoogleCalendarSync;
use App\Services\Google\GoogleOAuthClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Google accounts from the Android app (Ajustes → Cuentas de Google).
 *
 * Adding one is an OAuth consent in the phone's browser:
 * 1. The app asks for a one-time link (POST /mobile/google/link, device token).
 * 2. The browser opens it (GET /mobile/google/start/{link}); the link is the
 *    credential, since a browser tab can't carry the device token.
 * 3. Google returns to /mobile/google/callback on the Tailscale address,
 *    which must be an authorized redirect URI of the OAuth client.
 *
 * Extra accounts only bring calendars; Gmail stays on the primary account.
 */
class MobileGoogleController extends Controller
{
    private const LINK_TTL_MINUTES = 10;

    public function __construct(private readonly GoogleOAuthClient $oauth) {}

    public function link(): JsonResponse
    {
        $link = Str::random(48);
        Cache::put(self::linkKey($link), true, now()->addMinutes(self::LINK_TTL_MINUTES));

        return response()->json([
            'url' => DevicePairingService::baseUrl().'/google/start/'.$link,
            'redirect_uri' => self::redirectUri(),
        ]);
    }

    public function start(string $link): RedirectResponse|Response
    {
        if (Cache::pull(self::linkKey($link)) !== true) {
            return $this->page('Enlace caducado', 'Vuelve a la app y pulsa «Añadir cuenta» otra vez.', 410);
        }

        $state = Str::random(48);
        Cache::put(self::stateKey($state), true, now()->addMinutes(15));

        return redirect()->away($this->oauth->authorizationUrl($state, self::redirectUri()));
    }

    public function callback(Request $request, GoogleAccounts $accounts, GoogleCalendarSync $sync): Response
    {
        $state = (string) $request->query('state', '');
        if ($state === '' || Cache::pull(self::stateKey($state)) !== true) {
            return $this->page('No se ha podido añadir la cuenta', 'La solicitud no es válida o ha caducado. Inténtalo de nuevo desde la app.', 400);
        }

        if ($request->filled('error') || ! $request->filled('code')) {
            return $this->page('Cuenta no añadida', 'Has cancelado el permiso en Google.', 400);
        }

        $user = User::query()->first() ?? User::create(['name' => 'Owner', 'email' => 'owner@localhost']);

        try {
            $account = $accounts->link($user, $this->oauth->exchangeCode((string) $request->query('code'), self::redirectUri()));
        } catch (GoogleApiException) {
            return $this->page('No se ha podido añadir la cuenta', 'Google no ha aceptado el código. Inténtalo de nuevo.', 502);
        }

        try {
            $sync->sync($account);
        } catch (GoogleApiException $e) {
            // The account is stored; calendars can be synced from the app later.
            Log::warning('Calendar sync after linking failed.', ['error' => $e->getMessage()]);
        }

        return $this->page('Cuenta añadida', ($account->email ?? 'La cuenta').' ya está conectada. Vuelve a la app para elegir sus calendarios.');
    }

    public function accounts(): JsonResponse
    {
        $accounts = GoogleToken::query()->with('calendars')->orderByDesc('is_primary')->orderBy('id')->get();

        return response()->json([
            'redirect_uri' => self::redirectUri(),
            'accounts' => $accounts->map(fn (GoogleToken $account): array => self::describe($account))->values()->all(),
        ]);
    }

    public function sync(GoogleToken $account, GoogleCalendarSync $sync): JsonResponse
    {
        try {
            $sync->sync($account);
        } catch (GoogleApiException $e) {
            return response()->json(['error' => 'google_unavailable', 'message' => $e->getMessage()], 502);
        }

        return response()->json(['account' => self::describe($account->fresh(['calendars']) ?? $account)]);
    }

    public function select(Request $request, GoogleCalendar $calendar): JsonResponse
    {
        $validated = $request->validate(['selected' => ['required', 'boolean']]);
        $calendar->update(['selected' => (bool) $validated['selected']]);

        return response()->json(['calendar' => self::describeCalendar($calendar)]);
    }

    public function disconnect(GoogleToken $account): JsonResponse
    {
        if ($account->is_primary) {
            // Gmail and crear_evento run on it; replace it at /connect instead.
            return response()->json(['error' => 'primary_account'], 422);
        }

        $account->delete();

        return response()->json(['disconnected' => true]);
    }

    /**
     * @return array{id: int, email: string|null, primary: bool, status: string, calendars: list<array{id: int, summary: string, color: string|null, primary: bool, selected: bool}>}
     */
    private static function describe(GoogleToken $account): array
    {
        return [
            'id' => $account->id,
            'email' => $account->email,
            'primary' => $account->is_primary,
            'status' => $account->access_token === null ? 'reconnect_required' : 'connected',
            'calendars' => array_values($account->calendars
                ->sortBy([['is_primary', 'desc'], ['summary', 'asc']])
                ->map(fn (GoogleCalendar $calendar): array => self::describeCalendar($calendar))
                ->all()),
        ];
    }

    /**
     * @return array{id: int, summary: string, color: string|null, primary: bool, selected: bool}
     */
    private static function describeCalendar(GoogleCalendar $calendar): array
    {
        return [
            'id' => $calendar->id,
            'summary' => $calendar->summary,
            'color' => $calendar->color,
            'primary' => $calendar->is_primary,
            'selected' => $calendar->selected,
        ];
    }

    /** Where Google returns the phone's consent; register it on the OAuth client. */
    public static function redirectUri(): string
    {
        return DevicePairingService::baseUrl().'/google/callback';
    }

    private static function linkKey(string $link): string
    {
        return 'mobile-google-link:'.hash('sha256', $link);
    }

    private static function stateKey(string $state): string
    {
        return 'mobile-google-state:'.hash('sha256', $state);
    }

    private function page(string $title, string $message, int $status = 200): Response
    {
        return response()->view('mobile.google-result', ['title' => $title, 'message' => $message], $status);
    }
}
