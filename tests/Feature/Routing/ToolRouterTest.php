<?php

use App\Models\PendingAction;
use App\Models\User;
use App\Models\WorkflowPlan;
use App\Routing\DecisionEngine;
use App\Routing\RouteResult;
use App\Routing\RoutingContext;
use App\Routing\ToolRouter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeDecisionEngine as Laya;

/**
 * ToolRouter against a scripted Laya and the shipped tree and tools.
 */
beforeEach(function () {
    config(['routing.enabled' => true, 'ollama.base_url' => 'http://ollama.test']);
});

function routeWith(Laya $laya, string $message, ?RoutingContext $context = null): RouteResult
{
    app()->instance(DecisionEngine::class, $laya);

    return app(ToolRouter::class)->route($message, $context ?? new RoutingContext);
}

it('routes a single-leaf domain in one call', function () {
    $laya = new Laya(['dominio' => Laya::choice('memoria'), 'varias_cosas' => Laya::noul(0.05)]);

    $route = routeWith($laya, 'Recuerda que no como carne');

    expect($route->reason)->toBe('routed')
        ->and($route->leaves)->toBe(['memoria'])
        ->and($route->tools)->toBe(['recordar_preferencia', 'planificar_flujo'])
        ->and($route->decisionCalls)->toBe(1);
});

it('asks the domain and the multi-request flag in the first call', function () {
    $laya = new Laya(['dominio' => Laya::choice('memoria')]);

    routeWith($laya, 'Recuerda que no como carne');

    expect(array_keys($laya->calls[0]['questions']))->toBe(['dominio', 'varias_cosas'])
        ->and($laya->calls[0]['questions']['dominio']['criteria'])->toHaveKeys(['agenda', 'correo', 'ninguna'])
        ->and($laya->calls[0]['questions']['dominio']['criteria'])->not->toHaveKey('dev')
        ->and($laya->calls[0]['state'])->toBe(['mensaje' => 'Recuerda que no como carne']);
});

it('asks a second question among the leaves of the domain', function () {
    $laya = new Laya(['dominio' => Laya::choice('agenda'), 'hoja' => Laya::choice('crear')]);

    $route = routeWith($laya, 'Apunta cena con Ana el viernes a las 21');

    expect($laya->calls)->toHaveCount(2)
        ->and($route->decisionCalls)->toBe(2)
        ->and($laya->calls[1]['questions']['hoja']['criteria'])->toBe(config('routing.domains.agenda.leaves'))
        ->and($route->leaves)->toBe(['agenda.crear'])
        ->and($route->tools)->toBe(['listar_eventos_calendario', 'crear_evento', 'planificar_flujo']);
});

it('offers the candidate leaves when the second question is unsure', function () {
    $laya = new Laya(['dominio' => Laya::choice('correo'), 'hoja' => Laya::choice('leer', 0.5)]);

    $route = routeWith($laya, 'Lo de Amazon');

    expect($route->leaves)->toBe(['correo.leer', 'correo.pedidos'])
        ->and($route->tools)->toBe(['buscar_correos', 'leer_correo', 'extraer_tracking_amazon', 'planificar_flujo']);
});

it('offers every routable tool when the domain is unsure', function () {
    $laya = new Laya(['dominio' => Laya::choice('agenda', 0.5)]);

    $route = routeWith($laya, 'mmm');

    expect($route->reason)->toBe('fallback_uncertain')
        ->and($route->tools)->toContain('crear_evento', 'buscar_web', 'recordar_preferencia')
        ->and($route->tools)->not->toContain('calculate_sum', 'confirmar_accion');
});

it('offers no tools for plain chat', function () {
    $route = routeWith(new Laya(['dominio' => Laya::choice('ninguna')]), 'Hola, ¿qué tal?');

    expect($route->reason)->toBe('none')
        ->and($route->tools)->toBe([]);
});

it('falls back to every tool when Laya is down', function () {
    $route = routeWith(Laya::down(), '¿Qué tengo mañana?');

    expect($route->reason)->toBe('fallback_unavailable')
        ->and($route->tools)->toContain('listar_eventos_calendario', 'buscar_web');
});

it('keeps the previous leaves for a follow-up and adds what the message clearly asks', function () {
    $laya = new Laya([
        'dominio' => Laya::choice('conocimiento'),
        'hoja' => Laya::choice('guardar'),
        'continua_tema' => Laya::noul(0.9),
    ]);
    $context = new RoutingContext(
        previousUser: '¿Quién fue Ada Lovelace?',
        previousAssistant: 'Fue una matemática… ¿Quieres que apunte en Obsidian lo que has aprendido?',
        previousLeaves: ['conocimiento.web'],
    );

    $route = routeWith($laya, 'Sí, guárdalo', $context);

    expect($route->reason)->toBe('continued')
        ->and($route->leaves)->toBe(['conocimiento.web', 'conocimiento.guardar'])
        ->and($laya->calls[0]['questions'])->toHaveKey('continua_tema')
        ->and($laya->calls[0]['state']['turno_anterior'])->toContain('Usuario: ¿Quién fue Ada Lovelace?');
});

