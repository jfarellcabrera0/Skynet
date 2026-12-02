<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Android test lab's model tabs (Brain, STT, TTS, Decision, Pipeline and
 * the system sidebar), proxied to the model lab server.
 *
 * The lab server stays bound to loopback; the phone reaches only this fixed
 * list of its endpoints, behind a device token paired with --lab. The lab's
 * Docker-socket stats are read-only snapshots (GET /api/system).
 */
class MobileLabController extends Controller
{
    public function health(): Response
    {
        return $this->forward('GET', '/api/health');
    }

    public function system(): Response
    {
        return $this->forward('GET', '/api/system');
    }

    public function stt(Request $request): Response
    {
        $language = $request->query('language');

        return $this->forward(
            'POST',
            '/api/stt'.(is_string($language) && $language !== '' ? '?language='.rawurlencode($language) : ''),
            $request->getContent(),
            $request->header('Content-Type', 'audio/wav'),
        );
    }

    public function tts(Request $request): Response
    {
        return $this->forward('POST', '/api/tts', $request->getContent(), 'application/json');
    }

    public function decision(Request $request): Response
    {
        return $this->forward('POST', '/api/decision', $request->getContent(), 'application/json');
    }

    /** Server-sent events from the brain, passed through as they arrive. */
    public function brain(Request $request): Response
    {
        try {
            $upstream = $this->client()
                ->withOptions(['stream' => true])
                ->withBody($request->getContent(), 'application/json')
                ->post(self::url('/api/brain/chat'));
        } catch (ConnectionException $e) {
            return self::unreachable($e);
        }

        if (! $upstream->successful()) {
            return response($upstream->body(), $upstream->status(), ['Content-Type' => 'application/json']);
        }

        $body = $upstream->toPsrResponse()->getBody();

        return new StreamedResponse(function () use ($body): void {
            while (! $body->eof()) {
                echo $body->read(1024);
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    private function forward(string $method, string $path, ?string $body = null, ?string $contentType = null): Response
    {
        try {
            $client = $this->client();
            if ($body !== null) {
                $client = $client->withBody($body, $contentType ?? 'application/octet-stream');
            }
            $upstream = $client->send($method, self::url($path));
        } catch (ConnectionException $e) {
            return self::unreachable($e);
        }

        return response($upstream->body(), $upstream->status(), [
            'Content-Type' => $upstream->header('Content-Type') ?: 'application/json',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function client(): PendingRequest
    {
        return Http::timeout((int) config('mobile.lab_timeout'))->connectTimeout(5)->accept('application/json');
    }

    private static function url(string $path): string
    {
        return rtrim((string) config('mobile.lab_url'), '/').$path;
    }

    private static function unreachable(ConnectionException $e): JsonResponse
    {
        return response()->json([
            'error' => 'lab_unreachable',
            'message' => 'The model lab is not reachable. Start it with `docker compose -f docker/models/compose.yaml up -d`.',
        ], 502);
    }
}
