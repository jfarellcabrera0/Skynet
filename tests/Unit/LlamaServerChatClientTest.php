<?php

use App\Services\Brain\BrainConnectionException;
use App\Services\Brain\LlamaServerChatClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'brain.llama.base_url' => 'http://brain.test/brain',
        'brain.llama.model' => 'qwen3.5-27b',
        'brain.llama.thinking' => false,
    ]);
});

function llamaReply(array $message): array
{
    return ['choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant'] + $message]]];
}

it('posts an OpenAI chat request with thinking disabled and parses a text reply', function () {
    Http::fake(['http://brain.test/brain/v1/chat/completions' => Http::response(llamaReply(['content' => 'Hola']))]);

    $result = app(LlamaServerChatClient::class)->chat([['role' => 'user', 'content' => 'hola']]);

    expect($result)->toBe(['content' => 'Hola', 'tool_calls' => []]);

    Http::assertSent(function (Request $request) {
        return $request->url() === 'http://brain.test/brain/v1/chat/completions'
            && $request['stream'] === false
            && $request['chat_template_kwargs'] === ['enable_thinking' => false]
            && ! isset($request['tools']);
    });
});

it('decodes JSON-string tool call arguments', function () {
    Http::fake(['*/v1/chat/completions' => Http::response(llamaReply([
        'content' => null,
        'tool_calls' => [[
            'id' => 'abc',
            'type' => 'function',
            'function' => ['name' => 'listar_eventos_calendario', 'arguments' => '{"desde":"2026-11-28","hasta":"2026-11-29"}'],
        ]],
    ]))]);

    $result = app(LlamaServerChatClient::class)->chat(
        [['role' => 'user', 'content' => '¿qué tengo mañana?']],
        [['type' => 'function', 'function' => ['name' => 'listar_eventos_calendario', 'parameters' => (object) []]]],
    );

    expect($result['content'])->toBe('')
        ->and($result['tool_calls'])->toBe([[
            'name' => 'listar_eventos_calendario',
            'arguments' => ['desde' => '2026-11-28', 'hasta' => '2026-11-29'],
        ]]);

    Http::assertSent(fn (Request $request) => $request['tools'][0]['function']['name'] === 'listar_eventos_calendario');
});

it('translates orchestrator tool turns to OpenAI ids and string arguments', function () {
    $messages = LlamaServerChatClient::toOpenAiMessages([
        ['role' => 'system', 'content' => 'sys'],
        ['role' => 'user', 'content' => 'q'],
        ['role' => 'assistant', 'content' => '', 'tool_calls' => [
            ['function' => ['name' => 'a', 'arguments' => (object) ['x' => 1]]],
            ['function' => ['name' => 'b', 'arguments' => (object) []]],
        ]],
        ['role' => 'tool', 'content' => '{"r":1}', 'tool_name' => 'a'],
        ['role' => 'tool', 'content' => '{"r":2}', 'tool_name' => 'b'],
    ]);

    expect($messages[2]['tool_calls'][0])->toBe(['id' => 'call_2_0', 'type' => 'function', 'function' => ['name' => 'a', 'arguments' => '{"x":1}']])
        ->and($messages[2]['tool_calls'][1]['function']['arguments'])->toBe('{}')
        ->and($messages[3])->toBe(['role' => 'tool', 'tool_call_id' => 'call_2_0', 'content' => '{"r":1}'])
        ->and($messages[4]['tool_call_id'])->toBe('call_2_1')
        ->and($messages[0])->toBe(['role' => 'system', 'content' => 'sys']);
});

it('throws a typed exception when the brain is unreachable', function () {
    config(['brain.llama.base_url' => 'http://127.0.0.1:59998/brain']);

    app(LlamaServerChatClient::class)->chat([['role' => 'user', 'content' => 'hi']]);
})->throws(BrainConnectionException::class, 'not reachable');

it('throws a typed exception on a rejected request', function () {
    Http::fake(['*/v1/chat/completions' => Http::response(['error' => ['message' => 'the request exceeds the available context size']], 400)]);

    app(LlamaServerChatClient::class)->chat([['role' => 'user', 'content' => 'hi']]);
})->throws(BrainConnectionException::class, 'context size');
