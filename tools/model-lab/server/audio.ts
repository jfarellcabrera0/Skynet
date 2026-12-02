import type { IncomingMessage } from 'node:http';
import type { DecisionRequest, DecisionResponse, SttResponse, TtsRequest, TtsResponse } from '../shared/api.ts';
import { wavInfo } from '../shared/metrics.ts';
import { config } from './config.ts';
import { HttpError, readBody, readChunks, readJson, upstream, upstreamJson } from './http.ts';

const MAX_AUDIO_BYTES = 50 * 2 ** 20;

/** Body is the raw audio (the UI sends 16 kHz mono WAV); query `?language=es`. */
export async function transcribe(req: IncomingMessage, url: URL): Promise<SttResponse> {
    const audio = await readBody(req, MAX_AUDIO_BYTES);

    if (audio.length === 0) {
        throw new HttpError(422, 'empty audio body');
    }

    const mime = req.headers['content-type'] ?? 'audio/wav';
    const form = new FormData();
    form.append('file', new Blob([new Uint8Array(audio)], { type: mime }), mime.includes('wav') ? 'audio.wav' : 'audio.bin');
    form.append('response_format', 'verbose_json');
    form.append('temperature', '0.0');

    const language = url.searchParams.get('language');

    if (language) {
        form.append('language', language);
    }

    const started = performance.now();
    const raw = await upstreamJson<Record<string, unknown>>('stt', `${config.services.stt}/inference`, { method: 'POST', body: form });
    const totalMs = performance.now() - started;

    const info = wavInfo(new Uint8Array(audio));
    const reportedDuration = typeof raw.duration === 'number' ? raw.duration : null;
    const audioSec = info?.durationSec ?? reportedDuration ?? 0;

    return {
        text: String(raw.text ?? '').trim(),
        raw,
        metrics: {
            totalMs,
            audioSec,
            rtf: audioSec > 0 ? totalMs / 1000 / audioSec : null,
            language: typeof raw.language === 'string' ? raw.language : null,
        },
    };
}

export async function synthesize(req: IncomingMessage): Promise<TtsResponse> {
    const body = await readJson<TtsRequest>(req);

    if (!body.input?.trim()) {
        throw new HttpError(422, 'input is required');
    }

    const python = body.engine === 'python';
    const service = python ? 'tts-python' : 'tts';
    const payload = python
        ? { input: body.input, voice: body.voice || undefined, language: body.lang || undefined }
        : {
              model: 'tts',
              input: body.input,
              lang: body.lang || undefined,
              voice: body.voice || undefined,
              response_format: 'wav',
              stream_format: body.stream ? 'audio' : undefined,
              speaker_ref_b64: body.speakerRefB64 || undefined,
              speaker_ref_text: body.speakerRefText || undefined,
          };

    const started = performance.now();
    const res = await upstream(service, `${config.services[service]}/v1/audio/speech`, {
        method: 'POST',
        headers: { 'content-type': 'application/json' },
        body: JSON.stringify(payload),
    });

    if (!res.ok || !res.body) {
        throw new HttpError(502, `${service} answered ${res.status}: ${(await res.text()).slice(0, 500)}`);
    }

    const chunks: Uint8Array[] = [];
    let ttfbMs: number | null = null;

    for await (const chunk of readChunks(res.body)) {
        ttfbMs ??= performance.now() - started;
        chunks.push(chunk);
    }

    const totalMs = performance.now() - started;
    const audio = Buffer.concat(chunks);
    const wav = wavInfo(new Uint8Array(audio));
    const audioSec = wav?.durationSec ?? 0;
    const synthesisHeader = res.headers.get('x-synthesis-ms');

    return {
        audioB64: audio.toString('base64'),
        mime: res.headers.get('content-type') ?? 'audio/wav',
        metrics: {
            ttfbMs,
            totalMs,
            audioSec,
            rtf: audioSec > 0 ? totalMs / 1000 / audioSec : null,
            charsPerSecond: totalMs > 0 ? body.input.length / (totalMs / 1000) : null,
            wav,
            serverSynthesisMs: synthesisHeader ? Number(synthesisHeader) : null,
        },
    };
}

export async function decide(req: IncomingMessage): Promise<DecisionResponse> {
    const body = await readJson<DecisionRequest>(req);

    if (!body.state || !body.questions) {
        throw new HttpError(422, 'state and questions are required');
    }

    const started = performance.now();
    const result = await upstreamJson<Record<string, any>>('decision', `${config.services.decision}/v1/systemone`, {
        method: 'POST',
        headers: { 'content-type': 'application/json' },
        body: JSON.stringify({ state: body.state, questions: body.questions, model: body.model || undefined }),
    });
    const totalMs = performance.now() - started;

    return {
        result,
        metrics: {
            totalMs,
            model: result?.routing?.model ?? null,
            inputTokens: typeof result?.usage?.input_tokens === 'number' ? result.usage.input_tokens : null,
        },
    };
}
