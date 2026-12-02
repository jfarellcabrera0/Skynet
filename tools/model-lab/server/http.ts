import type { IncomingMessage, ServerResponse } from 'node:http';

export class HttpError extends Error {
    readonly status: number;

    constructor(status: number, message: string) {
        super(message);
        this.status = status;
    }
}

export async function readBody(req: IncomingMessage, limitBytes: number): Promise<Buffer> {
    const chunks: Buffer[] = [];
    let size = 0;

    for await (const chunk of req) {
        size += (chunk as Buffer).length;

        if (size > limitBytes) {
            throw new HttpError(413, `body exceeds ${limitBytes} bytes`);
        }

        chunks.push(chunk as Buffer);
    }

    return Buffer.concat(chunks);
}

export async function readJson<T>(req: IncomingMessage, limitBytes = 30 * 2 ** 20): Promise<T> {
    const body = await readBody(req, limitBytes);

    try {
        return JSON.parse(body.toString('utf8')) as T;
    } catch {
        throw new HttpError(400, 'invalid JSON body');
    }
}

export function sendJson(res: ServerResponse, status: number, body: unknown): void {
    const payload = JSON.stringify(body);
    res.writeHead(status, {
        'content-type': 'application/json; charset=utf-8',
        'content-length': Buffer.byteLength(payload),
        'cache-control': 'no-store',
    });
    res.end(payload);
}

/** fetch() with a timeout; network failures become HttpError(502) naming the service. */
export async function upstream(service: string, url: string, init: RequestInit & { timeoutMs?: number } = {}): Promise<Response> {
    const { timeoutMs = 600_000, signal, ...rest } = init;
    const timeout = AbortSignal.timeout(timeoutMs);

    try {
        return await fetch(url, { ...rest, signal: signal ? AbortSignal.any([signal, timeout]) : timeout });
    } catch (error) {
        const reason = error instanceof Error ? (error.cause instanceof Error ? error.cause.message : error.message) : String(error);
        throw new HttpError(502, `${service} unreachable at ${url}: ${reason}`);
    }
}

/** Iterate a web ReadableStream (the DOM lib types it without Symbol.asyncIterator). */
export async function* readChunks(stream: ReadableStream<Uint8Array>): AsyncGenerator<Uint8Array> {
    const reader = stream.getReader();

    try {
        for (;;) {
            const { value, done } = await reader.read();

            if (done) {
                return;
            }

            yield value;
        }
    } finally {
        reader.releaseLock();
    }
}

export async function upstreamJson<T>(service: string, url: string, init: RequestInit & { timeoutMs?: number } = {}): Promise<T> {
    const res = await upstream(service, url, init);
    const text = await res.text();

    if (!res.ok) {
        throw new HttpError(502, `${service} answered ${res.status}: ${text.slice(0, 500)}`);
    }

    try {
        return JSON.parse(text) as T;
    } catch {
        throw new HttpError(502, `${service} returned non-JSON: ${text.slice(0, 200)}`);
    }
}
