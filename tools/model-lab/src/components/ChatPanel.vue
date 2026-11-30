<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue';
import { base64ToBlob, MicRecorder, toWav16k } from '../lib/audio.ts';
import { ms } from '../lib/format.ts';
import { recordRun } from '../lib/history.ts';
import { enabledToolsForChat, isEnabled, loadTools, setAllEnabled, setEnabled, tools } from '../lib/tools.ts';
import MetricGrid from './MetricGrid.vue';

// Drives the real Skynet app (POST /chat): orchestrator, tools, memory and
// persisted sessions. Text goes straight to the brain; recorded audio goes
// through the app's STT first. Use it to try new tools end to end.

const props = defineProps<{ online: boolean; url: string | null }>();

interface ToolCall {
    name: string;
    arguments: Record<string, unknown>;
    result: unknown;
    duration_ms?: number;
}

interface TurnMetrics {
    labMs: number;
    totalMs: number | null;
    sttMs: number | null;
    brainCalls: number | null;
    brainMs: number | null;
    toolsMs: number | null;
    ttsMs?: number | null;
}

interface Item {
    role: 'user' | 'assistant' | 'error';
    content: string;
    input?: 'text' | 'audio';
    tools?: ToolCall[];
    metrics?: TurnMetrics;
    audioUrl?: string;
}

const PROMPTS = [
    '¿Qué hora es?',
    '¿Qué tengo mañana en el calendario?',
    '¿Tengo correos nuevos importantes?',
    'Busca en la web qué es el protocolo MCP.',
    'Recuerda que prefiero respuestas cortas.',
    'Suma 1234 y 5678.',
];

const SESSION_KEY = 'skynet-model-lab:chat-session';

function storedSession(): string {
    try {
        const existing = localStorage.getItem(SESSION_KEY);

        if (existing) {
            return existing;
        }

        const id = `lab-${crypto.randomUUID().slice(0, 8)}`;
        localStorage.setItem(SESSION_KEY, id);

        return id;
    } catch {
        return `lab-${crypto.randomUUID().slice(0, 8)}`;
    }
}

const sessionId = ref(storedSession());
const items = ref<Item[]>([]);
const draft = ref('');
const busy = ref(false);
const speak = ref(false);
const recording = ref(false);
const threadEl = ref<HTMLElement | null>(null);
let recorder: MicRecorder | null = null;

const enabledCount = computed(() => tools.list.filter((t) => isEnabled(t.name)).length);

const lastMetrics = computed(() => [...items.value].reverse().find((i) => i.metrics)?.metrics ?? null);

const tiles = computed(() => {
    const m = lastMetrics.value;

    return m
        ? [
              { label: 'turn (lab → app → lab)', value: ms(m.labMs), strong: true },
              { label: 'app total', value: ms(m.totalMs) },
              { label: 'STT', value: ms(m.sttMs) },
              { label: 'brain', value: `${ms(m.brainMs)} · ${m.brainCalls ?? '—'} call${m.brainCalls === 1 ? '' : 's'}`, strong: true },
              { label: 'tools', value: ms(m.toolsMs) },
              ...(m.ttsMs != null ? [{ label: 'TTS (app /tts)', value: ms(m.ttsMs) }] : []),
          ]
        : [];
});

async function scrollDown() {
    await nextTick();
    threadEl.value?.scrollTo({ top: threadEl.value.scrollHeight, behavior: 'smooth' });
}

function normalizeTrace(trace: unknown): ToolCall[] {
    if (Array.isArray(trace)) {
        return trace as ToolCall[];
    }

    if (trace && typeof trace === 'object' && 'name' in trace) {
        return [trace as ToolCall];
    }

    return [];
}

async function loadHistory() {
    try {
        const res = await fetch(`/api/app/history?session_id=${encodeURIComponent(sessionId.value)}`);

        if (!res.ok) {
            return;
        }

        const body = (await res.json()) as { history?: { role: string; content: string; tool_trace?: unknown }[] };
        items.value = (body.history ?? []).map((h) => ({
            role: h.role === 'user' ? 'user' : 'assistant',
            content: h.content,
            tools: normalizeTrace(h.tool_trace),
        }));
        await scrollDown();
    } catch {
        // the app may not be up yet; the header chip shows that
    }
}

