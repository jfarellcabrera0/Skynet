import { describe, expect, it, vi } from 'vitest';
import { createFakeEngine } from '../FakeVoiceEngine';
import { createFakeWakeWordDetector } from '../FakeWakeWordDetector';
import {
    ChatApiError,
    createServerVoiceEngine,
    encodeWav,
    postChatAudio,
    synthesizeOnServer,
} from '../serverSpeech';
import type { AudioPost, MicOps } from '../types';
import { useVoiceChat } from '../useVoiceChat';

const mic: MicOps = {
    request: async () => ({}) as MediaStream,
    release() {},
    capture: async () => new Float32Array(1600),
    startCapture: () => () => {},
};

function jsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json' },
    });
}

describe('encodeWav', () => {
    it('writes a 16 kHz mono PCM16 header and clamps samples', async () => {
        const wav = encodeWav(new Float32Array([0, 1, -1, 2]));
        const view = new DataView(await wav.arrayBuffer());

        expect(wav.type).toBe('audio/wav');
        expect(view.byteLength).toBe(44 + 8);
        expect(view.getUint32(24, true)).toBe(16000);
        expect(view.getUint16(22, true)).toBe(1);
        expect(view.getInt16(44 + 2, true)).toBe(0x7fff);
        expect(view.getInt16(44 + 6, true)).toBe(0x7fff); // 2 clamps to 1
    });
});

describe('postChatAudio', () => {
    it('sends the clip as multipart audio with the session', async () => {
        const fetchImpl = vi.fn(async () =>
            jsonResponse({
                reply: 'hola',
                transcript: '¿qué tal?',
                input: 'audio',
            }),
        );

        const data = await postChatAudio(
            new Blob(['x']),
            'ses-1',
            'turn.webm',
            fetchImpl as unknown as typeof fetch,
        );

        expect(data.transcript).toBe('¿qué tal?');

        const [url, init] = fetchImpl.mock.calls[0] as unknown as [
            string,
            RequestInit,
        ];
        const form = init.body as FormData;

        expect(url).toBe('/chat');
        expect((form.get('audio') as File).name).toBe('turn.webm');
        expect(form.get('session_id')).toBe('ses-1');
    });

    it('raises the API error code', async () => {
        const fetchImpl = vi.fn(async () =>
            jsonResponse(
                { error: 'empty_transcript', message: 'No speech' },
                422,
            ),
        );

        await expect(
            postChatAudio(
                new Blob(['x']),
                '',
                'a.wav',
                fetchImpl as unknown as typeof fetch,
            ),
        ).rejects.toMatchObject({
            code: 'empty_transcript',
            status: 422,
        });
    });
});

describe('server voice engine', () => {
    it('synthesizes through POST /tts', async () => {
        const fetchImpl = vi.fn(
            async () =>
                new Response(new Blob(['RIFF']), {
                    headers: { 'Content-Type': 'audio/wav' },
                }),
        );
        const engine = createServerVoiceEngine(
            fetchImpl as unknown as typeof fetch,
        );

        const blob = await engine.synthesize('hola');

        expect(await blob.text()).toBe('RIFF');

        const [url, init] = fetchImpl.mock.calls[0] as unknown as [
            string,
            RequestInit,
        ];

        expect(url).toBe('/tts');
        expect(JSON.parse(init.body as string)).toEqual({ text: 'hola' });
    });

    it('surfaces a TTS failure message', async () => {
        const fetchImpl = vi.fn(async () =>
            jsonResponse(
                { error: 'tts_unreachable', message: 'TTS down' },
                502,
            ),
        );

        await expect(
            synthesizeOnServer('hola', fetchImpl as unknown as typeof fetch),
        ).rejects.toThrow('TTS down');
    });

    it('does not transcribe on its own', async () => {
        await expect(
            createServerVoiceEngine().transcribe(new Float32Array(1), 'es'),
        ).rejects.toThrow();
    });
});

describe('useVoiceChat with audioPost', () => {
    it('sends push-to-talk audio as one turn and speaks the reply', async () => {
        const transcribe = vi.fn(async () => 'never');
        const engine = createFakeEngine({ transcribe });
        const chatPost = vi.fn(async () => 'unused');
        const audioPost = vi.fn<AudioPost>(async () => ({
            transcript: '¿Qué tengo hoy?',
            reply: 'Nada.',
        }));
        const play = vi.fn(async () => {});
        const voice = useVoiceChat(
            () => engine,
            chatPost,
            mic,
            play,
            () => null,
            audioPost,
        );

        await voice.start();
        await voice.stop();

        expect(audioPost).toHaveBeenCalledOnce();
        expect(transcribe).not.toHaveBeenCalled();
        expect(chatPost).not.toHaveBeenCalled();
        expect(voice.transcription.value).toBe('¿Qué tengo hoy?');
        expect(voice.reply.value).toBe('Nada.');
        expect(play).toHaveBeenCalledOnce();
        expect(voice.state.value).toBe('idle');
    });

    it('goes back to idle when no speech was recognized', async () => {
        const engine = createFakeEngine();
        const play = vi.fn(async () => {});
        const voice = useVoiceChat(
            () => engine,
            vi.fn(),
            mic,
            play,
            () => null,
            async () => ({ transcript: ' ', reply: '' }),
        );

        await voice.start();
        await voice.stop();

        expect(voice.state.value).toBe('idle');
        expect(voice.error.value).toBeNull();
        expect(play).not.toHaveBeenCalled();
    });

    it('routes a post-wake utterance through audioPost and returns to listening', async () => {
        const engine = createFakeEngine();
        const detector = createFakeWakeWordDetector();
        const audioPost = vi.fn<AudioPost>(async () => ({
            transcript: 'hola',
            reply: 'Hola.',
        }));
        const voice = useVoiceChat(
            () => engine,
            vi.fn(),
            mic,
            async () => {},
            () => detector,
            audioPost,
        );

        await voice.startListening();
        detector.emitWake();
        detector.emitUtterance(new Float32Array(800));

        await vi.waitFor(() => expect(voice.state.value).toBe('listening'));
        expect(audioPost).toHaveBeenCalledOnce();
    });

    it('reports a failed audio turn as an error', async () => {
        const engine = createFakeEngine();
        const voice = useVoiceChat(
            () => engine,
            vi.fn(),
            mic,
            async () => {},
            () => null,
            async () => {
                throw new ChatApiError('STT down', 'stt_unreachable', 502);
            },
        );

        await voice.start();
        await voice.stop();

        expect(voice.state.value).toBe('error');
        expect(voice.error.value).toBe('STT down');
    });
});
