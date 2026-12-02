<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import type { ToolInfo, ToolRunResult } from '../../shared/api.ts';
import { ms } from '../lib/format.ts';
import { recordRun } from '../lib/history.ts';
import { argsFromValues, fieldsFromSchema, loadTools, tools, valuesFromArgs } from '../lib/tools.ts';
import MetricGrid from './MetricGrid.vue';

// Runs one of the app's tools directly (POST /tools/{name}), no brain in the
// loop: the same argument check and approval gate a model's call goes through.

defineProps<{ online: boolean }>();

interface Run {
    tool: string;
    arguments: Record<string, unknown>;
    status: number;
    labMs: number;
    data: ToolRunResult;
}

const filter = ref('');
const selectedName = ref<string | null>(null);
const raw = ref(false);
const rawText = ref('{}');
const rawError = ref<string | null>(null);
const busy = ref(false);
const run = ref<Run | null>(null);
const requestError = ref<string | null>(null);
/** Form values per tool, so switching tools keeps what was typed. */
const valuesByTool = reactive<Record<string, Record<string, string>>>({});

const visible = computed(() => {
    const q = filter.value.trim().toLowerCase();

    return q ? tools.list.filter((t) => t.name.toLowerCase().includes(q) || t.description.toLowerCase().includes(q)) : tools.list;
});

const selected = computed<ToolInfo | null>(() => tools.list.find((t) => t.name === selectedName.value) ?? null);
const fields = computed(() => (selected.value ? fieldsFromSchema(selected.value.schema) : []));
const values = computed<Record<string, string>>(() => (selectedName.value ? (valuesByTool[selectedName.value] ?? {}) : {}));
const parsed = computed(() => argsFromValues(fields.value, values.value));
const hasExample = computed(() => !!selected.value?.example && Object.keys(selected.value.example).length > 0);
const missing = computed(() => fields.value.filter((f) => f.required && (values.value[f.name] ?? '').trim() === '').map((f) => f.name));

const resultError = computed(() => {
    const data = run.value?.data;
    const inner = data?.result as { error?: unknown } | undefined;

    return data?.error ?? (inner && typeof inner === 'object' && inner.error ? String(inner.error) : null);
});

const tiles = computed(() =>
    run.value
        ? [
              { label: 'round trip (lab → app → lab)', value: ms(run.value.labMs), strong: true },
              { label: 'tool (in the app)', value: ms(run.value.data.duration_ms ?? null), strong: true },
              { label: 'HTTP', value: String(run.value.status) },
              { label: 'effect', value: run.value.data.effect ?? '—' },
          ]
        : [],
);

/** The tool's example as form values (empty when it has none). */
function exampleValues(tool: ToolInfo): Record<string, string> {
    return valuesFromArgs(fieldsFromSchema(tool.schema), tool.example ?? {});
}

function loadExample() {
    if (selected.value) {
        valuesByTool[selected.value.name] = exampleValues(selected.value);
        rawText.value = JSON.stringify(selected.value.example ?? {}, null, 2);
    }
}

function clearForm() {
    if (selected.value) {
        valuesByTool[selected.value.name] = {};
        rawText.value = '{}';
    }
}

function select(name: string) {
    const tool = tools.list.find((t) => t.name === name);
    // First visit: start from the tool's example; later visits keep what was typed.
    valuesByTool[name] ??= tool ? exampleValues(tool) : {};
    selectedName.value = name;
    run.value = null;
    requestError.value = null;
    raw.value = false;
}

watch(raw, (on) => {
    if (on) {
        rawText.value = JSON.stringify(parsed.value.args, null, 2);
        rawError.value = null;
    } else {
        // Back to the form: carry over what was typed as JSON, if it parses.
        try {
            const args = JSON.parse(rawText.value) as Record<string, unknown>;

            if (selectedName.value) {
                valuesByTool[selectedName.value] = valuesFromArgs(fields.value, args);
            }
        } catch {
            // keep the form as it was
        }
    }
});

function currentArgs(): Record<string, unknown> | null {
    if (!raw.value) {
        return Object.keys(parsed.value.errors).length ? null : parsed.value.args;
    }

    try {
        const args: unknown = JSON.parse(rawText.value || '{}');

        if (!args || typeof args !== 'object' || Array.isArray(args)) {
            throw new Error('arguments must be a JSON object');
        }

        rawError.value = null;

        return args as Record<string, unknown>;
    } catch (e) {
        rawError.value = e instanceof Error ? e.message : String(e);

        return null;
    }
}