function newSession() {
    sessionId.value = `lab-${crypto.randomUUID().slice(0, 8)}`;

    try {
        localStorage.setItem(SESSION_KEY, sessionId.value);
    } catch {
        // per-tab session only
    }

    items.value = [];
}

async function send(body: BodyInit, headers: Record<string, string>, userText: string, input: 'text' | 'audio') {
    busy.value = true;
    const pending: Item = { role: 'user', content: userText, input };
    items.value.push(pending);
    await scrollDown();

    try {
        const res = await fetch('/api/app/chat', { method: 'POST', body, headers });
        const { data, labMs, error } = (await res.json()) as { data?: any; labMs?: number; error?: string };

        if (!res.ok || !data || data.error || data.errors) {
            const message = error ?? data?.message ?? `HTTP ${res.status}`;
            items.value.push({ role: 'error', content: `${data?.error ?? 'error'}: ${message}` });
            recordRun({ kind: 'chat', model: 'skynet', label: userText.slice(0, 60), ok: false, error: message, metrics: {} });

            return;
        }

        if (input === 'audio') {
            pending.content = data.transcript ?? '(no transcript)';
        }

        const metrics: TurnMetrics = {
            labMs: labMs ?? 0,
            totalMs: data.timings?.total_ms ?? null,
            sttMs: data.timings?.stt_ms ?? null,
            brainCalls: data.metrics?.brain_calls ?? null,
            brainMs: data.metrics?.brain_ms ?? null,
            toolsMs: data.metrics?.tools_ms ?? null,
        };
        const reply: Item = { role: 'assistant', content: data.reply, tools: data.tool_calls ?? [], metrics };
        items.value.push(reply);
        await scrollDown();

        if (speak.value) {
            await speakReply(reply);
        }

        recordRun({
            kind: 'chat',
            model: 'skynet',
            label: `${input === 'audio' ? '🎤 ' : ''}${pending.content.slice(0, 60)}`,
            ok: true,
            metrics: {
                turn_ms: metrics.labMs,
                stt_ms: metrics.sttMs,
                brain_ms: metrics.brainMs,
                brain_calls: metrics.brainCalls,
                tools_ms: metrics.toolsMs,
                tts_ms: metrics.ttsMs ?? null,
            },
        });
    } catch (e) {
        items.value.push({ role: 'error', content: e instanceof Error ? e.message : String(e) });
    } finally {
        busy.value = false;
        await scrollDown();
    }
}

async function speakReply(item: Item) {
    try {
        const res = await fetch('/api/app/tts', {
            method: 'POST',
            headers: { 'content-type': 'application/json' },
            body: JSON.stringify({ text: item.content }),
        });
        const body = (await res.json()) as { audioB64?: string; mime?: string; totalMs?: number; error?: any };

        if (!res.ok || !body.audioB64) {
            items.value.push({ role: 'error', content: `tts: ${body.error?.message ?? body.error?.error ?? `HTTP ${res.status}`}` });

            return;
        }

        item.audioUrl = URL.createObjectURL(base64ToBlob(body.audioB64, body.mime ?? 'audio/wav'));

        if (item.metrics) {
            item.metrics.ttsMs = body.totalMs ?? null;
        }

        void new Audio(item.audioUrl).play().catch(() => {});
    } catch (e) {
        items.value.push({ role: 'error', content: `tts: ${e instanceof Error ? e.message : e}` });
    }
}

function sendText(text = draft.value) {
    const message = text.trim();

    if (!message || busy.value) {
        return;
    }

    draft.value = '';
    const body = { message, session_id: sessionId.value, tools: enabledToolsForChat() };
    void send(JSON.stringify(body), { 'content-type': 'application/json' }, message, 'text');
}

