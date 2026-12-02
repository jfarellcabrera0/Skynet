// Proxy to the Skynet Laravel app, so the lab can drive the real assistant:
// orchestrator, tools, memory and persisted sessions, plus voice input/output.
import type { IncomingMessage, ServerResponse } from 'node:http';
import type { ToolRunRequest } from '../shared/api.ts';
import { config } from './config.ts';
import { HttpError, readBody, readJson, sendJson, upstream } from './http.ts';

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

/** The app's registered tools (name, description, JSON schema, effect). */
export async function appTools(res: ServerResponse): Promise<void> {
    const upstreamRes = await upstream('app', `${config.services.app}/tools`, {
        headers: { accept: 'application/json' },
        timeoutMs: 10_000,
    });

    sendJson(res, upstreamRes.status, await upstreamRes.json().catch(() => ({ error: 'invalid_response' })));
}

/** Run one tool directly in the app (POST /tools/{name}), no brain involved. */
export async function appRunTool(req: IncomingMessage, res: ServerResponse): Promise<void> {
    const { name, arguments: args } = await readJson<ToolRunRequest>(req, 1 * 2 ** 20);

    if (typeof name !== 'string' || !/^[A-Za-z0-9_-]+$/.test(name)) {
        throw new HttpError(400, 'a valid tool name is required');
    }

    const started = performance.now();
    const upstreamRes = await upstream('app', `${config.services.app}/tools/${name}`, {
        method: 'POST',
        headers: { 'content-type': 'application/json', accept: 'application/json' },
        // `{}` (not `[]`) so zero-arg tools get an object.
        body: JSON.stringify({ arguments: args && typeof args === 'object' && !Array.isArray(args) ? args : {} }),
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
