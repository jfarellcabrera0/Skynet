// Browser audio helpers: record the mic and normalize anything to 16 kHz mono PCM16 WAV,
// the format whisper.cpp wants natively (so the server needs no conversion).

export const TARGET_RATE = 16_000;

export function encodeWav(samples: Float32Array, sampleRate: number): Blob {
    const buffer = new ArrayBuffer(44 + samples.length * 2);
    const view = new DataView(buffer);
    const write = (offset: number, text: string) => [...text].forEach((ch, i) => view.setUint8(offset + i, ch.charCodeAt(0)));

    write(0, 'RIFF');
    view.setUint32(4, 36 + samples.length * 2, true);
    write(8, 'WAVE');
    write(12, 'fmt ');
    view.setUint32(16, 16, true);
    view.setUint16(20, 1, true); // PCM
    view.setUint16(22, 1, true); // mono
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

/** Decode any browser-supported audio and resample to 16 kHz mono WAV. */
export async function toWav16k(input: Blob): Promise<{ wav: Blob; durationSec: number }> {
    const ctx = new AudioContext();

    try {
        const decoded = await ctx.decodeAudioData(await input.arrayBuffer());
        const frames = Math.ceil(decoded.duration * TARGET_RATE);
        const offline = new OfflineAudioContext(1, frames, TARGET_RATE);
        const source = offline.createBufferSource();
        source.buffer = decoded;
        source.connect(offline.destination);
        source.start();
        const rendered = await offline.startRendering();

        return { wav: encodeWav(rendered.getChannelData(0), TARGET_RATE), durationSec: decoded.duration };
    } finally {
        void ctx.close();
    }
}

export class MicRecorder {
    private recorder: MediaRecorder | null = null;
    private chunks: Blob[] = [];
    private stream: MediaStream | null = null;

    async start(): Promise<void> {
        this.stream = await navigator.mediaDevices.getUserMedia({ audio: { channelCount: 1, echoCancellation: true, noiseSuppression: true } });
        this.chunks = [];
        this.recorder = new MediaRecorder(this.stream);
        this.recorder.ondataavailable = (e) => e.data.size > 0 && this.chunks.push(e.data);
        this.recorder.start();
    }

    stop(): Promise<Blob> {
        return new Promise((resolve, reject) => {
            const recorder = this.recorder;

            if (!recorder) {
                reject(new Error('not recording'));

                return;
            }

            recorder.onstop = () => {
                this.stream?.getTracks().forEach((t) => t.stop());
                resolve(new Blob(this.chunks, { type: recorder.mimeType }));
            };
            recorder.stop();
        });
    }
}

export async function blobToBase64(blob: Blob): Promise<string> {
    const bytes = new Uint8Array(await blob.arrayBuffer());
    let binary = '';

    for (let i = 0; i < bytes.length; i += 0x8000) {
        binary += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
    }

    return btoa(binary);
}

export function base64ToBlob(b64: string, mime: string): Blob {
    const binary = atob(b64);
    const bytes = new Uint8Array(binary.length);

    for (let i = 0; i < binary.length; i++) {
        bytes[i] = binary.charCodeAt(i);
    }

    return new Blob([bytes], { type: mime });
}