async function toggleMic() {
    if (recording.value) {
        recording.value = false;
        const clip = await recorder!.stop();
        const { wav } = await toWav16k(clip);
        const form = new FormData();
        form.append('audio', new File([wav], 'turn.wav', { type: 'audio/wav' }));
        form.append('session_id', sessionId.value);
        const enabled = enabledToolsForChat();

        if (enabled) {
            // One blank entry means "no tools" (multipart cannot send []).
            (enabled.length ? enabled : ['']).forEach((name) => form.append('tools[]', name));
        }

        await send(form, {}, '🎤 transcribing…', 'audio');

        return;
    }

    try {
        recorder = new MicRecorder();
        await recorder.start();
        recording.value = true;
    } catch (e) {
        items.value.push({ role: 'error', content: `mic: ${e instanceof Error ? e.message : e}` });
    }
}

function onKey(event: KeyboardEvent) {
    if (event.key === 'Enter' && !event.shiftKey) {
        event.preventDefault();
        sendText();
    }
}

onMounted(() => {
    void loadHistory();

    if (!tools.list.length) {
        void loadTools();
    }
});
</script>

<template>
    <div class="card stack chat">
        <div class="row head">
            <h2 class="shrink" style="margin: 0">Chat · <span class="muted">Skynet app</span></h2>
            <span class="shrink mono muted small">{{ url ?? '' }}</span>
            <span />
            <span class="shrink mono small">session <b>{{ sessionId }}</b></span>
            <button class="shrink" :disabled="busy" @click="newSession">New session</button>
        </div>

        <p v-if="!online" class="error">
            The app is not reachable. Start it with <code>docker compose --profile app up -d</code> (or <code>composer dev</code>) and check
            <code>SKYNET_APP_URL</code>.
        </p>

        <details class="toggles" :open="enabledCount < tools.list.length">
            <summary>
                Tools available to the brain:
                <b :class="{ off: enabledCount < tools.list.length }">{{ enabledCount }}/{{ tools.list.length }}</b>
                <span v-if="tools.error" class="bad mono"> · {{ tools.error }}</span>
            </summary>
            <div class="row toggle-actions">
                <button class="shrink small" :disabled="!tools.list.length" @click="setAllEnabled(true)">All</button>
                <button class="shrink small" :disabled="!tools.list.length" @click="setAllEnabled(false)">None</button>
                <button class="shrink small" :disabled="tools.loading" @click="loadTools">Reload</button>
                <span class="muted small">Unchecked tools are not offered to the model; a call to one comes back as <span class="mono">tool_disabled</span>.</span>
            </div>
            <div class="toggle-grid">
                <label v-for="t in tools.list" :key="t.name" class="toggle" :title="t.description">
                    <input type="checkbox" :checked="isEnabled(t.name)" @change="setEnabled(t.name, ($event.target as HTMLInputElement).checked)" />
                    <span class="mono">{{ t.name }}</span>
                    <span class="effect" :class="t.effect">{{ t.effect }}</span>
                </label>
            </div>
        </details>

        <div class="chips">
            <button v-for="p in PROMPTS" :key="p" class="chip" :disabled="busy" @click="sendText(p)">{{ p }}</button>
        </div>

        <div ref="threadEl" class="thread">
            <p v-if="!items.length" class="muted">No messages in this session yet. Text goes straight to the brain; 🎤 goes through the app's STT first.</p>
            <div v-for="(item, i) in items" :key="i" class="msg" :class="item.role">
                <div class="bubble">
                    <span v-if="item.input === 'audio'" class="tag">🎤 audio</span>
                    {{ item.content }}
                </div>
                <div v-if="item.tools?.length" class="tools">
                    <details v-for="(t, j) in item.tools" :key="j" class="tool">
                        <summary>
                            <span class="mono">🔧 {{ t.name }}</span>
                            <span v-if="t.duration_ms != null" class="muted mono"> · {{ ms(t.duration_ms) }}</span>
                            <span v-if="(t.result as any)?.error" class="bad mono"> · {{ (t.result as any).error }}</span>
                        </summary>
                        <div class="mono small"><span class="muted">args</span> {{ JSON.stringify(t.arguments) }}</div>
                        <pre class="mono small">{{ JSON.stringify(t.result, null, 2) }}</pre>
                    </details>
                </div>
                <div v-if="item.metrics" class="meta mono muted small">
                    {{ ms(item.metrics.labMs) }} total
                    <template v-if="item.metrics.sttMs != null"> · stt {{ ms(item.metrics.sttMs) }}</template>
                    · brain {{ ms(item.metrics.brainMs) }} ({{ item.metrics.brainCalls }}×)
                    <template v-if="item.metrics.toolsMs"> · tools {{ ms(item.metrics.toolsMs) }}</template>
                    <template v-if="item.metrics.ttsMs != null"> · tts {{ ms(item.metrics.ttsMs) }}</template>
                </div>
                <audio v-if="item.audioUrl" :src="item.audioUrl" controls />
            </div>
            <div v-if="busy" class="msg assistant"><div class="bubble muted">…</div></div>
        </div>

        <div class="composer">
            <textarea v-model="draft" rows="2" placeholder="Escribe un mensaje… (Enter envía, Shift+Enter nueva línea)" :disabled="busy" @keydown="onKey" />
            <div class="actions">
                <button :class="{ recording }" :disabled="busy && !recording" :title="recording ? 'Stop and send' : 'Record a voice message'" @click="toggleMic">
                    {{ recording ? '■ Send' : '🎤' }}
                </button>
                <button class="primary" :disabled="busy || !draft.trim()" @click="sendText()">Send</button>
            </div>
        </div>
        <label><input v-model="speak" type="checkbox" /> speak replies (app <span class="mono">/tts</span>)</label>

        <MetricGrid v-if="tiles.length" :items="tiles" />
    </div>
