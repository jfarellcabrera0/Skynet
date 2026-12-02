// Proxy to the Skynet Laravel app, so the lab can drive the real assistant:
// orchestrator, tools, memory and persisted sessions, plus voice input/output.
import type { IncomingMessage, ServerResponse } from 'node:http';
import { config } from './config.ts';
import { readBody, sendJson, upstream } from './http.ts';

const MAX_BODY = 30 * 2 ** 20;

/** Forward the request body as-is (JSON or multipart audio) and time the round trip. */
export async function appChat(req: IncomingMessage, res: ServerResponse): Promise<void> {
    const body = await readBody(req, MAX_BODY);
    const started = performance.now();
    const upstreamRes = await upstream('app', `${config.services.app}/chat`, {
        method: 'POST',
        headers: {
            'content-type': req.headers['content-type'] ?? 'application/json',
            accept: 'application/json',
        },
        body: new Uint8Array(body),
    });
    const text = await upstreamRes.text();
    const labMs = performance.now() - started;
    let data: unknown;

    try {
        data = JSON.parse(text);
    } catch {
        data = { error: 'invalid_response', message: text.slice(0, 500) };
    }

    sendJson(res, upstreamRes.status, { data, labMs });
}

export async function appHistory(res: ServerResponse, url: URL): Promise<void> {
    const sessionId = url.searchParams.get('session_id') ?? '';
    const upstreamRes = await upstream('app', `${config.services.app}/chat/history?session_id=${encodeURIComponent(sessionId)}`, {
        headers: { accept: 'application/json' },
        timeoutMs: 10_000,
    });

    sendJson(res, upstreamRes.status, await upstreamRes.json().catch(() => ({ error: 'invalid_response' })));
}

/** Speak through the app's POST /tts (so the app route is what gets tested). */
export async function appTts(req: IncomingMessage, res: ServerResponse): Promise<void> {
    const body = await readBody(req, 1 * 2 ** 20);
    const started = performance.now();
    const upstreamRes = await upstream('app', `${config.services.app}/tts`, {
        method: 'POST',
        headers: { 'content-type': 'application/json', accept: 'audio/wav, application/json' },
        body: new Uint8Array(body),
    });
    const audio = Buffer.from(await upstreamRes.arrayBuffer());
    const totalMs = performance.now() - started;

    if (!upstreamRes.ok) {
        let error: unknown = audio.toString('utf8').slice(0, 500);

        try {
            error = JSON.parse(audio.toString('utf8'));
        } catch {
            // keep the text
        }

        sendJson(res, upstreamRes.status, { error });

        return;
    }

    sendJson(res, 200, {
        audioB64: audio.toString('base64'),
        mime: upstreamRes.headers.get('content-type') ?? 'audio/wav',
        totalMs,
    });
}
