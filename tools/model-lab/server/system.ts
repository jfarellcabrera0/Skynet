import { execFile } from 'node:child_process';
import { request } from 'node:http';
import type { ContainerUsage, ServiceHealth, ServiceName, SystemSnapshot } from '../shared/api.ts';
import { NVIDIA_SMI_FIELDS, dockerCpuPercent, parseNvidiaSmi, parsePrometheus } from '../shared/metrics.ts';
import { config } from './config.ts';

function nvidiaSmi(): Promise<string> {
    return new Promise((resolve, reject) => {
        execFile('nvidia-smi', [`--query-gpu=${NVIDIA_SMI_FIELDS}`, '--format=csv,noheader,nounits'], { timeout: 5000 }, (error, stdout) => {
            if (error) {
                reject(error);
            } else {
                resolve(stdout);
            }
        });
    });
}

/** GET against the Docker Engine API over its unix socket (read-only use). */
function dockerGet<T>(path: string): Promise<T> {
    return new Promise((resolve, reject) => {
        const req = request({ socketPath: config.dockerSocket, path, method: 'GET', timeout: 8000 }, (res) => {
            let data = '';
            res.setEncoding('utf8');
            res.on('data', (chunk) => (data += chunk));
            res.on('end', () => {
                if ((res.statusCode ?? 500) >= 400) {
                    reject(new Error(`docker ${path} -> ${res.statusCode}`));

                    return;
                }

                try {
                    resolve(JSON.parse(data) as T);
                } catch (error) {
                    reject(error as Error);
                }
            });
        });
        req.on('timeout', () => req.destroy(new Error('docker socket timeout')));
        req.on('error', reject);
        req.end();
    });
}

interface DockerContainer {
    Id: string;
    State: string;
    Labels: Record<string, string>;
}

interface DockerStats {
    cpu_stats?: { cpu_usage?: { total_usage?: number }; system_cpu_usage?: number; online_cpus?: number };
    precpu_stats?: { cpu_usage?: { total_usage?: number }; system_cpu_usage?: number };
    memory_stats?: { usage?: number; limit?: number; stats?: { inactive_file?: number; cache?: number } };
}

async function containerUsage(): Promise<ContainerUsage[]> {
    const filters = encodeURIComponent(JSON.stringify({ label: [`com.docker.compose.project=${config.composeProject}`] }));
    const containers = await dockerGet<DockerContainer[]>(`/containers/json?filters=${filters}`);

    const rows = await Promise.all(
        containers.map(async (c) => {
            const stats = await dockerGet<DockerStats>(`/containers/${c.Id}/stats?stream=false`);
            const mem = stats.memory_stats ?? {};
            const cache = mem.stats?.inactive_file ?? mem.stats?.cache ?? 0;

            return {
                service: c.Labels['com.docker.compose.service'] ?? c.Id.slice(0, 12),
                state: c.State,
                cpuPct: dockerCpuPercent(stats),
                memMiB: Math.max(0, (mem.usage ?? 0) - cache) / 2 ** 20,
                memLimitMiB: (mem.limit ?? 0) / 2 ** 20,
            };
        }),
    );

    return rows.sort((a, b) => a.service.localeCompare(b.service));
}

let brainCtx: number | null = null;

async function brainStats(): Promise<SystemSnapshot['brain']> {
    const res = await fetch(`${config.services.brain}/metrics`, { signal: AbortSignal.timeout(3000) });

    if (!res.ok) {
        return null;
    }

    const m = parsePrometheus(await res.text());

    if (brainCtx === null) {
        const props = await fetch(`${config.services.brain}/props`, { signal: AbortSignal.timeout(3000) })
            .then((r) => r.json() as Promise<{ default_generation_settings?: { n_ctx?: number } }>)
            .catch(() => null);
        brainCtx = props?.default_generation_settings?.n_ctx ?? null;
    }

    return {
        requestsProcessing: m['llamacpp:requests_processing'] ?? null,
        promptTokensTotal: m['llamacpp:prompt_tokens_total'] ?? null,
        cachedPromptTokensTotal: m['llamacpp:prompt_tokens_cached_total'] ?? null,
        predictedTokensTotal: m['llamacpp:tokens_predicted_total'] ?? null,
        avgPrefillTps: m['llamacpp:prompt_tokens_seconds'] ?? null,
        avgDecodeTps: m['llamacpp:predicted_tokens_seconds'] ?? null,
        nCtx: brainCtx,
    };
}

const errorText = (reason: unknown) => (reason instanceof Error ? reason.message : String(reason));

export async function systemSnapshot(): Promise<SystemSnapshot> {
    const [gpu, containers, brain] = await Promise.allSettled([nvidiaSmi(), containerUsage(), brainStats()]);

    return {
        at: Date.now(),
        gpus: gpu.status === 'fulfilled' ? parseNvidiaSmi(gpu.value) : [],
        gpuError: gpu.status === 'rejected' ? errorText(gpu.reason) : null,
        containers: containers.status === 'fulfilled' ? containers.value : [],
        containersError: containers.status === 'rejected' ? errorText(containers.reason) : null,
        brain: brain.status === 'fulfilled' ? brain.value : null,
    };
}

async function probe(name: ServiceName, model: (body: any) => string | null, path = '/health'): Promise<ServiceHealth> {
    const url = config.services[name];
    const started = performance.now();

    try {
        const res = await fetch(`${url}${path}`, { signal: AbortSignal.timeout(3000) });
        const latencyMs = performance.now() - started;
        const text = await res.text();
        let body: any = text;

        try {
            body = JSON.parse(text);
        } catch {
            // whisper-server and others may answer plain text
        }

        let modelName: string | null = null;

        if (res.ok) {
            try {
                modelName = model(body);
            } catch {
                modelName = null;
            }
        }

        return {
            name,
            url,
            ok: res.ok,
            status: res.ok ? 'ok' : `http ${res.status}`,
            latencyMs,
            model: modelName,
            detail: body,
        };
    } catch (error) {
        return { name, url, ok: false, status: 'down', latencyMs: null, model: null, detail: errorText(error) };
    }
}

async function llamaModel(name: 'brain' | 'tts'): Promise<string | null> {
    const res = await fetch(`${config.services[name]}/v1/models`, { signal: AbortSignal.timeout(3000) });
    const body = (await res.json()) as { data?: { id?: string }[] };

    return body.data?.[0]?.id ?? null;
}

export async function servicesHealth(): Promise<ServiceHealth[]> {
    const checks = await Promise.all([
        probe('brain', () => null),
        probe('stt', () => config.labels.stt),
        probe('tts', () => null),
        probe('tts-python', (b) => b?.model ?? null),
        probe('decision', (b) => (b?.models ? Object.keys(b.models).join(', ') : (b?.status ?? null))),
        probe('app', () => 'skynet', '/up'),
    ]);

    await Promise.all(
        checks
            .filter((c) => c.ok && (c.name === 'brain' || c.name === 'tts'))
            .map(async (c) => {
                c.model = await llamaModel(c.name as 'brain' | 'tts').catch(() => null);
            }),
    );

    return checks;
}
