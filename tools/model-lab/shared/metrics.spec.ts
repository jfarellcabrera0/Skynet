import { describe, expect, it } from 'vitest';
import { clientTokensPerSecond, dockerCpuPercent, parseNvidiaSmi, parsePrometheus, readLlamaTimings, splitSse, summarize, wavInfo } from './metrics.ts';

function wav(sampleRate: number, samples: number, dataSize?: number): Uint8Array {
    const bytes = new Uint8Array(44 + samples * 2);
    const view = new DataView(bytes.buffer);
    const write = (o: number, s: string) => [...s].forEach((c, i) => view.setUint8(o + i, c.charCodeAt(0)));
    write(0, 'RIFF');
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
    view.setUint32(40, dataSize ?? samples * 2, true);

    return bytes;
}

describe('wavInfo', () => {
    it('reads duration from a regular header', () => {
        const info = wavInfo(wav(24_000, 48_000));
        expect(info).toMatchObject({ sampleRate: 24_000, channels: 1, bitsPerSample: 16, dataBytes: 96_000 });
        expect(info?.durationSec).toBeCloseTo(2);
    });

    it('falls back to the buffer length when a streaming header has a placeholder size', () => {
        expect(wavInfo(wav(16_000, 16_000, 0xffffffff))?.durationSec).toBeCloseTo(1);
        expect(wavInfo(wav(16_000, 8_000, 0))?.durationSec).toBeCloseTo(0.5);
    });

    it('rejects non-wav data', () => {
        expect(wavInfo(new TextEncoder().encode('not a wav file at all'))).toBeNull();
    });
});

describe('splitSse', () => {
    it('returns complete events and keeps the partial tail', () => {
        const { events, rest } = splitSse('data: {"a":1}\n\ndata: [DONE]\n\ndata: {"b"');
        expect(events).toEqual(['{"a":1}', '[DONE]']);
        expect(rest).toBe('data: {"b"');
    });

    it('handles CRLF line endings', () => {
        expect(splitSse('data: x\r\n\r\n').events).toEqual(['x']);
    });
});

describe('parsePrometheus', () => {
    it('parses values and skips comments', () => {
        const m = parsePrometheus('# HELP x\n# TYPE x counter\nllamacpp:prompt_tokens_total 120\nllamacpp:kv_cache_usage_ratio 0.25\nfoo{a="b"} 3\n');
        expect(m['llamacpp:prompt_tokens_total']).toBe(120);
        expect(m['llamacpp:kv_cache_usage_ratio']).toBe(0.25);
        expect(m['foo{a="b"}']).toBe(3);
    });
});

describe('parseNvidiaSmi', () => {
    it('parses csv rows and tolerates [N/A]', () => {
        const [gpu] = parseNvidiaSmi('NVIDIA GeForce RTX 5060 Ti, 87, 14321, 16311, 64, [N/A]\n');
        expect(gpu).toEqual({ name: 'NVIDIA GeForce RTX 5060 Ti', utilizationPct: 87, memoryUsedMiB: 14321, memoryTotalMiB: 16311, temperatureC: 64, powerW: null });
    });
});

describe('dockerCpuPercent', () => {
    it('matches the docker stats formula', () => {
        const pct = dockerCpuPercent({
            cpu_stats: { cpu_usage: { total_usage: 2_000 }, system_cpu_usage: 20_000, online_cpus: 8 },
            precpu_stats: { cpu_usage: { total_usage: 1_000 }, system_cpu_usage: 10_000 },
        });
        expect(pct).toBeCloseTo(80);
    });

    it('is 0 without a previous sample', () => {
        expect(dockerCpuPercent({ cpu_stats: { cpu_usage: { total_usage: 5 }, system_cpu_usage: 10 } })).toBeGreaterThanOrEqual(0);
    });
});

describe('readLlamaTimings', () => {
    it('maps llama-server timings', () => {
        expect(readLlamaTimings({ prompt_n: 10, prompt_ms: 50, prompt_per_second: 200, predicted_n: 30, predicted_ms: 1000, predicted_per_second: 30, cache_n: 4 })).toEqual({
            promptTokens: 10,
            promptMs: 50,
            promptPerSecond: 200,
            predictedTokens: 30,
            predictedMs: 1000,
            predictedPerSecond: 30,
            cachedTokens: 4,
        });
        expect(readLlamaTimings(null)).toBeNull();
    });
});

describe('clientTokensPerSecond', () => {
    it('excludes the first token from the decode window', () => {
        expect(clientTokensPerSecond(11, 500, 1500)).toBeCloseTo(10);
        expect(clientTokensPerSecond(1, 500, 1500)).toBeNull();
        expect(clientTokensPerSecond(10, null, 1500)).toBeNull();
    });
});

describe('summarize', () => {
    it('computes p50 for odd and even counts, ignoring NaN', () => {
        expect(summarize([3, 1, 2])).toMatchObject({ n: 3, p50: 2, min: 1, max: 3, mean: 2 });
        expect(summarize([4, 1, 3, 2, NaN])?.p50).toBe(2.5);
        expect(summarize([])).toBeNull();
    });
});
