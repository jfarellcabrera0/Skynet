<?php

use App\Models\Message;
use App\Models\User;
use App\Routing\DecisionEngine;
use App\Routing\DecisionEngineException;
use App\Routing\HttpLayaDecisionEngine;
use App\Services\ChatOrchestrator;
use App\Services\Ollama\EmbeddingProvider;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeDecisionEngine as Laya;
use Tests\Support\FakeEmbeddingProvider;

/**
 * The orchestrator with routing on: only the routed tools reach the brain,
 * the route is reported and persisted, and the next turn sees it.
 */
beforeEach(function () {
    $this->app->bind(EmbeddingProvider::class, FakeEmbeddingProvider::class);
    config(['ollama.base_url' => 'http://ollama.test', 'routing.enabled' => true]);
    User::create(['name' => 'Tester', 'email' => 'tester@example.com']);
});

/** @return list<string> tool names sent to the brain in a request */
function sentToolNames($request): array
{
    return array_column(array_column(json_decode($request->body(), true)['tools'] ?? [], 'function'), 'name');
}

it('sends only the routed tools to the brain and reports the route', function () {
    app()->instance(DecisionEngine::class, new Laya(['dominio' => Laya::choice('memoria')]));
    Http::fake(['*/api/chat' => Http::response(['message' => ['role' => 'assistant', 'content' => 'Vale.']])]);

    $result = app(ChatOrchestrator::class)->handle('Recuerda que no como carne', 'routed');

    Http::assertSent(fn ($request) => sentToolNames($request) === ['recordar_preferencia', 'planificar_flujo', 'mas_herramientas']);
    expect($result->metrics['route']['leaves'])->toBe(['memoria'])
        ->and($result->metrics['route']['reason'])->toBe('routed')
        ->and(Message::query()->where('role', 'assistant')->sole()->route)->toBe(['memoria']);
});

it('gives every tool after the brain asks for more', function () {
    app()->instance(DecisionEngine::class, new Laya(['dominio' => Laya::choice('memoria')]));
    Http::fake(['*/api/chat' => Http::sequence([
        ['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['function' => ['name' => 'mas_herramientas', 'arguments' => (object) []]]]]],
        ['message' => ['role' => 'assistant', 'content' => '¿A qué hora?']],
    ])]);

    $result = app(ChatOrchestrator::class)->handle('Apunta cena el viernes', 'escalate');

    $requests = Http::recorded()->map(fn ($pair) => sentToolNames($pair[0]))->all();
    expect($requests[0])->toBe(['recordar_preferencia', 'planificar_flujo', 'mas_herramientas'])
        ->and($requests[1])->toContain('crear_evento', 'buscar_web', 'recordar_preferencia')
        ->and($requests[1])->not->toContain('mas_herramientas')
        ->and($result->toolCalls)->toBe([])
        ->and($result->metrics['route']['escalated'])->toBeTrue();
});

it('offers no escape hatch when the route already widened', function () {
    app()->instance(DecisionEngine::class, Laya::down());
    Http::fake(['*/api/chat' => Http::response(['message' => ['role' => 'assistant', 'content' => 'Vale.']])]);

    app(ChatOrchestrator::class)->handle('Hola', 'wide');

    Http::assertSent(fn ($request) => ! in_array('mas_herramientas', sentToolNames($request), true)
        && in_array('crear_evento', sentToolNames($request), true));
});

it('feeds the previous turn and its route into the next routing call', function () {
    $laya = new Laya(['dominio' => Laya::choice('memoria')]);
    app()->instance(DecisionEngine::class, $laya);
    Http::fake(['*/api/chat' => Http::response(['message' => ['role' => 'assistant', 'content' => '¿Qué quieres que recuerde?']])]);

    app(ChatOrchestrator::class)->handle('Recuerda una cosa', 'follow');
    app(ChatOrchestrator::class)->handle('Que no como carne', 'follow');

    expect($laya->calls)->toHaveCount(2)
        ->and($laya->calls[0]['questions'])->not->toHaveKey('continua_tema')
        ->and($laya->calls[1]['questions'])->toHaveKey('continua_tema')
        ->and($laya->calls[1]['state']['turno_anterior'])->toBe("Usuario: Recuerda una cosa\nAsistente: ¿Qué quieres que recuerde?");
});

it('lets explicit lab tool toggles bypass routing', function () {
    $laya = new Laya;
    app()->instance(DecisionEngine::class, $laya);
    Http::fake(['*/api/chat' => Http::response(['message' => ['role' => 'assistant', 'content' => 'Hola.']])]);

    $result = app(ChatOrchestrator::class)->handle('Hola', 'lab', ['buscar_web']);

    Http::assertSent(fn ($request) => sentToolNames($request) === ['buscar_web']);
    expect($laya->calls)->toBe([])
        ->and($result->metrics['route']['reason'])->toBe('manual');
});

it('binds the decision seam to the Laya http adapter', function () {
    expect(app(DecisionEngine::class))->toBeInstanceOf(HttpLayaDecisionEngine::class);
});

it('reads Laya answers over http and turns failures into exceptions', function () {
    config(['routing.decision.base_url' => 'http://laya.test/decision']);
    Http::fake([
        'laya.test/decision/v1/systemone' => Http::sequence()
            ->push(['answers' => ['dominio' => ['choice' => 'agenda']]])
            ->push('boom', 500),
    ]);
    $engine = new HttpLayaDecisionEngine;

    expect($engine->decide(['mensaje' => 'x'], ['dominio' => ['type' => 'choice']]))->toBe(['dominio' => ['choice' => 'agenda']])
        ->and(fn () => $engine->decide(['mensaje' => 'x'], []))->toThrow(DecisionEngineException::class);

    Http::assertSent(fn ($request) => $request['state'] === ['mensaje' => 'x'] && isset($request['questions']));
});
