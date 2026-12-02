// Pure helpers shared by the lab server and the UI. No I/O here, so they are unit-tested.

export interface WavInfo {
    sampleRate: number;
    channels: number;
    bitsPerSample: number;
    dataBytes: number;
    durationSec: number;
}

/**
 * Read a RIFF/WAVE header. Streaming encoders write a placeholder data size
 * (0 or 0xFFFFFFFF), so the size is taken from the buffer when the header lies.
 */
export function wavInfo(bytes: Uint8Array): WavInfo | null {
    if (bytes.length < 12) {
        return null;
    }

    const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
    const tag = (offset: number) => String.fromCharCode(...bytes.subarray(offset, offset + 4));

    if (tag(0) !== 'RIFF' || tag(8) !== 'WAVE') {
        return null;
    }

    let offset = 12;
    let sampleRate = 0;
    let channels = 0;
    let bitsPerSample = 0;

    while (offset + 8 <= bytes.length) {
        const id = tag(offset);
        const size = view.getUint32(offset + 4, true);
        const body = offset + 8;

        if (id === 'fmt ' && body + 16 <= bytes.length) {
            channels = view.getUint16(body + 2, true);
            sampleRate = view.getUint32(body + 4, true);
            bitsPerSample = view.getUint16(body + 14, true);
        }

        if (id === 'data') {
            const available = bytes.length - body;
            const dataBytes = size === 0 || size === 0xffffffff || size > available ? available : size;
            const bytesPerSecond = sampleRate * channels * (bitsPerSample / 8);

            return {
                sampleRate,
                channels,
                bitsPerSample,
                dataBytes,
                durationSec: bytesPerSecond > 0 ? dataBytes / bytesPerSecond : 0,
            };
        }

        offset = body + size + (size % 2);
    }

    return null;
}

/** Split an SSE text buffer into complete `data:` payloads plus the unfinished remainder. */
export function splitSse(buffer: string): { events: string[]; rest: string } {
    const normalized = buffer.replace(/\r\n/g, '\n');
    const blocks = normalized.split('\n\n');
    const rest = blocks.pop() ?? '';
    const events: string[] = [];

    for (const block of blocks) {
        const data = block
            .split('\n')
            .filter((line) => line.startsWith('data:'))
            .map((line) => line.slice(5).trimStart())
            .join('\n');

        if (data !== '') {
            events.push(data);
        }
    }

    return { events, rest };
}

/** Parse Prometheus text exposition into `name -> value` (labels are folded into the name). */
export function parsePrometheus(text: string): Record<string, number> {
    const out: Record<string, number> = {};

    for (const line of text.split('\n')) {
        if (line === '' || line.startsWith('#')) {
            continue;
        }

        const match = /^(\S+?)(\{[^}]*\})?\s+(\S+)/.exec(line);

        if (match) {
            const value = Number(match[3]);

            if (!Number.isNaN(value)) {
                out[match[1] + (match[2] ?? '')] = value;
            }
        }
    }

    return out;
}

export interface GpuSample {
    name: string;
    utilizationPct: number;
    memoryUsedMiB: number;
    memoryTotalMiB: number;
    temperatureC: number | null;
    powerW: number | null;
}

/** Fields queried, in order. Keep in sync with the nvidia-smi call in server/system.ts. */
export const NVIDIA_SMI_FIELDS = 'name,utilization.gpu,memory.used,memory.total,temperature.gpu,power.draw';

export function parseNvidiaSmi(csv: string): GpuSample[] {
    const num = (value: string | undefined) => {
        const n = Number(value?.trim());

        return Number.isFinite(n) ? n : null;
    };

    return csv
        .trim()
        .split('\n')
        .filter((line) => line.trim() !== '')
        .map((line) => {
            const [name, util, used, total, temp, power] = line.split(',');

            return {
                name: name.trim(),
                utilizationPct: num(util) ?? 0,
                memoryUsedMiB: num(used) ?? 0,
                memoryTotalMiB: num(total) ?? 0,
                temperatureC: num(temp),
                powerW: num(power),
            };
        });
}

/** CPU% the way `docker stats` computes it (100% = one full core). */
export function dockerCpuPercent(stats: {
    cpu_stats?: { cpu_usage?: { total_usage?: number }; system_cpu_usage?: number; online_cpus?: number };
    precpu_stats?: { cpu_usage?: { total_usage?: number }; system_cpu_usage?: number };
}): number {
    const cpuDelta = (stats.cpu_stats?.cpu_usage?.total_usage ?? 0) - (stats.precpu_stats?.cpu_usage?.total_usage ?? 0);
    const systemDelta = (stats.cpu_stats?.system_cpu_usage ?? 0) - (stats.precpu_stats?.system_cpu_usage ?? 0);
    const cpus = stats.cpu_stats?.online_cpus ?? 1;

    if (cpuDelta <= 0 || systemDelta <= 0) {
        return 0;
    }

    return (cpuDelta / systemDelta) * cpus * 100;
}

export interface BrainTimings {
    promptTokens: number;
    promptMs: number;
    promptPerSecond: number;
    predictedTokens: number;
    predictedMs: number;
    predictedPerSecond: number;
    cachedTokens: number;
}

/** Map llama-server's `timings` block (snake_case, may be partial) to BrainTimings. */
export function readLlamaTimings(raw: unknown): BrainTimings | null {
    if (raw === null || typeof raw !== 'object') {
        return null;
    }

    const t = raw as Record<string, unknown>;
    const n = (key: string) => (typeof t[key] === 'number' ? (t[key] as number) : 0);

    return {
        promptTokens: n('prompt_n'),
        promptMs: n('prompt_ms'),
        promptPerSecond: n('prompt_per_second'),
        predictedTokens: n('predicted_n'),
        predictedMs: n('predicted_ms'),
        predictedPerSecond: n('predicted_per_second'),
        cachedTokens: n('cache_n'),
    };
}

/** Decode rate seen by the client: tokens after the first one over the time after the first one. */
export function clientTokensPerSecond(tokens: number, firstTokenMs: number | null, totalMs: number): number | null {
    if (firstTokenMs === null || tokens < 2 || totalMs <= firstTokenMs) {
        return null;
    }

    return (tokens - 1) / ((totalMs - firstTokenMs) / 1000);
}

export interface Summary {
    n: number;
    mean: number;
    p50: number;
    min: number;
    max: number;
}

export function summarize(values: number[]): Summary | null {
    const xs = values.filter((v) => Number.isFinite(v)).sort((a, b) => a - b);

    if (xs.length === 0) {
        return null;
    }

    const mid = Math.floor(xs.length / 2);
    const p50 = xs.length % 2 === 0 ? (xs[mid - 1] + xs[mid]) / 2 : xs[mid];

    return {
        n: xs.length,
        mean: xs.reduce((a, b) => a + b, 0) / xs.length,
        p50,
        min: xs[0],
        max: xs[xs.length - 1],
    };
}
