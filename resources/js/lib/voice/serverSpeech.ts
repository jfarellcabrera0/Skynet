import { TARGET_SAMPLE_RATE } from './config';
import type { VoiceEngine } from './types';

/**
 * Server-side speech: STT and TTS run in the local docker/models stack and are
 * reached through the app (POST /chat with `audio`, POST /tts). Audio stays on
 * this machine; nothing goes to a third-party API.
 */

export interface ChatTurnResponse {
    reply: string;
    input?: 'text' | 'audio';
    transcript?: string | null;
    session_id?: string | null;
    history?: {
        role: string;
        content: string;
        tool_trace?: unknown[] | null;
    }[];
    tool_calls?: {
        name: string;
        arguments: Record<string, unknown>;
        result: Record<string, unknown>;
    }[];
}

/** Error carrying the API's `error` code (e.g. `empty_transcript`, `stt_unreachable`). */
export class ChatApiError extends Error {
    constructor(
        message: string,
        readonly code: string | null,
        readonly status: number,
    ) {
        super(message);
    }
}

/** 16-bit PCM mono WAV from whisper-style 16 kHz Float32 samples. */
export function encodeWav(
    samples: Float32Array,
    sampleRate = TARGET_SAMPLE_RATE,
): Blob {
    const buffer = new ArrayBuffer(44 + samples.length * 2);
    const view = new DataView(buffer);
    const write = (offset: number, text: string) => {
        for (let i = 0; i < text.length; i++) {
            view.setUint8(offset + i, text.charCodeAt(i));
        }
    };

    write(0, 'RIFF');
    view.setUint32(4, 36 + samples.length * 2, true);
    write(8, 'WAVE');
    write(12, 'fmt ');
    view.setUint32(16, 16, true);
    view.setUint16(20, 1, true);
    view.setUint16(22, 1, true);
    view.setUint32(24, sampleRate, true);
    view.setUint32(28, sampleRate * 2, true);
    view.setUint16(32, 2, true);
    view.setUint16(34, 16, true);
    write(36, 'data');
    view.setUint32(40, samples.length * 2, true);

    for (let i = 0; i < samples.length; i++) {
        const s = Math.max(-1, Math.min(1, samples[i]));
        view.setInt16(44 + i * 2, s < 0 ? s * 0x8000 : s * 0x7fff, true);
    }

    return new Blob([buffer], { type: 'audio/wav' });
}

/** POST a recorded turn to /chat. The server transcribes it, then asks the brain. */
export async function postChatAudio(
    audio: Blob,
    sessionId: string,
    filename = 'turn.wav',
    fetchImpl: typeof fetch = fetch,
): Promise<ChatTurnResponse> {
    const form = new FormData();
    // A File (not a bare Blob) keeps the filename, which tells the server the format.
    form.append('audio', new File([audio], filename, { type: audio.type }));

    if (sessionId) {
        form.append('session_id', sessionId);
    }

    const response = await fetchImpl('/chat', {
        method: 'POST',
        headers: { Accept: 'application/json' },
        body: form,
    });

    const payload = (await response
        .json()
        .catch(() => ({}))) as ChatTurnResponse & {
        error?: string;
        message?: string;
    };

    if (!response.ok) {
        throw new ChatApiError(
            payload.message ?? `Request failed (HTTP ${response.status}).`,
            payload.error ?? null,
            response.status,
        );
    }

    return payload;
}

/** Speak a reply with the local TTS (POST /tts → audio/wav). */
export async function synthesizeOnServer(
    text: string,
    fetchImpl: typeof fetch = fetch,
): Promise<Blob> {
    const response = await fetchImpl('/tts', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'audio/wav, application/json',
        },
        body: JSON.stringify({ text }),
    });

    if (!response.ok) {
        const payload = (await response.json().catch(() => ({}))) as {
            message?: string;
        };

        throw new Error(
            payload.message ??
                `Speech synthesis failed (HTTP ${response.status}).`,
        );
    }

    return response.blob();
}

/**
 * VoiceEngine backed by the server. Speech recognition happens inside the
 * POST /chat audio turn (useVoiceChat's `audioPost`), so `transcribe` is not
 * part of this engine's job.
 */
export function createServerVoiceEngine(
    fetchImpl: typeof fetch = fetch,
): VoiceEngine {
    return {
        transcribe: () =>
            Promise.reject(
                new Error('Server STT runs inside the /chat audio turn.'),
            ),
        synthesize: (text) => synthesizeOnServer(text, fetchImpl),
    };
}