it('keeps only the previous leaves when the follow-up says nothing clear', function () {
    $laya = new Laya(['dominio' => Laya::choice('agenda', 0.4), 'continua_tema' => Laya::noul(0.95)]);
    $context = new RoutingContext(previousAssistant: '¿A qué hora es la cena?', previousLeaves: ['agenda.crear']);

    $route = routeWith($laya, 'A las 9', $context);

    expect($route->reason)->toBe('continued')
        ->and($route->leaves)->toBe(['agenda.crear']);
});

it('splits a multi-request message with the brain and routes each part', function () {
    Http::fake(['*/api/chat' => Http::response(['message' => ['role' => 'assistant', 'content' => '["¿Qué tengo mañana?", "Busca quién fue Turing"]']])]);
    $laya = new Laya([
        'dominio' => Laya::choice('agenda'),
        'varias_cosas' => Laya::noul(0.95),
        'dominio_1' => Laya::choice('agenda'),
        'hoja_1' => Laya::choice('consultar'),
        'dominio_2' => Laya::choice('conocimiento'),
        'hoja_2' => Laya::choice('web'),
    ]);

    $route = routeWith($laya, '¿Qué tengo mañana? Y busca quién fue Turing');

    expect($route->reason)->toBe('decomposed')
        ->and($route->requests)->toBe(['¿Qué tengo mañana?', 'Busca quién fue Turing'])
        ->and($route->leaves)->toBe(['agenda.consultar', 'conocimiento.web'])
        ->and($laya->calls)->toHaveCount(3)
        ->and($laya->calls[1]['state'])->toHaveKeys(['peticion_1', 'peticion_2'])
        ->and(array_keys($laya->calls[2]['questions']))->toBe(['hoja_1', 'hoja_2']);
});

it('keeps the message whole when the brain cannot split it', function () {
    Http::fake(['*/api/chat' => Http::response(['message' => ['role' => 'assistant', 'content' => 'no sé']])]);
    $laya = new Laya(['dominio' => Laya::choice('memoria'), 'varias_cosas' => Laya::noul(0.95)]);

    $route = routeWith($laya, 'Recuerda esto y aquello');

    expect($route->reason)->toBe('routed')
        ->and($route->leaves)->toBe(['memoria']);
});

it('injects confirmar_accion while an approval is pending in the session', function () {
    $user = User::create(['name' => 'Tester', 'email' => 'tester@example.com']);
    PendingAction::create([
        'user_id' => $user->id, 'tool' => 'crear_evento', 'arguments' => [], 'summary' => 'Crear', 'token' => 'x',
        'session_id' => 's1', 'status' => PendingAction::PENDING, 'expires_at' => CarbonImmutable::now()->addHour(),
    ]);

    $route = routeWith(new Laya(['dominio' => Laya::choice('ninguna')]), 'Sí', new RoutingContext(sessionId: 's1', userId: $user->id));
    $other = routeWith(new Laya(['dominio' => Laya::choice('ninguna')]), 'Sí', new RoutingContext(sessionId: 's2', userId: $user->id));

    expect($route->tools)->toBe(['confirmar_accion'])
        ->and($other->tools)->toBe([]);
});

it('offers the dummy tools when the dev domain is enabled', function () {
    config(['routing.disabled_domains' => []]);
    $laya = new Laya(['dominio' => Laya::choice('dev'), 'hoja' => Laya::choice('suma')]);

    expect(routeWith($laya, 'Suma 2 y 3')->tools)->toBe(['calculate_sum', 'planificar_flujo']);
});

it('does nothing when routing is off', function () {
    config(['routing.enabled' => false]);
    $laya = new Laya;

    $route = routeWith($laya, 'Hola');

    expect($route->reason)->toBe('disabled')
        ->and($route->tools)->toBeNull()
        ->and($laya->calls)->toBe([]);
});

it('always offers planificar_flujo, except for plain chat, and aprobar_plan while a plan waits', function () {
    $user = User::create(['name' => 'Tester', 'email' => 'tester@example.com']);
    WorkflowPlan::create([
        'user_id' => $user->id, 'session_id' => 's1', 'objective' => 'x', 'name' => 'x', 'description' => 'x',
        'parameters' => [], 'graph' => ['version' => 2, 'steps' => []], 'status' => 'pending',
    ]);

    $memory = routeWith(new Laya(['dominio' => Laya::choice('memoria')]), 'Recuerda esto', new RoutingContext(sessionId: 's1', userId: $user->id));
    $chat = routeWith(new Laya(['dominio' => Laya::choice('ninguna')]), 'Sí', new RoutingContext(sessionId: 's1', userId: $user->id));

    expect($memory->tools)->toBe(['recordar_preferencia', 'planificar_flujo', 'aprobar_plan'])
        ->and($chat->tools)->toBe(['aprobar_plan']);
});
