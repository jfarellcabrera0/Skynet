// @vitest-environment happy-dom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import App from './App.vue';

const health = {
    services: [
        { name: 'brain', url: 'http://brain:8080', ok: true, status: 'ok', latencyMs: 12, model: 'qwen3.5-27b' },
        { name: 'stt', url: 'http://stt:8080', ok: true, status: 'ok', latencyMs: 9, model: 'ggml-large-v3-q5_0.bin' },
        { name: 'tts', url: 'http://tts:8080', ok: true, status: 'ok', latencyMs: 8, model: 'tts' },
        { name: 'tts-python', url: 'http://tts-python:8080', ok: false, status: 'down', latencyMs: null, model: null },
        { name: 'decision', url: 'http://decision:8000', ok: false, status: 'down', latencyMs: null, model: null },
    ],
};

const system = {
    at: 0,
    gpus: [{ name: 'RTX', utilizationPct: 40, memoryUsedMiB: 9000, memoryTotalMiB: 16000, temperatureC: 50, powerW: 90 }],
    gpuError: null,
    containers: [{ service: 'brain', state: 'running', cpuPct: 120, memMiB: 15000, memLimitMiB: 32000 }],
    containersError: null,
    brain: { requestsProcessing: 0, promptTokensTotal: 10, cachedPromptTokensTotal: 2, predictedTokensTotal: 30, avgPrefillTps: 50, avgDecodeTps: 6.5, nCtx: 32768 },
};

const sse = (events: object[]) =>
    new Response(new Blob([events.map((e) => `data: ${JSON.stringify(e)}\n\n`).join('')]).stream(), { headers: { 'content-type': 'text/event-stream' } });

beforeEach(() => {
    vi.stubGlobal(
        'fetch',
        vi.fn(async (input: string) => {
            if (input === '/api/health') {
                return new Response(JSON.stringify(health));
            }

            if (input === '/api/system') {
                return new Response(JSON.stringify(system));
            }

            if (input === '/api/brain/chat') {
                return sse([
                    { type: 'reasoning', text: 'pensando' },
                    { type: 'content', text: 'Hola' },
                    {
                        type: 'metrics',
                        metrics: {
                            ttftMs: 640,
                            ttfaMs: 900,
                            totalMs: 2000,
                            reasoningChars: 8,
                            contentChars: 4,
                            usage: { promptTokens: 20, completionTokens: 9, totalTokens: 29 },
                            clientTokensPerSecond: 7.1,
                            server: { promptTokens: 20, promptMs: 400, promptPerSecond: 50, predictedTokens: 9, predictedMs: 1300, predictedPerSecond: 6.9, cachedTokens: 0 },
                            finishReason: 'stop',
                        },
                    },
                ]);
            }

            if (input.startsWith('/api/app/history')) {
                return new Response(JSON.stringify({ session_id: 's', history: [] }));
            }

            if (input === '/api/app/chat') {
                return new Response(
                    JSON.stringify({
                        labMs: 812,
                        data: {
                            reply: 'Son las diez.',
                            input: 'text',
                            transcript: null,
                            tool_calls: [{ name: 'get_current_time', arguments: {}, result: { time: '10:00' }, duration_ms: 3.2 }],
                            timings: { stt_ms: null, total_ms: 790 },
                            metrics: { brain_calls: 2, brain_ms: 760, tools_ms: 3.2 },
                        },
                    }),
                );
            }

            return new Response(JSON.stringify({ error: 'unexpected' }), { status: 404 });
        }),
    );
});

afterEach(() => {
    vi.unstubAllGlobals();
    localStorage.clear();
});

describe('App', () => {
    it('shows service health and system stats', async () => {
        const wrapper = mount(App);
        await flushPromises();

        expect(wrapper.text()).toContain('brain');
        expect(wrapper.findAll('.chip.ok')).toHaveLength(3);
        expect(wrapper.text()).not.toContain('tts-python'); // hidden while it is not running
        expect(wrapper.text()).toContain('RTX');
        expect(wrapper.text()).toContain('6.5');
        wrapper.unmount();
    });

    it('streams a brain run and records its metrics', async () => {
        const wrapper = mount(App);
        await flushPromises();

        await wrapper.findAll('nav button').find((b) => b.text() === 'brain')!.trigger('click');
        const run = wrapper.findAll('button').find((b) => b.text() === 'Run');
        await run!.trigger('click');
        await flushPromises();
        await new Promise((r) => setTimeout(r, 20));
        await flushPromises();

        expect(wrapper.text()).toContain('Hola');
        expect(wrapper.text()).toContain('pensando');
        expect(wrapper.text()).toContain('640 ms');
        expect(wrapper.text()).toContain('6.9');
        expect(wrapper.find('.kind.brain').exists()).toBe(true);
        wrapper.unmount();
    });

    it('renders every tab', async () => {
        const wrapper = mount(App);
        await flushPromises();

        for (const tab of ['brain', 'stt', 'tts', 'decision', 'pipeline', 'chat']) {
            await wrapper.findAll('nav button').find((b) => b.text() === tab)!.trigger('click');
            expect(wrapper.find('.card h2').exists()).toBe(true);
        }

        expect(wrapper.text()).toContain('Skynet app');
        wrapper.unmount();
    });

    it('sends a chat turn to the app and shows the reply, tool calls and timings', async () => {
        const wrapper = mount(App);
        await flushPromises();

        await wrapper.find('.composer textarea').setValue('¿Qué hora es?');
        await wrapper.findAll('button').find((b) => b.text() === 'Send')!.trigger('click');
        await flushPromises();
        await new Promise((r) => setTimeout(r, 20));
        await flushPromises();

        const sent = (fetch as unknown as { mock: { calls: [string, RequestInit][] } }).mock.calls.find(([url]) => url === '/api/app/chat');
        expect(JSON.parse(sent![1].body as string)).toMatchObject({ message: '¿Qué hora es?' });
        expect(wrapper.text()).toContain('Son las diez.');
        expect(wrapper.text()).toContain('get_current_time');
        expect(wrapper.text()).toContain('812 ms');
        expect(wrapper.find('.kind.chat').exists()).toBe(true);
        wrapper.unmount();
    });
});
