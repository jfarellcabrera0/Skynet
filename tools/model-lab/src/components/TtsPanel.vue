<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import type { TtsEngine, TtsResponse } from '../../shared/api.ts';
import { api } from '../lib/api.ts';
import { base64ToBlob, blobToBase64 } from '../lib/audio.ts';
import { ms, num } from '../lib/format.ts';
import { recordRun } from '../lib/history.ts';
import AudioInput from './AudioInput.vue';
import MetricGrid from './MetricGrid.vue';

const props = defineProps<{ models: Record<TtsEngine, string | null>; available: Record<TtsEngine, boolean> }>();

const form = reactive({
    engine: 'llama' as TtsEngine,
    input: 'Hola, soy Skynet. Mañana tienes tres reuniones; la primera es a las nueve y media con el equipo de diseño.',
    lang: 'es',
    voice: '',
    stream: true,
    refText: '',
});

const speakerRef = ref<{ b64: string; url: string; seconds: number } | null>(null);
const result = ref<TtsResponse | null>(null);
const audioUrl = ref<string | null>(null);
const running = ref(false);
const error = ref<string | null>(null);

async function onReference(wav: Blob, seconds: number) {
    speakerRef.value = { b64: await blobToBase64(wav), url: URL.createObjectURL(wav), seconds };
}

async function run() {
    running.value = true;
    error.value = null;

    try {
        const python = form.engine === 'python';
        result.value = await api.tts({
            engine: form.engine,
            input: form.input,
            lang: python ? (form.lang === 'es' ? 'spanish' : form.lang) : form.lang,
            voice: form.voice || undefined,
            stream: !python && form.stream,
            speakerRefB64: python ? undefined : speakerRef.value?.b64,
            speakerRefText: python ? undefined : form.refText || undefined,
        });

        if (audioUrl.value) {
            URL.revokeObjectURL(audioUrl.value);
        }

        audioUrl.value = URL.createObjectURL(base64ToBlob(result.value.audioB64, result.value.mime));
        const m = result.value.metrics;
        recordRun({
            kind: 'tts',
            model: props.models[form.engine],
            label: `${form.engine}${speakerRef.value && !python ? ' +ref' : ''}${form.stream && !python ? ' stream' : ''}: ${form.input.slice(0, 50)}`,
            ok: true,
            metrics: { ttfb_ms: m.ttfbMs, total_ms: m.totalMs, audio_s: m.audioSec, rtf: m.rtf, chars_per_s: m.charsPerSecond },
        });
    } catch (e) {
        error.value = e instanceof Error ? e.message : String(e);
        recordRun({ kind: 'tts', model: props.models[form.engine], label: form.input.slice(0, 50), ok: false, error: error.value, metrics: {} });
    } finally {
        running.value = false;
    }
}

const tiles = computed(() => {
    const m = result.value?.metrics;

    return m
        ? [
              { label: 'time to first audio', value: ms(m.ttfbMs), hint: 'request → first audio byte (streaming makes this < total)', strong: true },
              { label: 'total', value: ms(m.totalMs) },
              { label: 'audio', value: `${num(m.audioSec, 2)} s` },
              { label: 'RTF', value: num(m.rtf, 3), hint: 'synthesis time / audio duration; < 1 is faster than real time', strong: true },
              { label: 'chars/s', value: num(m.charsPerSecond, 0) },
              { label: 'sample rate', value: m.wav ? `${m.wav.sampleRate} Hz` : '—' },
              ...(m.serverSynthesisMs != null ? [{ label: 'server synth', value: ms(m.serverSynthesisMs) }] : []),
          ]
        : [];
});
</script>

<template>
    <div class="card stack">
        <h2>TTS · <span class="mono muted">{{ models[form.engine] ?? form.engine }}</span></h2>
        <div class="row">
            <div>
                <label>Engine</label>
                <select v-model="form.engine">
                    <option value="llama">llama-server · Qwen3-TTS 1.7B Base</option>
                    <option value="python" :disabled="!available.python">qwen-tts (PyTorch) · CustomVoice{{ available.python ? '' : ' — not running' }}</option>
                </select>
            </div>
            <div class="shrink" style="width: 110px">
                <label>Language</label>
                <select v-model="form.lang">
                    <option v-for="l in ['es', 'en', 'fr', 'de', 'it', 'pt']" :key="l" :value="l">{{ l }}</option>
                </select>
            </div>
            <div>
                <label>Voice {{ form.engine === 'python' ? '(serena, aiden, ryan…)' : '(optional, see /props)' }}</label>
                <input v-model="form.voice" type="text" placeholder="default" />
            </div>
            <label v-if="form.engine === 'llama'" class="shrink"><input v-model="form.stream" type="checkbox" /> stream</label>
        </div>
        <div>
            <label>Text</label>
            <textarea v-model="form.input" rows="3" />
        </div>
        <details v-if="form.engine === 'llama'" :open="!speakerRef">
            <summary>Reference voice (voice cloning; recommended for the Base model) {{ speakerRef ? `· ${num(speakerRef.seconds, 1)} s loaded` : '· none' }}</summary>
            <div class="stack" style="margin-top: 8px">
                <p class="muted">Record or upload 3–30 s of clean speech. It is sent to the local TTS container with each request and kept only in this page.</p>
                <AudioInput @audio="onReference" />
                <audio v-if="speakerRef" :src="speakerRef.url" controls />
                <div>
                    <label>Transcript of the reference (optional; enables in-context cloning)</label>
                    <input v-model="form.refText" type="text" />
                </div>
                <button v-if="speakerRef" class="shrink" @click="speakerRef = null">Clear reference</button>
            </div>
        </details>
        <div class="row">
            <button class="primary shrink" :disabled="running" @click="run">{{ running ? 'Synthesizing…' : 'Synthesize' }}</button>
        </div>
        <p v-if="error" class="error">{{ error }}</p>
        <MetricGrid v-if="tiles.length" :items="tiles" />
        <audio v-if="audioUrl" :src="audioUrl" controls autoplay />
    </div>
</template>