async function execute() {
    const tool = selected.value;
    const args = currentArgs();

    if (!tool || !args || busy.value) {
        return;
    }

    busy.value = true;
    requestError.value = null;
    run.value = null;

    try {
        const res = await fetch('/api/app/tools/run', {
            method: 'POST',
            headers: { 'content-type': 'application/json' },
            body: JSON.stringify({ name: tool.name, arguments: args }),
        });
        const body = (await res.json()) as { data?: ToolRunResult; labMs?: number; error?: string };

        if (!body.data) {
            throw new Error(body.error ?? `HTTP ${res.status}`);
        }

        run.value = { tool: tool.name, arguments: args, status: res.status, labMs: body.labMs ?? 0, data: body.data };
        recordRun({
            kind: 'tools',
            model: tool.name,
            label: `${tool.name} ${JSON.stringify(args)}`.slice(0, 80),
            ok: res.ok && !resultError.value,
            error: resultError.value ?? undefined,
            metrics: { turn_ms: run.value.labMs, tool_ms: body.data.duration_ms ?? null },
        });
    } catch (e) {
        requestError.value = e instanceof Error ? e.message : String(e);
    } finally {
        busy.value = false;
    }
}

onMounted(() => {
    if (!tools.list.length) {
        void loadTools();
    }
});
</script>

<template>
    <div class="card stack">
        <div class="row head">
            <h2 class="shrink" style="margin: 0">Tools · <span class="muted">run one directly, no brain</span></h2>
            <span />
            <span class="shrink muted small">{{ tools.list.length }} registered</span>
            <button class="shrink" :disabled="tools.loading" @click="loadTools">Reload</button>
        </div>

        <p v-if="!online" class="error">The app is not reachable, so its tools cannot be listed or run.</p>
        <p v-if="tools.error" class="error">tools: {{ tools.error }}</p>

        <div class="layout">
            <div class="list stack">
                <input v-model="filter" type="text" placeholder="Filter tools…" />
                <div class="items">
                    <button
                        v-for="t in visible"
                        :key="t.name"
                        class="item"
                        :class="{ active: t.name === selectedName }"
                        :title="t.description"
                        @click="select(t.name)"
                    >
                        <span class="mono">{{ t.name }}</span>
                        <span class="effect" :class="t.effect">{{ t.effect }}</span>
                    </button>
                    <p v-if="!visible.length && !tools.loading" class="muted small">No tools.</p>
                </div>
            </div>

            <div v-if="selected" class="detail stack">
                <div>
                    <h3>
                        <span class="mono">{{ selected.name }}</span> <span class="effect" :class="selected.effect">{{ selected.effect }}</span>
                    </h3>
                    <p class="desc">{{ selected.description }}</p>
                    <p v-if="selected.effect === 'external'" class="warn small">
                        External tool: unless a pre-approval covers it, this creates a pending action and pushes an approval request to your phone.
                        Approve it there; <span class="mono">confirmar_accion</span> cannot approve from this tab.
                    </p>
                </div>

                <p v-if="selected.effect === 'internal'" class="warn small">
                    Internal tool: running it really writes to Skynet's own data (memory, notes vault, reminders or places). Memory is append-only.
                </p>

                <div v-if="fields.length" class="row form-actions">
                    <label class="inline shrink"><input v-model="raw" type="checkbox" /> raw JSON arguments</label>
                    <span />
                    <button v-if="hasExample" class="shrink small" @click="loadExample">Load example</button>
                    <button class="shrink small" @click="clearForm">Clear</button>
                </div>
                <p v-if="fields.length && !hasExample && missing.length" class="muted small">
                    No example: this tool needs a value from an earlier result or chat turn, such as an id (see the field descriptions).
                </p>

                <template v-if="raw">
                    <textarea v-model="rawText" rows="8" spellcheck="false" />
                    <p v-if="rawError" class="error">{{ rawError }}</p>
                </template>
                <template v-else>
                    <p v-if="!fields.length" class="muted small">This tool takes no arguments.</p>
                    <div v-for="f in fields" :key="f.name" class="field">
                        <label :for="`arg-${f.name}`">
                            <span class="mono">{{ f.name }}</span><b v-if="f.required" class="req">*</b>
                            <span class="mono muted"> {{ f.type }}</span>
                            <span v-if="f.description" class="muted"> · {{ f.description }}</span>
                        </label>
                        <select v-if="f.kind === 'boolean'" :id="`arg-${f.name}`" v-model="values[f.name]">
                            <option value="">(not set)</option>
                            <option value="true">true</option>
                            <option value="false">false</option>
                        </select>
                        <select v-else-if="f.kind === 'enum'" :id="`arg-${f.name}`" v-model="values[f.name]">
                            <option value="">(not set)</option>
                            <option v-for="o in f.options" :key="o" :value="o">{{ o }}</option>
                        </select>
                        <input
                            v-else-if="f.kind === 'number' || f.kind === 'integer'"
                            :id="`arg-${f.name}`"
                            v-model="values[f.name]"
                            type="text"
                            inputmode="decimal"
                            class="mono"
                        />
                        <textarea
                            v-else-if="f.kind === 'string' && (f.multiline || (values[f.name] ?? '').includes('\n'))"
                            :id="`arg-${f.name}`"
                            v-model="values[f.name]"
                            rows="6"
                            spellcheck="false"
                        />
                        <textarea
                            v-else-if="f.kind === 'json'"
                            :id="`arg-${f.name}`"
                            v-model="values[f.name]"
                            rows="2"
                            spellcheck="false"
                            :placeholder="f.type.startsWith('array') ? '[ … ]' : '{ … }'"
                        />
                        <input v-else :id="`arg-${f.name}`" v-model="values[f.name]" type="text" />
                        <p v-if="parsed.errors[f.name]" class="error">{{ parsed.errors[f.name] }}</p>
                    </div>
                </template>

                <div class="row">
                    <span v-if="!raw && missing.length" class="muted small">missing required: {{ missing.join(', ') }} (the app will reject it)</span>
                    <span v-else />
                    <button class="primary shrink" :disabled="busy || !online" @click="execute">{{ busy ? 'Running…' : 'Run tool' }}</button>
                </div>

                <p v-if="requestError" class="error">{{ requestError }}</p>

                <template v-if="run">
                    <MetricGrid :items="tiles" />
                    <p v-if="resultError" class="error">{{ resultError }}<template v-if="run.data.message">: {{ run.data.message }}</template></p>
                    <ul v-if="run.data.validation?.length" class="error">
                        <li v-for="v in run.data.validation" :key="v">{{ v }}</li>
                    </ul>
                    <div class="mono small"><span class="muted">args</span> {{ JSON.stringify(run.arguments) }}</div>
                    <pre class="output mono small result">{{ JSON.stringify(run.data.result ?? run.data, null, 2) }}</pre>
                </template>
            </div>
            <p v-else class="muted detail">Pick a tool on the left to see its schema and run it.</p>
        </div>
    </div>
