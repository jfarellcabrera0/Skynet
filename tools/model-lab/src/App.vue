<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import type { ServiceHealth, ServiceName } from '../shared/api.ts';
import BrainPanel from './components/BrainPanel.vue';
import ChatPanel from './components/ChatPanel.vue';
import DecisionPanel from './components/DecisionPanel.vue';
import HistoryTable from './components/HistoryTable.vue';
import PipelinePanel from './components/PipelinePanel.vue';
import SttPanel from './components/SttPanel.vue';
import SystemPanel from './components/SystemPanel.vue';
import ToolsPanel from './components/ToolsPanel.vue';
import TtsPanel from './components/TtsPanel.vue';
import { api } from './lib/api.ts';
import { ms } from './lib/format.ts';

const TABS = ['chat', 'tools', 'brain', 'stt', 'tts', 'decision', 'pipeline'] as const;
type Tab = (typeof TABS)[number];

const readTab = (): Tab => {
    const hash = location.hash.slice(1) as Tab;

    return TABS.includes(hash) ? hash : 'chat';
};

const tab = ref<Tab>(readTab());
const services = ref<ServiceHealth[]>([]);
const healthError = ref<string | null>(null);
let timer: ReturnType<typeof setInterval> | null = null;

function select(t: Tab) {
    tab.value = t;
    location.hash = t;
}

async function refreshHealth() {
    try {
        services.value = (await api.health()).services;
        healthError.value = null;
    } catch (e) {
        healthError.value = e instanceof Error ? e.message : String(e);
    }
}

const byName = computed(() => Object.fromEntries(services.value.map((s) => [s.name, s])) as Partial<Record<ServiceName, ServiceHealth>>);
const model = (name: ServiceName) => byName.value[name]?.model ?? null;

onMounted(() => {
    void refreshHealth();
    timer = setInterval(refreshHealth, 10_000);
});
onBeforeUnmount(() => timer && clearInterval(timer));
</script>

<template>
    <header>
        <div class="brand"><span class="dot" />Skynet <span class="muted">model lab</span></div>
        <div class="health">
            <span
                v-for="s in services.filter((s) => s.name !== 'tts-python' || s.ok)"
                :key="s.name"
                class="chip"
                :class="s.ok ? 'ok' : 'bad'"
                :title="`${s.url} · ${s.status}${s.model ? ` · ${s.model}` : ''}`"
            >
                {{ s.name }} <span class="mono">{{ s.ok ? ms(s.latencyMs) : s.status }}</span>
            </span>
            <span v-if="healthError" class="chip bad">lab server: {{ healthError }}</span>
        </div>
    </header>

    <main>
        <section class="left">
            <nav>
                <button v-for="t in TABS" :key="t" :class="{ active: tab === t }" @click="select(t)">{{ t }}</button>
            </nav>
            <KeepAlive>
                <ChatPanel v-if="tab === 'chat'" :online="!!byName.app?.ok" :url="byName.app?.url ?? null" />
                <ToolsPanel v-else-if="tab === 'tools'" :online="!!byName.app?.ok" />
                <BrainPanel v-else-if="tab === 'brain'" :model="model('brain')" />
                <SttPanel v-else-if="tab === 'stt'" :model="model('stt')" />
                <TtsPanel
                    v-else-if="tab === 'tts'"
                    :models="{ llama: model('tts'), python: model('tts-python') }"
                    :available="{ llama: !!byName.tts?.ok, python: !!byName['tts-python']?.ok }"
                />
                <DecisionPanel v-else-if="tab === 'decision'" :model="model('decision')" />
                <PipelinePanel v-else />
            </KeepAlive>
            <HistoryTable />
        </section>
        <aside>
            <SystemPanel />
        </aside>
    </main>
</template>

<style scoped>
header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    padding: 14px 24px;
    border-bottom: 1px solid var(--line);
}

.brand {
    font-weight: 700;
    font-size: 16px;
    display: flex;
    align-items: center;
    gap: 8px;
}

.dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    background: var(--accent);
    box-shadow: 0 0 12px var(--accent);
}

.health {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
}

.chip {
    font-size: 12px;
    padding: 3px 10px;
    border-radius: 999px;
    border: 1px solid var(--line);
    background: var(--panel);
}

.chip.ok {
    border-color: color-mix(in srgb, var(--ok) 50%, var(--line));
}

.chip.ok::before,
.chip.bad::before {
    content: '●';
    margin-right: 5px;
}

.chip.ok::before {
    color: var(--ok);
}

.chip.bad::before {
    color: var(--bad);
}

main {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 320px;
    gap: 16px;
    padding: 16px 24px 40px;
    max-width: 1500px;
    margin: 0 auto;
}

.left > * + * {
    margin-top: 16px;
}

nav {
    display: flex;
    gap: 4px;
    flex-wrap: wrap;
}

nav button {
    text-transform: capitalize;
    background: none;
    border-color: transparent;
}

nav button.active {
    background: var(--panel);
    border-color: var(--line);
    color: var(--accent);
}

aside {
    position: sticky;
    top: 16px;
    align-self: start;
}

@media (max-width: 960px) {
    main {
        grid-template-columns: 1fr;
        padding: 16px;
    }

    aside {
        position: static;
    }
}
</style>
