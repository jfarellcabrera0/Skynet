import { reactive } from 'vue';
import type { ToolInfo, ToolSchemaProperty } from '../../shared/api.ts';

// The app's tools, loaded once and shared by the Tools tab and the Chat
// tab's toggles. Plus the pure helpers that turn a tool's JSON schema into
// form fields and form values back into arguments.

export const tools = reactive({
    list: [] as ToolInfo[],
    loading: false,
    error: null as string | null,
});

export async function loadTools(): Promise<void> {
    tools.loading = true;

    try {
        const res = await fetch('/api/app/tools');
        const body = (await res.json().catch(() => ({}))) as { tools?: ToolInfo[]; error?: string; message?: string };

        if (!res.ok || !Array.isArray(body.tools)) {
            throw new Error(body.message ?? body.error ?? `HTTP ${res.status}`);
        }

        tools.list = body.tools;
        tools.error = null;
    } catch (e) {
        tools.error = e instanceof Error ? e.message : String(e);
    } finally {
        tools.loading = false;
    }
}

// --- Chat toggles -----------------------------------------------------------
// Stored as the *disabled* names, so a tool added to the app later starts on.

const DISABLED_KEY = 'skynet-model-lab:chat-disabled-tools';

function loadDisabled(): string[] {
    try {
        const raw = localStorage.getItem(DISABLED_KEY);
        const parsed: unknown = raw ? JSON.parse(raw) : [];

        return Array.isArray(parsed) ? parsed.filter((n): n is string => typeof n === 'string') : [];
    } catch {
        return [];
    }
}

export const chatTools = reactive({ disabled: loadDisabled() });

function saveDisabled(): void {
    try {
        localStorage.setItem(DISABLED_KEY, JSON.stringify(chatTools.disabled));
    } catch {
        // per-tab only
    }
}

export function isEnabled(name: string): boolean {
    return !chatTools.disabled.includes(name);
}

export function setEnabled(name: string, on: boolean): void {
    chatTools.disabled = on ? chatTools.disabled.filter((n) => n !== name) : [...new Set([...chatTools.disabled, name])];
    saveDisabled();
}

export function setAllEnabled(on: boolean): void {
    chatTools.disabled = on ? [] : tools.list.map((t) => t.name);
    saveDisabled();
}

/**
 * The allow-list to send with a chat turn: undefined while every known tool
 * is on (the app then behaves exactly as in production), else the enabled names.
 */
export function enabledToolsForChat(): string[] | undefined {
    const known = tools.list.map((t) => t.name);

    if (!known.length || known.every(isEnabled)) {
        return undefined;
    }

    return known.filter(isEnabled);
}

// --- Schema -> form ---------------------------------------------------------

export type FieldKind = 'string' | 'number' | 'integer' | 'boolean' | 'enum' | 'json';

export interface Field {
    name: string;
    kind: FieldKind;
    /** The schema type as written (array, object, string...). */
    type: string;
    required: boolean;
    description: string;
    options: string[];
    /** A string that is likely long or multi-line (a note body…): edit it in a textarea. */
    multiline: boolean;
}

export function fieldsFromSchema(schema: ToolInfo['schema']): Field[] {
    const required = new Set(schema.required ?? []);

    return Object.entries(schema.properties ?? {}).map(([name, prop]: [string, ToolSchemaProperty]) => {
        const type = prop.type ?? 'string';
        let kind: FieldKind = 'json';

        if (Array.isArray(prop.enum) && prop.enum.length) {
            kind = 'enum';
        } else if (type === 'string' || type === 'number' || type === 'integer' || type === 'boolean') {
            kind = type;
        }

        return {
            name,
            kind,
            type: prop.items?.type ? `${type}<${prop.items.type}>` : type,
            required: required.has(name),
            description: prop.description ?? '',
            options: kind === 'enum' ? prop.enum!.map(String) : [],
            multiline: kind === 'string' && /markdown|body|cuerpo|contenido/i.test(`${name} ${prop.description ?? ''}`),
        };
    });
}

/**
 * Form values (all strings) -> tool arguments. Blank fields are left out, so
 * the tool's own defaults apply. Values that cannot be parsed are reported
 * per field instead of being sent.
 */
export function argsFromValues(fields: Field[], values: Record<string, string>): { args: Record<string, unknown>; errors: Record<string, string> } {
    const args: Record<string, unknown> = {};
    const errors: Record<string, string> = {};

    for (const field of fields) {
        const raw = (values[field.name] ?? '').trim();

        if (raw === '') {
            continue;
        }

        switch (field.kind) {
            case 'string':
            case 'enum':
                args[field.name] = values[field.name];
                break;
            case 'boolean':
                args[field.name] = raw === 'true';
                break;
            case 'number':
            case 'integer': {
                const n = Number(raw);

                if (!Number.isFinite(n) || (field.kind === 'integer' && !Number.isInteger(n))) {
                    errors[field.name] = `not a valid ${field.kind}`;
                } else {
                    args[field.name] = n;
                }

                break;
            }
            default:
                try {
                    args[field.name] = JSON.parse(raw);
                } catch {
                    errors[field.name] = 'not valid JSON';
                }
        }
    }

    return { args, errors };
}

/** Tool arguments -> form values (to fill the form from raw JSON or a past run). */
export function valuesFromArgs(fields: Field[], args: Record<string, unknown>): Record<string, string> {
    const values: Record<string, string> = {};

    for (const field of fields) {
        const v = args[field.name];

        if (v === undefined || v === null) {
            values[field.name] = '';
        } else if (field.kind === 'json') {
            values[field.name] = JSON.stringify(v);
        } else {
            values[field.name] = String(v);
        }
    }

    return values;
}
