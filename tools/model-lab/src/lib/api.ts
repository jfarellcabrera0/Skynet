import type {
    BrainChatRequest,
    BrainEvent,
    DecisionRequest,
    DecisionResponse,
    ServiceHealth,
    SttResponse,
    SystemSnapshot,
    TtsRequest,
    TtsResponse,
} from '../../shared/api.ts';
import { splitSse } from '../../shared/metrics.ts';

async function request<T>(path: string, init?: RequestInit): Promise<T> {
    const res = await fetch(path, init);
    const text = await res.text();
    let body: any = null;

    try {
        body = text ? JSON.parse(text) : null;
    } catch {
        body = { error: text };
    }

    if (!res.ok) {
        throw new Error(body?.error ?? `HTTP ${res.status}`);
    }

    return body as T;
}

const postJson = <T>(path: string, body: unknown, signal?: AbortSignal) =>
    request<T>(path, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(body), signal });

export const api = {
    health: () => request<{ services: ServiceHealth[] }>('/api/health'),
    system: () => request<SystemSnapshot>('/api/system'),
    stt: (wav: Blob, language: string) =>
        request<SttResponse>(`/api/stt?language=${encodeURIComponent(language)}`, {
            method: 'POST',
            headers: { 'content-type': wav.type || 'audio/wav' },
            body: wav,
        }),
    tts: (body: TtsRequest) => postJson<TtsResponse>('/api/tts', body),
    decision: (body: DecisionRequest) => postJson<DecisionResponse>('/api/decision', body),
};

/** POST a chat request and call `onEvent` for each streamed event. Resolves when the stream ends. */
export async function streamBrain(body: BrainChatRequest, onEvent: (event: BrainEvent) => void, signal?: AbortSignal): Promise<void> {
    const res = await fetch('/api/brain/chat', {
        method: 'POST',
        headers: { 'content-type': 'application/json' },
        body: JSON.stringify(body),
        signal,
    });

    if (!res.ok || !res.body) {
        const text = await res.text();
        let message = `HTTP ${res.status}`;

        try {
            message = JSON.parse(text).error ?? message;
        } catch {
            message = text || message;
        }

        throw new Error(message);
    }

    const reader = res.body.pipeThrough(new TextDecoderStream()).getReader();
    let buffer = '';

    for (;;) {
        const { value, done } = await reader.read();

        if (done) {
            break;
        }

        buffer += value;
        const { events, rest } = splitSse(buffer);
        buffer = rest;
        events.forEach((data) => onEvent(JSON.parse(data) as BrainEvent));
    }
}
