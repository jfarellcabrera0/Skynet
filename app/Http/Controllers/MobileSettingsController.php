<?php

namespace App\Http\Controllers;

use App\Approvals\ApprovalGate;
use App\Approvals\Effect;
use App\Models\GoogleToken;
use App\Models\LocationPoint;
use App\Models\Place;
use App\Models\Visit;
use App\Settings\PreapprovalRequests;
use App\Settings\ToolSettings;
use App\Tools\Contracts\Tool;
use App\Tools\ToolRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Ajustes in the Android app: tool switches and pre-approvals, OwnTracks
 * setup, and the status of every integration.
 */
class MobileSettingsController extends Controller
{
    public function tools(ToolRegistry $registry, ToolSettings $settings): JsonResponse
    {
        $disabled = $settings->disabled();
        $preapproved = $settings->preapproved();
        $fromEnv = array_map(
            fn (string $entry): string => trim($entry),
            explode(';', (string) config('approvals.preapproved', '')),
        );

        return response()->json([
            'tools' => array_map(fn (Tool $tool): array => [
                'name' => $tool->name(),
                'description' => Str::limit(trim(Str::before($tool->description(), "\n")), 220),
                'effect' => ApprovalGate::effectOf($tool)->value,
                'enabled' => ! in_array($tool->name(), $disabled, true),
                'preapproved' => in_array($tool->name(), $preapproved, true),
                // A bare APPROVALS_PREAPPROVED entry; the phone can't undo it.
                'preapproved_in_env' => in_array($tool->name(), $fromEnv, true),
            ], $registry->all()),
        ]);
    }

    public function updateTool(Request $request, string $name, ToolRegistry $registry, ToolSettings $settings, PreapprovalRequests $requests): JsonResponse
    {
        if (! $registry->has($name)) {
            return response()->json(['error' => 'unknown_tool'], 404);
        }

        $validated = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'preapproved' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('enabled', $validated)) {
            $settings->setEnabled($name, (bool) $validated['enabled']);
        }

        if (array_key_exists('preapproved', $validated)) {
            // Only actions that affect others ask for approval at all.
            if (ApprovalGate::effectOf($registry->get($name)) !== Effect::External) {
                return response()->json(['error' => 'not_external'], 422);
            }

            if (! $validated['preapproved']) {
                $settings->setPreapproved($name, false);
            } else {
                // Switching the gate off needs a second confirmation (PreapprovalRequests).
                $confirmVia = $requests->request($name);
                $tools = $this->tools($registry, $settings)->getData(true);

                return response()->json([...$tools, 'confirmation' => ['tool' => $name, 'via' => $confirmVia]], 202);
            }
        }

        return $this->tools($registry, $settings);
    }

    /** The Allow / No buttons of a pre-approval push; the one-time token is the credential. */
    public function decidePreapproval(string $token, string $decision, PreapprovalRequests $requests): JsonResponse
    {
        $tool = $requests->decide($token, $decision === 'approve');

        return $tool === null
            ? response()->json(['error' => 'not_found'], 404)
            : response()->json(['tool' => $tool, 'preapproved' => $decision === 'approve']);
    }

    public function owntracks(): JsonResponse
    {
        $username = (string) config('location.owntracks.username');
        $password = (string) config('location.owntracks.password');
        $publicUrl = rtrim((string) config('location.owntracks.public_url'), '/');
        $enabled = $password !== '';
        $url = $publicUrl !== '' ? $publicUrl.'/ingest/owntracks' : null;
        $lastFix = LocationPoint::query()->max('recorded_at');

        return response()->json([
            'enabled' => $enabled,
            'url' => $url,
            'username' => $username,
            // OwnTracks needs it to post; the phone gets it only over the
            // paired, authenticated /mobile connection.
            'config_link' => $enabled && $url !== null ? self::owntracksConfigLink($url, $username, $password) : null,
            'last_fix_at' => $lastFix !== null ? CarbonImmutable::parse((string) $lastFix)->toIso8601String() : null,
            'buffered_points' => LocationPoint::query()->count(),
            'places' => Place::query()->count(),
            'visits_last_7_days' => Visit::query()->where('arrived_at', '>=', now()->subDays(7))->count(),
        ]);
    }

    public function integrations(): JsonResponse
    {
        $primary = GoogleToken::primary();
        $ntfyUrl = rtrim((string) config('push.ntfy.public_url'), '/');
        $topic = (string) config('push.ntfy.topic');
        $pushOn = config('push.driver') === 'ntfy';

        return response()->json(['integrations' => [
            self::item('google', 'Google (Gmail y Calendar)', match (true) {
                $primary === null => 'off',
                $primary->access_token === null => 'error',
                default => 'ok',
            }, $primary === null ? 'Sin cuenta conectada' : GoogleToken::query()->count().' cuenta(s)'),
            self::item('owntracks', 'Ubicación (OwnTracks)', config('location.owntracks.password') !== '' ? 'ok' : 'off', null),
            self::item('push', 'Avisos al móvil (ntfy)', $pushOn ? 'ok' : 'off', $pushOn ? 'Tema «'.$topic.'»' : 'PUSH_DRIVER=null', $pushOn && $ntfyUrl !== '' ? self::ntfyLink($ntfyUrl, $topic) : null),
            self::item('approvals', 'Aprobar desde el aviso', config('approvals.public_url') !== '' ? 'ok' : 'off', config('approvals.public_url') !== '' ? null : 'Sin botones: se aprueba en el chat'),
            self::item('routing', 'Selección de herramientas (Laya)', config('routing.enabled') ? 'ok' : 'off', null),
            self::item('notes', 'Notas de Obsidian', is_dir((string) config('notes.vault_path')) ? 'ok' : 'error', null),
            self::item('opencode', 'Estado de OpenCode', (string) config('opencode.base_url') !== '' ? 'ok' : 'off', null),
        ]]);
    }

    /**
     * OwnTracks' remote configuration link: tapping it on the phone loads
     * HTTP mode, the URL and the credentials into OwnTracks in one go.
     */
    public static function owntracksConfigLink(string $url, string $username, string $password): string
    {
        $config = [
            '_type' => 'configuration',
            'mode' => 3, // HTTP
            'url' => $url,
            'auth' => true,
            'username' => $username,
            'password' => $password,
            'deviceId' => 'phone',
            'tid' => 'SK',
            // A fix every 2 min when moving catches short stops (README).
            'locatorInterval' => 120,
        ];

        // Standard base64 (OwnTracks decodes that), percent-encoded for the query.
        return 'owntracks:///config?inline='.rawurlencode(base64_encode((string) json_encode($config, JSON_UNESCAPED_SLASHES)));
    }

    /** ntfy's Android app subscribes from ntfy://<host>/<topic>. */
    private static function ntfyLink(string $publicUrl, string $topic): string
    {
        $host = (string) parse_url($publicUrl, PHP_URL_HOST);
        $port = parse_url($publicUrl, PHP_URL_PORT);

        return 'ntfy://'.$host.($port !== null ? ':'.$port : '').'/'.rawurlencode($topic);
    }

    /**
     * @return array{key: string, name: string, status: string, detail: string|null, action_link: string|null}
     */
    private static function item(string $key, string $name, string $status, ?string $detail, ?string $actionLink = null): array
    {
        return ['key' => $key, 'name' => $name, 'status' => $status, 'detail' => $detail, 'action_link' => $actionLink];
    }
}
