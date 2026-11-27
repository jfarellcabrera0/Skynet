<?php

use App\Models\User;
use App\Services\Brain\ChatModel;
use App\Services\Brain\LlamaServerChatClient;
use App\Services\Ollama\EmbeddingProvider;
use App\Services\Ollama\OllamaClient;
use App\Services\Ollama\OllamaConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * The brain seam resolves from `brain.driver`, and a full /chat turn works
 * against llama-server's OpenAI format, tool loop included.
 */
it('binds ChatModel to llama-server by default and to Ollama on request', function () {
    config(['brain.driver' => 'llama']);
    expect(app(ChatModel::class))->toBeInstanceOf(LlamaServerChatClient::class);

    config(['brain.driver' => 'ollama']);
    expect(app(ChatModel::class))->toBeInstanceOf(OllamaClient::class);
});

it('runs a tool-calling /chat turn through llama-server', function () {
    config(['brain.driver' => 'llama', 'brain.llama.base_url' => 'http://brain.test/brain']);
    User::create(['name' => 'Tester', 'email' => 'tester@example.com']);
    app()->bind(EmbeddingProvider::class, fn () => new class implements EmbeddingProvider
    {
        public function embed(string $text): array
        {
            throw new OllamaConnectionException('Ollama is not running');
        }
    });

    Http::fake(['http://brain.test/brain/v1/chat/completions' => Http::sequence()
        ->push(['choices' => [['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [[
            'id' => 'call_x', 'type' => 'function',
            'function' => ['name' => 'get_current_time', 'arguments' => '{}'],
        ]]]]]])
        ->push(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Son las diez.']]]]),
    ]);

    $this->postJson('/chat', ['message' => '¿Qué hora es?'])
        ->assertOk()
        ->assertJsonPath('reply', 'Son las diez.')
        ->assertJsonPath('tool_calls.0.name', 'get_current_time');

    $second = Http::recorded()[1][0];
    $sent = $second['messages'];
    $tool = end($sent);

    expect($tool['role'])->toBe('tool')
        ->and($tool['tool_call_id'])->toBe($sent[count($sent) - 2]['tool_calls'][0]['id']);

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/chat/completions'));
});

it('maps an unreachable llama-server brain to a 502', function () {
    config(['brain.driver' => 'llama', 'brain.llama.base_url' => 'http://127.0.0.1:59998/brain']);
    app()->bind(EmbeddingProvider::class, fn () => new class implements EmbeddingProvider
    {
        public function embed(string $text): array
        {
            return [0.0];
        }
    });

    $this->postJson('/chat', ['message' => 'hola'])
        ->assertStatus(502)
        ->assertJsonPath('error', 'brain_unreachable');
});
