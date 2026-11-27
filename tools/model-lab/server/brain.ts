import type { IncomingMessage, ServerResponse } from 'node:http';
import type { BrainChatRequest, BrainEvent, BrainRunMetrics } from '../shared/api.ts';
import { clientTokensPerSecond, readLlamaTimings, splitSse } from '../shared/metrics.ts';
import { config } from './config.ts';
import { HttpError, readChunks, readJson, upstream } from './http.ts';

interface ChunkChoice {
    delta?: { content?: string | null; reasoning_content?: string | null };
    finish_reason?: string | null;
}

interface Chunk {
    choices?: ChunkChoice[];
    usage?: { prompt_tokens?: number; completion_tokens?: number; total_tokens?: number };
    timings?: unknown;
}

/** Stream a chat completion from llama-server and time it from the lab's side. */
export async function brainChat(req: IncomingMessage, res: ServerResponse): Promise<void> {
    const body = await readJson<BrainChatRequest>(req);

    if (!Array.isArray(body.messages) || body.messages.length === 0) {
        throw new HttpError(422, 'messages is required');
    }

    const abort = new AbortController();
    res.on('close', () => {
        if (!res.writableEnded) {
            abort.abort();
        }
    });

    const started = performance.now();
    const upstreamRes = await upstream('brain', `${config.services.brain}/v1/chat/completions`, {
        method: 'POST',
        headers: { 'content-type': 'application/json' },
        signal: abort.signal,
        body: JSON.stringify({
            messages: body.messages,
            stream: true,
            stream_options: { include_usage: true },
            chat_template_kwargs: { enable_thinking: body.thinking },
            temperature: body.temperature,
            top_p: body.top_p,
            top_k: body.top_k,
            presence_penalty: body.presence_penalty,
            max_tokens: body.max_tokens,
        }),
    });

    if (!upstreamRes.ok || !upstreamRes.body) {
        const text = await upstreamRes.text();
        throw new HttpError(502, `brain answered ${upstreamRes.status}: ${text.slice(0, 500)}`);
    }

    res.writeHead(200, {
        'content-type': 'text/event-stream; charset=utf-8',
        'cache-control': 'no-store',
        connection: 'keep-alive',
    });

    const send = (event: BrainEvent) => res.write(`data: ${JSON.stringify(event)}\n\n`);

    let firstTokenMs: number | null = null;
    let firstAnswerMs: number | null = null;
    let lastTokenMs: number | null = null;
    let tokenChunks = 0;
    let reasoningChars = 0;
    let contentChars = 0;
    let finishReason: string | null = null;
    let usage: BrainRunMetrics['usage'] = null;
    let timings: unknown = null;

    const decoder = new TextDecoder();
    let buffer = '';

    try {
        for await (const part of readChunks(upstreamRes.body)) {
            buffer += decoder.decode(part, { stream: true });
            const { events, rest } = splitSse(buffer);
            buffer = rest;

            for (const data of events) {
                if (data === '[DONE]') {
                    continue;
                }

                const chunk = JSON.parse(data) as Chunk;
                const now = performance.now() - started;
                const choice = chunk.choices?.[0];
                const reasoning = choice?.delta?.reasoning_content ?? '';
                const content = choice?.delta?.content ?? '';

                if (reasoning !== '' || content !== '') {
                    tokenChunks++;
                    firstTokenMs ??= now;
                    lastTokenMs = now;
                }

                if (reasoning !== '') {
                    reasoningChars += reasoning.length;
                    send({ type: 'reasoning', text: reasoning });
                }

                if (content !== '') {
                    firstAnswerMs ??= now;
                    contentChars += content.length;
                    send({ type: 'content', text: content });
                }

                if (choice?.finish_reason) {
                    finishReason = choice.finish_reason;
                }

                if (chunk.usage) {
                    usage = {
                        promptTokens: chunk.usage.prompt_tokens ?? 0,
                        completionTokens: chunk.usage.completion_tokens ?? 0,
                        totalTokens: chunk.usage.total_tokens ?? 0,
                    };
                }

                if (chunk.timings) {
                    timings = chunk.timings;
                }
            }
        }
    } catch (error) {
        if (abort.signal.aborted) {
            return;
        }

        send({ type: 'error', message: error instanceof Error ? error.message : String(error) });
    }

    const totalMs = performance.now() - started;
    const completionTokens = usage?.completionTokens ?? tokenChunks;

    send({
        type: 'metrics',
        metrics: {
            ttftMs: firstTokenMs,
            ttfaMs: firstAnswerMs,
            totalMs,
            reasoningChars,
            contentChars,
            usage,
            clientTokensPerSecond: clientTokensPerSecond(completionTokens, firstTokenMs, lastTokenMs ?? totalMs),
            server: readLlamaTimings(timings),
            finishReason,
        },
    });
    res.end();
}
