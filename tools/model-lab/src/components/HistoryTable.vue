<script setup lang="ts">
import { computed, ref } from 'vue';
import { time } from '../lib/format.ts';
import { clearRuns, exportRuns, history } from '../lib/history.ts';
import type { RunKind } from '../lib/history.ts';

const filter = ref<RunKind | 'all'>('all');
const runs = computed(() => history.runs.filter((r) => filter.value === 'all' || r.kind === filter.value));

function fmt(key: string, v: number | null): string {
    if (v == null) {
        return '—';
    }

    if (key.endsWith('_ms')) {
        return `${Math.round(v)} ms`;
    }

    return Number.isInteger(v) ? String(v) : v.toFixed(key === 'rtf' ? 3 : 1);
}
</script>

<template>
    <div class="card stack">
        <div class="row">
            <h2 class="shrink" style="margin: 0">Run history</h2>
            <div class="shrink" style="width: 140px">
                <select v-model="filter">
                    <option value="all">all</option>
                    <option v-for="k in ['chat', 'tools', 'brain', 'stt', 'tts', 'decision', 'pipeline']" :key="k" :value="k">{{ k }}</option>
                </select>
            </div>
            <span />
            <button class="shrink" :disabled="!history.runs.length" @click="exportRuns">Export JSON</button>
            <button class="shrink" :disabled="!history.runs.length" @click="clearRuns">Clear</button>
        </div>
        <div class="scroll">
            <table>
                <thead>
                    <tr><th>time</th><th>kind</th><th>model</th><th>run</th><th>metrics</th></tr>
                </thead>
                <tbody>
                    <tr v-for="r in runs" :key="r.id" :class="{ failed: !r.ok }">
                        <td class="mono">{{ time(r.at) }}</td>
                        <td><span class="kind" :class="r.kind">{{ r.kind }}</span></td>
                        <td class="mono muted">{{ r.model ?? '—' }}</td>
                        <td class="label">{{ r.label }}<div v-if="r.error" class="error">{{ r.error }}</div></td>
                        <td class="mono metrics">
                            <span v-for="(v, k) in r.metrics" :key="k"><span class="muted">{{ k }}</span> {{ fmt(String(k), v) }}</span>
                        </td>
                    </tr>
                    <tr v-if="!runs.length"><td colspan="5" class="muted">No runs yet.</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</template>

<style scoped>
.scroll {
    max-height: 360px;
    overflow: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    font-size: 12px;
}

th,
td {
    text-align: left;
    padding: 6px 8px;
    border-bottom: 1px solid var(--line);
    vertical-align: top;
}

th {
    color: var(--muted);
    font-weight: 500;
    position: sticky;
    top: 0;
    background: var(--panel);
}

.label {
    max-width: 320px;
}

.metrics span + span {
    margin-left: 12px;
}

.failed td {
    opacity: 0.8;
}

.kind {
    border-radius: 4px;
    padding: 1px 6px;
    font-size: 11px;
    background: var(--panel-2);
}

.kind.brain {
    color: var(--brain);
}

.kind.stt {
    color: var(--stt);
}

.kind.tts {
    color: var(--tts);
}

.kind.decision,
.kind.tools {
    color: var(--decision);
}

.kind.pipeline,
.kind.chat {
    color: var(--accent);
}
</style>
