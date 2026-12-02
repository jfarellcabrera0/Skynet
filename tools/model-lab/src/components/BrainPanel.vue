<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import type { BrainRunMetrics, ChatMessage } from '../../shared/api.ts';
import { summarize } from '../../shared/metrics.ts';
import { streamBrain } from '../lib/api.ts';
import { ms, num } from '../lib/format.ts';
import { recordRun } from '../lib/history.ts';
import MetricGrid from './MetricGrid.vue';

const props = defineProps<{ model: string | null }>();

// Sampling presets from the Qwen3.5 model card.
const PRESETS = {
    'thinking-general': { thinking: true, temperature: 1.0, top_p: 0.95, top_k: 20, presence_penalty: 1.5 },
    'thinking-precise': { thinking: true, temperature: 0.6, top_p: 0.95, top_k: 20, presence_penalty: 0 },
    'instruct-general': { thinking: false, temperature: 0.7, top_p: 0.8, top_k: 20, presence_penalty: 1.5 },
} as const;

const form = reactive({
    system: 'Eres Skynet, un asistente personal. Responde en español, de forma breve y clara.',
    prompt: '¿Qué tres cosas debería tener en cuenta para organizar una semana con muchas reuniones?',
    preset: 'instruct-general' as keyof typeof PRESETS,
    maxTokens: 1024,
    repeat: 1,
    keepHistory: false,
});

const history = ref<ChatMessage[]>([]);
const reasoning = ref('');
const content = ref('');
const metrics = ref<BrainRunMetrics | null>(null);
const batch = ref<BrainRunMetrics[]>([]);
const running = ref(false);
const error = ref<string | null>(null);
let abort: AbortController | null = null;

async function runOnce(): Promise<BrainRunMetrics | null> {
    const preset = PRESETS[form.preset];
    const messages: ChatMessage[] = [
        ...(form.system.trim() ? [{ role: 'system' as const, content: form.system }] : []),
        ...(form.keepHistory ? history.value : []),
        { role: 'user', content: form.prompt },
    ];

    reasoning.value = '';
    content.value = '';
    metrics.value = null;
    abort = new AbortController();
    let result: BrainRunMetrics | null = null;

    await streamBrain(
        { messages, max_tokens: form.maxTokens, ...preset },
        (event) => {
            if (event.type === 'reasoning') {
                reasoning.value += event.text;
            } else if (event.type === 'content') {
                content.value += event.text;
            } else if (event.type === 'metrics') {
                result = event.metrics;
                metrics.value = event.metrics;
            } else {
                error.value = event.message;
            }
        },
        abort.signal,
    );

    if (form.keepHistory && content.value) {
        history.value.push({ role: 'user', content: form.prompt }, { role: 'assistant', content: content.value });
    }

    return result;
}

async function run() {
    running.value = true;
    error.value = null;
    batch.value = [];

    try {
        for (let i = 0; i < Math.max(1, form.repeat); i++) {
            const m = await runOnce();

            if (!m) {
                break;
            }

            batch.value.push(m);
            recordRun({
                kind: 'brain',
                model: props.model,
                label: `${form.preset}${form.repeat > 1 ? ` #${i + 1}` : ''}: ${form.prompt.slice(0, 60)}`,
                ok: true,
                metrics: {
                    ttft_ms: m.ttftMs,
                    ttfa_ms: m.ttfaMs,
                    total_ms: m.totalMs,
                    decode_tps: m.server?.predictedPerSecond ?? m.clientTokensPerSecond,
                    prefill_tps: m.server?.promptPerSecond ?? null,
                    prompt_tokens: m.usage?.promptTokens ?? m.server?.promptTokens ?? null,
                    completion_tokens: m.usage?.completionTokens ?? m.server?.predictedTokens ?? null,
                },
            });
        }
    } catch (e) {
        if (!(e instanceof DOMException && e.name === 'AbortError')) {
            error.value = e instanceof Error ? e.message : String(e);
            recordRun({ kind: 'brain', model: props.model, label: form.prompt.slice(0, 60), ok: false, error: error.value, metrics: {} });
        }
    } finally {
        running.value = false;
        abort = null;
    }
}

