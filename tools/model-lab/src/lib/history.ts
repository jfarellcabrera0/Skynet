import { reactive, watch } from 'vue';

export type RunKind = 'chat' | 'tools' | 'brain' | 'stt' | 'tts' | 'decision' | 'pipeline';

export interface Run {
    id: string;
    at: number;
    kind: RunKind;
    model: string | null;
    label: string;
    /** Headline numbers, already formatted for the table (ms, tok/s, RTF...). */
    metrics: Record<string, number | null>;
    ok: boolean;
    error?: string;
}

const KEY = 'skynet-model-lab:runs';
const MAX_RUNS = 300;

function load(): Run[] {
    try {
        const raw = localStorage.getItem(KEY);

        return raw ? (JSON.parse(raw) as Run[]) : [];
    } catch {
        return [];
    }
}

export const history = reactive({ runs: load() });

watch(
    () => history.runs,
    (runs) => {
        try {
            localStorage.setItem(KEY, JSON.stringify(runs.slice(0, MAX_RUNS)));
        } catch {
            // storage full or blocked: history stays in memory only
        }
    },
    { deep: true },
);

export function recordRun(run: Omit<Run, 'id' | 'at'>): void {
    history.runs.unshift({ ...run, id: crypto.randomUUID(), at: Date.now() });
    history.runs.splice(MAX_RUNS);
}

export function clearRuns(): void {
    history.runs.splice(0);
}

export function exportRuns(): void {
    const blob = new Blob([JSON.stringify(history.runs, null, 2)], { type: 'application/json' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `model-lab-runs-${new Date().toISOString().slice(0, 19).replace(/[:T]/g, '-')}.json`;
    a.click();
    URL.revokeObjectURL(a.href);
}
