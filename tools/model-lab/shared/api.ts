// Wire types between the lab UI and the lab server.
import type { BrainTimings, GpuSample, WavInfo } from './metrics.ts';

export type ServiceName = 'brain' | 'stt' | 'tts' | 'tts-python' | 'decision' | 'app';

export interface ServiceHealth {
    name: ServiceName;
    url: string;
    ok: boolean;
    status: string;
    latencyMs: number | null;
    model: string | null;
    detail?: unknown;
}

export interface ContainerUsage {
    service: string;
    state: string;
    cpuPct: number;
    memMiB: number;
    memLimitMiB: number;
}

export interface SystemSnapshot {
    at: number;
    gpus: GpuSample[];
    gpuError: string | null;
    containers: ContainerUsage[];
    containersError: string | null;
    brain: {
        requestsProcessing: number | null;
        promptTokensTotal: number | null;
        cachedPromptTokensTotal: number | null;
        predictedTokensTotal: number | null;
        /** llama-server's running averages across all requests. */
        avgPrefillTps: number | null;
        avgDecodeTps: number | null;
        nCtx: number | null;
    } | null;
}

export interface ChatMessage {
    role: 'system' | 'user' | 'assistant';
    content: string;
}

export interface BrainChatRequest {
    messages: ChatMessage[];
    thinking: boolean;
    temperature?: number;
    top_p?: number;
    top_k?: number;
    presence_penalty?: number;
    max_tokens?: number;
}

/** Streamed to the browser as SSE `data:` JSON lines. */
export type BrainEvent =
    | { type: 'reasoning'; text: string }
    | { type: 'content'; text: string }
    | { type: 'metrics'; metrics: BrainRunMetrics }
    | { type: 'error'; message: string };

export interface BrainRunMetrics {
    /** Request sent -> first token of any kind (reasoning or answer). */
    ttftMs: number | null;
    /** Request sent -> first answer token (after thinking). */
    ttfaMs: number | null;
    totalMs: number;
    reasoningChars: number;
    contentChars: number;
    usage: { promptTokens: number; completionTokens: number; totalTokens: number } | null;
    /** Decode rate measured by the lab from token arrival times. */
    clientTokensPerSecond: number | null;
    /** What llama-server reports for the same request. */
    server: BrainTimings | null;
    finishReason: string | null;
}

export interface SttRunMetrics {
    totalMs: number;
    audioSec: number;
    /** processing time / audio duration (lower is better, < 1 is faster than real time). */
    rtf: number | null;
    language: string | null;
}

export interface SttResponse {
    text: string;
    metrics: SttRunMetrics;
    raw: unknown;
}

export type TtsEngine = 'llama' | 'python';

export interface TtsRequest {
    engine: TtsEngine;
    input: string;
    lang?: string;
    voice?: string;
    stream?: boolean;
    speakerRefB64?: string;
    speakerRefText?: string;
}

export interface TtsRunMetrics {
    /** Request sent -> first audio byte. */
    ttfbMs: number | null;
    totalMs: number;
    audioSec: number;
    rtf: number | null;
    charsPerSecond: number | null;
    wav: WavInfo | null;
    serverSynthesisMs: number | null;
}

export interface TtsResponse {
    audioB64: string;
    mime: string;
    metrics: TtsRunMetrics;
}

export interface DecisionRequest {
    state: Record<string, unknown>;
    questions: Record<string, unknown>;
    model?: string;
}

export interface DecisionResponse {
    result: unknown;
    metrics: {
        totalMs: number;
        model: string | null;
        inputTokens: number | null;
    };
}

/** What running a tool can affect (the app's approval-gate classes). */
export type ToolEffect = 'read' | 'internal' | 'external';

export interface ToolSchemaProperty {
    type?: string;
    description?: string;
    enum?: unknown[];
    items?: { type?: string };
}

/** One tool as the app's GET /tools lists it. */
export interface ToolInfo {
    name: string;
    description: string;
    schema: { type?: string; properties?: Record<string, ToolSchemaProperty>; required?: string[] };
    effect: ToolEffect;
    /** Sample arguments to pre-fill the Tools form; null when the tool takes none or needs an id from an earlier result. */
    example?: Record<string, unknown> | null;
}

export interface ToolRunRequest {
    name: string;
    arguments: Record<string, unknown>;
}

/** The app's POST /tools/{name} answer (or its error body). */
export interface ToolRunResult {
    name?: string;
    arguments?: Record<string, unknown>;
    result?: unknown;
    effect?: ToolEffect;
    duration_ms?: number;
    error?: string;
    message?: string;
    validation?: string[];
}