function stop() {
    abort?.abort();
}

const tiles = computed(() => {
    const m = metrics.value;

    if (!m) {
        return [];
    }

    return [
        { label: 'TTFT', value: ms(m.ttftMs), hint: 'request → first token (reasoning or answer)', strong: true },
        { label: 'time to answer', value: ms(m.ttfaMs), hint: 'request → first answer token (after thinking)' },
        { label: 'decode tok/s', value: num(m.server?.predictedPerSecond), hint: 'llama-server reported generation speed', strong: true },
        { label: 'prefill tok/s', value: num(m.server?.promptPerSecond), hint: 'llama-server reported prompt processing speed' },
        { label: 'client tok/s', value: num(m.clientTokensPerSecond), hint: 'measured from token arrival at the lab server' },
        { label: 'total', value: ms(m.totalMs) },
        { label: 'prompt tokens', value: String(m.usage?.promptTokens ?? m.server?.promptTokens ?? '—') },
        { label: 'cached tokens', value: String(m.server?.cachedTokens ?? '—'), hint: 'prompt tokens reused from KV cache' },
        { label: 'completion tokens', value: String(m.usage?.completionTokens ?? m.server?.predictedTokens ?? '—') },
        { label: 'finish', value: m.finishReason ?? '—' },
    ];
});

const batchTiles = computed(() => {
    if (batch.value.length < 2) {
        return [];
    }

    const ttft = summarize(batch.value.map((m) => m.ttftMs ?? NaN));
    const tps = summarize(batch.value.map((m) => m.server?.predictedPerSecond ?? NaN));

    return [
        { label: `TTFT p50 (n=${ttft?.n ?? 0})`, value: ms(ttft?.p50) },
        { label: 'TTFT min / max', value: `${ms(ttft?.min)} / ${ms(ttft?.max)}` },
        { label: 'decode tok/s mean', value: num(tps?.mean) },
        { label: 'decode min / max', value: `${num(tps?.min)} / ${num(tps?.max)}` },
    ];
});
</script>

<template>
    <div class="card stack">
        <h2>Brain · <span class="mono muted">{{ model ?? 'unknown model' }}</span></h2>
        <div>
            <label>System prompt</label>
            <textarea v-model="form.system" rows="2" />
        </div>
        <div>
            <label>User prompt</label>
            <textarea v-model="form.prompt" rows="4" />
        </div>
        <div class="row">
            <div>
                <label>Preset (Qwen3.5 card)</label>
                <select v-model="form.preset">
                    <option value="instruct-general">Instruct (no thinking)</option>
                    <option value="thinking-general">Thinking · general</option>
                    <option value="thinking-precise">Thinking · precise</option>
                </select>
            </div>
            <div>
                <label>Max tokens</label>
                <input v-model.number="form.maxTokens" type="number" min="16" max="32768" />
            </div>
            <div>
                <label>Repeat (benchmark)</label>
                <input v-model.number="form.repeat" type="number" min="1" max="20" />
            </div>
            <div class="shrink">
                <label><input v-model="form.keepHistory" type="checkbox" /> keep conversation</label>
                <span class="muted mono">{{ history.length / 2 }} turns</span>
                <button v-if="history.length" class="link" @click="history = []">reset</button>
            </div>
            <button v-if="!running" class="primary" @click="run">Run</button>
            <button v-else @click="stop">Stop</button>
        </div>
        <p v-if="error" class="error">{{ error }}</p>
        <MetricGrid v-if="tiles.length" :items="tiles" />
        <MetricGrid v-if="batchTiles.length" :items="batchTiles" />
        <details v-if="reasoning" open>
            <summary>Reasoning ({{ reasoning.length }} chars)</summary>
            <div class="output reasoning">{{ reasoning }}</div>
        </details>
        <div class="output">{{ content || (running ? '…' : '') }}</div>
    </div>
</template>

<style scoped>
.link {
    border: none;
    background: none;
    color: var(--accent);
    padding: 0 4px;
}
</style>
