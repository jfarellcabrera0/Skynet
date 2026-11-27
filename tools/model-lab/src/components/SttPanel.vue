<script setup lang="ts">
import { computed, ref } from 'vue';
import type { SttResponse } from '../../shared/api.ts';
import { api } from '../lib/api.ts';
import { ms, num } from '../lib/format.ts';
import { recordRun } from '../lib/history.ts';
import AudioInput from './AudioInput.vue';
import MetricGrid from './MetricGrid.vue';

const props = defineProps<{ model: string | null }>();

const language = ref('es');
const result = ref<SttResponse | null>(null);
const audioUrl = ref<string | null>(null);
const lastWav = ref<Blob | null>(null);
const running = ref(false);
const error = ref<string | null>(null);

async function onAudio(wav: Blob) {
    lastWav.value = wav;

    if (audioUrl.value) {
        URL.revokeObjectURL(audioUrl.value);
    }

    audioUrl.value = URL.createObjectURL(wav);
    await transcribe();
}

async function transcribe() {
    if (!lastWav.value) {
        return;
    }

    running.value = true;
    error.value = null;

    try {
        result.value = await api.stt(lastWav.value, language.value);
        const m = result.value.metrics;
        recordRun({
            kind: 'stt',
            model: props.model,
            label: result.value.text.slice(0, 70),
            ok: true,
            metrics: { total_ms: m.totalMs, audio_s: m.audioSec, rtf: m.rtf },
        });
    } catch (e) {
        error.value = e instanceof Error ? e.message : String(e);
        recordRun({ kind: 'stt', model: props.model, label: 'transcription', ok: false, error: error.value, metrics: {} });
    } finally {
        running.value = false;
    }
}

const tiles = computed(() => {
    const m = result.value?.metrics;

    return m
        ? [
              { label: 'latency', value: ms(m.totalMs), strong: true },
              { label: 'audio', value: `${num(m.audioSec, 2)} s` },
              { label: 'RTF', value: num(m.rtf, 3), hint: 'processing / audio duration; < 1 is faster than real time', strong: true },
              { label: '× real time', value: m.rtf ? `${num(1 / m.rtf, 1)}×` : '—' },
              { label: 'language', value: m.language ?? language.value },
          ]
        : [];
});
</script>

<template>
    <div class="card stack">
        <h2>STT · <span class="mono muted">{{ model ?? 'whisper' }}</span></h2>
        <div class="row">
            <div class="shrink" style="width: 140px">
                <label>Language</label>
                <select v-model="language">
                    <option value="es">es</option>
                    <option value="en">en</option>
                    <option value="auto">auto</option>
                </select>
            </div>
            <AudioInput @audio="onAudio" />
            <button class="shrink" :disabled="!lastWav || running" @click="transcribe">Re-run</button>
        </div>
        <audio v-if="audioUrl" :src="audioUrl" controls />
        <p v-if="running" class="muted">transcribing…</p>
        <p v-if="error" class="error">{{ error }}</p>
        <MetricGrid v-if="tiles.length" :items="tiles" />
        <div v-if="result" class="output">{{ result.text }}</div>
        <details v-if="result">
            <summary>Raw response</summary>
            <pre class="output mono">{{ JSON.stringify(result.raw, null, 2) }}</pre>
        </details>
    </div>
</template>