</template>

<style scoped>
.head {
    align-items: center;
}

.small {
    font-size: 12px;
}

.toggles {
    border: 1px solid var(--line);
    border-radius: 8px;
    padding: 8px 12px;
}

.toggles summary b.off {
    color: var(--warn);
}

.toggle-actions {
    align-items: center;
    margin: 8px 0;
}

.toggle-actions button {
    padding: 3px 10px;
}

.toggle-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
    gap: 2px 12px;
}

.toggle {
    display: flex;
    align-items: center;
    gap: 6px;
    margin: 0;
    color: var(--text);
    cursor: pointer;
}

.effect {
    font-family: var(--mono);
    font-size: 10px;
    border-radius: 4px;
    padding: 0 5px;
    background: var(--panel-2);
    color: var(--muted);
}

.effect.internal {
    color: var(--tts);
}

.effect.external {
    color: var(--bad);
}

.chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.chip {
    font-size: 12px;
    padding: 4px 10px;
    border-radius: 999px;
}

.thread {
    height: 460px;
    overflow-y: auto;
    background: var(--panel-2);
    border: 1px solid var(--line);
    border-radius: 8px;
    padding: 12px;
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.msg {
    display: flex;
    flex-direction: column;
    gap: 4px;
    max-width: 85%;
}

.msg.user {
    align-self: flex-end;
    align-items: flex-end;
}

.msg.assistant,
.msg.error {
    align-self: flex-start;
}

.bubble {
    white-space: pre-wrap;
    padding: 8px 12px;
    border-radius: 10px;
    background: var(--panel);
    border: 1px solid var(--line);
}

.msg.user .bubble {
    background: color-mix(in srgb, var(--brain) 18%, var(--panel));
    border-color: color-mix(in srgb, var(--brain) 40%, var(--line));
}

.msg.error .bubble {
    color: var(--bad);
    border-color: color-mix(in srgb, var(--bad) 40%, var(--line));
    font-family: var(--mono);
    font-size: 12px;
}

.tag {
    font-size: 11px;
    color: var(--muted);
    margin-right: 6px;
}

.tools {
    display: flex;
    flex-direction: column;
    gap: 4px;
}

.tool {
    background: var(--panel);
    border: 1px dashed var(--line);
    border-radius: 6px;
    padding: 4px 8px;
}

.tool summary {
    color: var(--decision);
    font-size: 12px;
}

.tool pre {
    margin: 6px 0 0;
    max-height: 220px;
    overflow: auto;
}

.bad {
    color: var(--bad);
}

.composer {
    display: flex;
    gap: 8px;
    align-items: stretch;
}

.composer textarea {
    flex: 1;
    font-family: var(--sans);
    font-size: 14px;
}

.actions {
    display: flex;
    flex-direction: column;
    gap: 6px;
}
</style>
