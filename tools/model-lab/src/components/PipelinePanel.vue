<script setup lang="ts">
import { computed, ref } from 'vue';
import { api, streamBrain } from '../lib/api.ts';
import { base64ToBlob } from '../lib/audio.ts';
import { ms } from '../lib/format.ts';
import { recordRun } from '../lib/history.ts';
import AudioInput from './AudioInput.vue';
import MetricGrid from './MetricGrid.vue';

// Voice round trip: mic -> STT -> (Laya route) -> brain -> TTS, timing each stage.
const SYSTEM = 'Eres Skynet, un asistente personal por voz. Responde en español en una o dos frases cortas, sin listas ni markdown.';

interface Stage {
    name: string;
    ms: number | null;
    detail: string;
}

const stages = ref<Stage[]>([]);
const transcript = ref('');
const reply = ref('');
const route = ref<string | null>(null);
const audioUrl = ref<string | null>(null);
const running = ref(false);
const error = ref<string | null>(null);
const useDecision = ref(true);

async function onAudio(wav: Blob, durationSec: number) {
    running.value = true;
    error.value = null;
    stages.value = [];
    transcript.value = '';
    reply.value = '';
    route.value = null;
    const t0 = performance.now();

    try {
        const stt = await api.stt(wav, 'es');
        transcript.value = stt.text;
        stages.value.push({ name: 'STT', ms: stt.metrics.totalMs, detail: `${durationSec.toFixed(1)} s audio` });

        if (useDecision.value) {
            const d = await api.decision({
                state: { mensaje: stt.text },
                questions: {
                    herramienta: {
                        type: 'choice',
                        instructions: '¿Qué herramienta necesita el asistente para responder a `mensaje`?',
                        criteria: { calendario: 'agenda y reuniones', correo: 'emails', pedidos: 'paquetes Amazon', notas: 'notas personales', web: 'buscar en internet', ninguna: 'charla' },
                    },
                },
            });
            const answer = (d.result as { answers?: { herramienta?: { choice?: string } } }).answers?.herramienta?.choice ?? null;
            route.value = answer;
            stages.value.push({ name: 'Decision', ms: d.metrics.totalMs, detail: answer ?? '—' });
        }

        let ttft: number | null = null;
        let brainTotal: number | null = null;
        await streamBrain(
            {
                messages: [
                    { role: 'system', content: SYSTEM },
                    { role: 'user', content: stt.text },
                ],
                thinking: false,
                temperature: 0.7,
                top_p: 0.8,
                top_k: 20,
                max_tokens: 200,
            },
            (e) => {
                if (e.type === 'content') {
                    reply.value += e.text;
                } else if (e.type === 'metrics') {
                    ttft = e.metrics.ttftMs;
                    brainTotal = e.metrics.totalMs;
                } else if (e.type === 'error') {
                    throw new Error(e.message);
                }
            },
        );
        stages.value.push({ name: 'Brain', ms: brainTotal, detail: `TTFT ${ms(ttft)}` });

        const tts = await api.tts({ engine: 'llama', input: reply.value.trim() || '…', lang: 'es', stream: true });
        stages.value.push({ name: 'TTS', ms: tts.metrics.totalMs, detail: `${tts.metrics.audioSec.toFixed(1)} s audio, first byte ${ms(tts.metrics.ttfbMs)}` });

        if (audioUrl.value) {
            URL.revokeObjectURL(audioUrl.value);
        }

        audioUrl.value = URL.createObjectURL(base64ToBlob(tts.audioB64, tts.mime));
        const total = performance.now() - t0;
        stages.value.push({ name: 'End to end', ms: total, detail: 'mic stop → reply audio ready' });

        recordRun({
            kind: 'pipeline',
            model: null,
            label: stt.text.slice(0, 60),
            ok: true,
            metrics: Object.fromEntries(stages.value.map((s) => [`${s.name.toLowerCase().replace(/\s+/g, '_')}_ms`, s.ms])),
        });
    } catch (e) {
        error.value = e instanceof Error ? e.message : String(e);
        recordRun({ kind: 'pipeline', model: null, label: transcript.value.slice(0, 60) || 'pipeline', ok: false, error: error.value, metrics: {} });
    } finally {
        running.value = false;
    }
}

const tiles = computed(() => stages.value.map((s) => ({ label: `${s.name} · ${s.detail}`, value: ms(s.ms), strong: s.name === 'End to end' })));
</script>

<template>
    <div class="card stack">
        <h2>Voice pipeline · <span class="muted">STT → Decision → Brain → TTS</span></h2>
        <p class="muted">Record a question in Spanish. Each stage runs on the local stack; the timings add up to the latency a voice turn would have.</p>
        <div class="row">
            <AudioInput @audio="onAudio" />
            <label class="shrink"><input v-model="useDecision" type="checkbox" /> route with Laya</label>
        </div>
        <p v-if="running" class="muted">running {{ stages.length ? `(${stages[stages.length - 1].name} done)` : '' }}…</p>
        <p v-if="error" class="error">{{ error }}</p>
        <MetricGrid v-if="tiles.length" :items="tiles" />
        <div v-if="transcript" class="output"><span class="muted">tú:</span> {{ transcript }}<template v-if="route"> <span class="muted">→ {{ route }}</span></template></div>
        <div v-if="reply" class="output"><span class="muted">skynet:</span> {{ reply }}</div>
        <audio v-if="audioUrl" :src="audioUrl" controls autoplay />
    </div>
</template>
