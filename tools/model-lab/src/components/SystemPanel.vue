<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import type { SystemSnapshot } from '../../shared/api.ts';
import { api } from '../lib/api.ts';
import { mib, num, pct } from '../lib/format.ts';
import Sparkline from './Sparkline.vue';

const POLL_MS = 2000;
const WINDOW = 90;

const snapshot = ref<SystemSnapshot | null>(null);
const util = ref<number[]>([]);
const vram = ref<number[]>([]);
const error = ref<string | null>(null);
let timer: ReturnType<typeof setTimeout> | null = null;
let stopped = false;

async function poll() {
    try {
        const s = await api.system();
        snapshot.value = s;
        error.value = null;
        const gpu = s.gpus[0];

        if (gpu) {
            util.value = [...util.value, gpu.utilizationPct].slice(-WINDOW);
            vram.value = [...vram.value, gpu.memoryUsedMiB].slice(-WINDOW);
        }
    } catch (e) {
        error.value = e instanceof Error ? e.message : String(e);
    }

    if (!stopped) {
        timer = setTimeout(poll, POLL_MS);
    }
}

onMounted(poll);
onBeforeUnmount(() => {
    stopped = true;

    if (timer) {
        clearTimeout(timer);
    }
});
</script>

<template>
    <div class="card stack">
        <h2>System</h2>
        <p v-if="error" class="error">{{ error }}</p>
        <template v-for="gpu in snapshot?.gpus ?? []" :key="gpu.name">
            <div>
                <h3>GPU · {{ gpu.name }}</h3>
                <div class="kv"><span>utilization</span><span class="mono">{{ pct(gpu.utilizationPct) }}</span></div>
                <Sparkline :values="util" :max="100" color="var(--brain)" />
                <div class="kv"><span>VRAM</span><span class="mono">{{ mib(gpu.memoryUsedMiB) }} / {{ mib(gpu.memoryTotalMiB) }}</span></div>
                <Sparkline :values="vram" :max="gpu.memoryTotalMiB" color="var(--tts)" />
                <div class="kv"><span>temp · power</span><span class="mono">{{ gpu.temperatureC ?? '—' }} °C · {{ num(gpu.powerW, 0) }} W</span></div>
            </div>
        </template>
        <p v-if="snapshot?.gpuError" class="muted small">GPU: {{ snapshot.gpuError }}</p>

        <div v-if="snapshot?.brain">
            <h3>Brain (llama-server)</h3>
            <div class="kv"><span>context</span><span class="mono">{{ snapshot.brain.nCtx ?? '—' }}</span></div>
            <div class="kv"><span>busy slots</span><span class="mono">{{ snapshot.brain.requestsProcessing ?? '—' }}</span></div>
            <div class="kv"><span>avg prefill · decode tok/s</span><span class="mono">{{ num(snapshot.brain.avgPrefillTps) }} · {{ num(snapshot.brain.avgDecodeTps) }}</span></div>
            <div class="kv"><span>tokens in / cached / out</span><span class="mono">{{ snapshot.brain.promptTokensTotal ?? '—' }} / {{ snapshot.brain.cachedPromptTokensTotal ?? '—' }} / {{ snapshot.brain.predictedTokensTotal ?? '—' }}</span></div>
        </div>

        <div>
            <h3>Containers</h3>
            <table v-if="snapshot?.containers.length" class="containers">
                <tbody>
                    <tr v-for="c in snapshot.containers" :key="c.service">
                        <td>{{ c.service }}</td>
                        <td class="mono">{{ pct(c.cpuPct) }}</td>
                        <td class="mono">{{ mib(c.memMiB) }}</td>
                    </tr>
                </tbody>
            </table>
            <p v-else-if="snapshot?.containersError" class="muted small">{{ snapshot.containersError }}</p>
            <p class="muted small">CPU 100% = one core. RAM excludes page cache.</p>
        </div>
    </div>
</template>

<style scoped>
.kv {
    display: flex;
    justify-content: space-between;
    font-size: 13px;
    margin-top: 6px;
}

.kv span:first-child {
    color: var(--muted);
}

.containers {
    width: 100%;
    font-size: 13px;
    border-collapse: collapse;
}

.containers td {
    padding: 3px 0;
}

.containers td:not(:first-child) {
    text-align: right;
}

.small {
    font-size: 12px;
}
</style>
