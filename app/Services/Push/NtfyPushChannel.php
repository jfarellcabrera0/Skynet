<?php

namespace App\Services\Push;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Publishes to a self-hosted ntfy server with its JSON API (POST to the server
 * root with the topic in the body). Plain Laravel Http, so Http::fake works.
 * Nothing leaves the machine except to the configured ntfy server.
 */
class NtfyPushChannel implements PushChannel
{
    public function send(PushMessage $message): void
    {
        $base = rtrim((string) config('push.ntfy.base_url'), '/');

        $body = [
            'topic' => (string) config('push.ntfy.topic'),
            'title' => Str::limit($message->title, (int) config('push.title_char_cap', 120)),
            'message' => Str::limit($message->body, (int) config('push.body_char_cap', 1000)),
            'priority' => max(1, min(5, $message->priority)),
        ];

        if ($message->tags !== []) {
            $body['tags'] = $message->tags;
        }

        if ($message->actions !== []) {
            $body['actions'] = array_map(fn (array $action): array => [
                'action' => 'http',
                'label' => $action['label'],
                'url' => $action['url'],
                'method' => 'POST',
                'clear' => true,
            ], array_slice($message->actions, 0, 3));
        }

        $click = $message->clickUrl ?? (string) config('push.ntfy.click_url', '');

        if ($click !== '') {
            $body['click'] = $click;
        }

        $request = Http::connectTimeout((int) config('push.ntfy.connect_timeout', 3))
            ->timeout((int) config('push.ntfy.timeout', 5))
            ->acceptJson();

        // Only send a token when one is configured, so an open dev server
        // isn't broken by an empty Authorization header.
        $token = (string) config('push.ntfy.token', '');

        if ($token !== '') {
            $request = $request->withToken($token);
        }

        try {
            $response = $request->post($base.'/', $body);
        } catch (\Throwable $e) {
            throw new PushDeliveryException('ntfy unreachable: '.$e->getMessage(), 0, $e);
        }

        if ($response->failed()) {
            throw new PushDeliveryException('ntfy refused the message: HTTP '.$response->status());
        }
    }
}