</template>

<style scoped>
.head {
    align-items: center;
}

.small {
    font-size: 12px;
}

.layout {
    display: grid;
    grid-template-columns: 240px minmax(0, 1fr);
    gap: 16px;
    align-items: start;
}

.items {
    display: flex;
    flex-direction: column;
    gap: 2px;
    max-height: 560px;
    overflow-y: auto;
}

.item {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 6px;
    text-align: left;
    background: none;
    border-color: transparent;
    padding: 5px 8px;
    font-size: 12px;
}

.item.active {
    background: var(--panel-2);
    border-color: var(--line);
    color: var(--accent);
}

.effect {
    font-family: var(--mono);
    font-size: 10px;
    border-radius: 4px;
    padding: 0 5px;
    background: var(--panel-2);
    color: var(--muted);
    text-transform: none;
    letter-spacing: 0;
}

.effect.internal {
    color: var(--tts);
}

.effect.external {
    color: var(--bad);
}

h3 {
    text-transform: none;
    letter-spacing: 0;
    font-size: 14px;
    color: var(--text);
}

.desc {
    margin: 0;
    color: var(--muted);
    white-space: pre-wrap;
}

.warn {
    color: var(--warn);
    margin: 8px 0 0;
}

.form-actions {
    align-items: center;
}

.form-actions button {
    padding: 3px 10px;
}

.inline {
    margin: 0;
    display: flex;
    align-items: center;
    gap: 6px;
}

.field label {
    font-size: 12px;
}

.req {
    color: var(--accent);
    margin-left: 2px;
}

.result {
    margin: 0;
}

@media (max-width: 720px) {
    .layout {
        grid-template-columns: 1fr;
    }
}
</style>
