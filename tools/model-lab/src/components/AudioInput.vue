<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue';
import { MicRecorder, toWav16k } from '../lib/audio.ts';

const emit = defineEmits<{ audio: [wav: Blob, durationSec: number] }>();

const recording = ref(false);
const busy = ref(false);
const error = ref<string | null>(null);
let recorder: MicRecorder | null = null;
let startedAt = 0;
const elapsed = ref(0);
let timer: ReturnType<typeof setInterval> | null = null;

async function toggle() {
    error.value = null;

    try {
        if (!recording.value) {
            recorder = new MicRecorder();
            await recorder.start();
            recording.value = true;
            startedAt = performance.now();
            timer = setInterval(() => (elapsed.value = (performance.now() - startedAt) / 1000), 100);

            return;
        }

        recording.value = false;
        clearTimer();
        busy.value = true;
        const blob = await recorder!.stop();
        const { wav, durationSec } = await toWav16k(blob);
        emit('audio', wav, durationSec);
    } catch (e) {
        recording.value = false;
        clearTimer();
        error.value = e instanceof Error ? e.message : String(e);
    } finally {
        busy.value = false;
    }
}

async function onFile(event: Event) {
    const file = (event.target as HTMLInputElement).files?.[0];

    if (!file) {
        return;
    }

    error.value = null;
    busy.value = true;

    try {
        const { wav, durationSec } = await toWav16k(file);
        emit('audio', wav, durationSec);
    } catch (e) {
        error.value = `Could not decode ${file.name}: ${e instanceof Error ? e.message : e}`;
    } finally {
        busy.value = false;
        (event.target as HTMLInputElement).value = '';
    }
}

function clearTimer() {
    if (timer) {
        clearInterval(timer);
        timer = null;
    }
}

onBeforeUnmount(clearTimer);
</script>

<template>
    <div class="row">
        <button class="shrink" :class="{ recording }" :disabled="busy" @click="toggle">
            {{ recording ? `■ Stop (${elapsed.toFixed(1)} s)` : '● Record' }}
        </button>
        <label class="shrink file">
            <input type="file" accept="audio/*" :disabled="busy || recording" @change="onFile" />
            <span>Upload audio…</span>
        </label>
        <span v-if="busy" class="muted shrink">processing…</span>
    </div>
    <p v-if="error" class="error">{{ error }}</p>
</template>

<style scoped>
.file {
    margin: 0;
    color: var(--text);
    font-size: 14px;
    border: 1px dashed var(--line);
    border-radius: 6px;
    padding: 7px 14px;
    cursor: pointer;
}

.file input {
    display: none;
}
</style>
