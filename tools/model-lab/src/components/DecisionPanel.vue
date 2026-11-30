<script setup lang="ts">
import { computed, ref } from 'vue';
import type { DecisionResponse } from '../../shared/api.ts';
import { api } from '../lib/api.ts';
import { ms } from '../lib/format.ts';
import { recordRun } from '../lib/history.ts';
import MetricGrid from './MetricGrid.vue';

const props = defineProps<{ model: string | null }>();

// Questions follow Laya's typed-decision format: choice / score / noul.
const PRESETS: Record<string, { state: object; questions: object }> = {
    'Router de herramientas': {
        state: { mensaje: '¿Tengo algo en la agenda mañana por la tarde?' },
        questions: {
            herramienta: {
                type: 'choice',
                instructions: '¿Qué herramienta necesita el asistente para responder a `mensaje`?',
                criteria: {
                    calendario: 'eventos, reuniones, agenda, disponibilidad',
                    correo: 'emails, Gmail, bandeja de entrada, responder correos',
                    pedidos: 'Amazon, envíos, paquetes, seguimiento',
                    notas: 'Obsidian, guardar o buscar notas personales',
                    web: 'buscar información pública en internet',
                    ninguna: 'saludo, charla, opinión, nada que consultar',
                },
            },
            // A score question needs `criteria` as a list of levels, index 0 first;
            // Laya answers with a 0..n-1 score and a legend.
            urgencia: {
                type: 'score',
                instructions: '¿Qué tan urgente es `mensaje` para el usuario?',
                criteria: ['nada urgente, puede esperar', 'algo urgente, hoy', 'muy urgente, ahora mismo'],
            },
            accion_irreversible: {
                type: 'noul',
                instructions: '¿`mensaje` pide una acción irreversible, como enviar, borrar o comprar?',
            },
        },
    },
    'Triage de email': {
        state: {
            asunto: 'Factura pendiente - vence el viernes',
            cuerpo: 'Hola, te recordamos que la factura 2026-118 vence este viernes. Puedes pagarla desde el enlace.',
        },
        questions: {
            categoria: {
                type: 'choice',
                instructions: '¿A qué categoría pertenece el email (`asunto`, `cuerpo`)?',
                criteria: { facturas: 'pagos, facturas, cobros', trabajo: 'proyectos, reuniones, clientes', personal: 'amigos, familia', spam: 'publicidad, phishing' },
            },
            notificar: { type: 'noul', instructions: '¿Debería el asistente avisar al usuario de este email ahora?' },
        },
    },
};

const presetName = ref(Object.keys(PRESETS)[0]);
const stateText = ref('');
const questionsText = ref('');
const model = ref('');
const result = ref<DecisionResponse | null>(null);
const running = ref(false);
const error = ref<string | null>(null);

function loadPreset() {
    const p = PRESETS[presetName.value];
    stateText.value = JSON.stringify(p.state, null, 2);
    questionsText.value = JSON.stringify(p.questions, null, 2);
}

loadPreset();

async function run() {
    running.value = true;
    error.value = null;

    try {
        const state = JSON.parse(stateText.value);
        const questions = JSON.parse(questionsText.value);
        result.value = await api.decision({ state, questions, model: model.value || undefined });
        const m = result.value.metrics;
        recordRun({
            kind: 'decision',
            model: m.model ?? props.model,
            label: `${presetName.value}: ${JSON.stringify(state).slice(0, 50)}`,
            ok: true,
            metrics: { total_ms: m.totalMs, input_tokens: m.inputTokens },
        });
    } catch (e) {
        error.value = e instanceof Error ? e.message : String(e);
        recordRun({ kind: 'decision', model: props.model, label: presetName.value, ok: false, error: error.value, metrics: {} });
    } finally {
        running.value = false;
    }
}

const answers = computed(() => {
    const raw = (result.value?.result as { answers?: Record<string, Record<string, unknown>> } | undefined)?.answers;

    return raw ? Object.entries(raw) : [];
});

function headline(answer: Record<string, unknown>): string {
    for (const key of ['choice', 'score', 'noul']) {
        if (key in answer) {
            const v = answer[key];

            return typeof v === 'number' ? v.toFixed(3) : String(v);
        }
    }

    return '—';
}

const tiles = computed(() => {
    const m = result.value?.metrics;

    return m
        ? [
              { label: 'latency', value: ms(m.totalMs), strong: true },
              { label: 'checkpoint', value: m.model ?? '—' },
              { label: 'input tokens', value: String(m.inputTokens ?? '—') },
          ]
        : [];
});
</script>

<template>
    <div class="card stack">
        <h2>Decision · <span class="mono muted">Laya (CPU)</span></h2>
        <div class="row">
            <div>
                <label>Preset</label>
                <select v-model="presetName" @change="loadPreset">
                    <option v-for="name in Object.keys(PRESETS)" :key="name">{{ name }}</option>
                </select>
            </div>
            <div>
                <label>Checkpoint (empty = auto-route by language)</label>
                <select v-model="model">
                    <option value="">auto</option>
                    <option value="multilingual">multilingual</option>
                    <option value="english">english</option>
                </select>
            </div>
            <button class="primary" :disabled="running" @click="run">{{ running ? 'Deciding…' : 'Decide' }}</button>
        </div>
        <div class="row">
            <div>
                <label>State (JSON)</label>
                <textarea v-model="stateText" rows="8" />
            </div>
            <div>
                <label>Questions (JSON)</label>
                <textarea v-model="questionsText" rows="8" />
            </div>
        </div>
        <p v-if="error" class="error">{{ error }}</p>
        <MetricGrid v-if="tiles.length" :items="tiles" />
        <table v-if="answers.length" class="answers">
            <thead>
                <tr><th>question</th><th>answer</th><th>confidence</th><th>details</th></tr>
            </thead>
            <tbody>
                <tr v-for="[id, a] in answers" :key="id">
                    <td class="mono">{{ id }}</td>
                    <td class="mono strong">{{ headline(a) }}</td>
                    <td class="mono">{{ typeof a.confidence === 'number' ? a.confidence.toFixed(3) : '—' }}</td>
                    <td class="mono muted small">{{ JSON.stringify(a.probabilities ?? a.probs ?? a.action ?? '') }}</td>
                </tr>
            </tbody>
        </table>
        <details v-if="result">
            <summary>Raw response</summary>
            <pre class="output mono">{{ JSON.stringify(result.result, null, 2) }}</pre>
        </details>
    </div>
</template>

<style scoped>
.answers {
    width: 100%;
    border-collapse: collapse;
}

.answers th,
.answers td {
    text-align: left;
    padding: 6px 8px;
    border-bottom: 1px solid var(--line);
    vertical-align: top;
}

.answers th {
    color: var(--muted);
    font-size: 12px;
    font-weight: 500;
}

.strong {
    color: var(--decision);
    font-weight: 600;
}

.small {
    font-size: 12px;
    word-break: break-all;
}
</style>
