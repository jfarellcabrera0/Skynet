<?php

use App\Approvals\ApprovalGate;
use App\Approvals\Effect;
use App\Models\PendingAction;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowOffer;
use App\Services\Brain\ChatModel;
use App\Services\ChatOrchestrator;
use App\Services\Google\CalendarEventsWriter;
use App\Services\Ollama\EmbeddingProvider;
use App\Tools\ToolRegistry;
use App\Workflows\WorkflowRecorder;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeCalendarEventsWriter;
use Tests\Support\FakeEmbeddingProvider;

beforeEach(function () {
    User::factory()->create();
    app()->bind(EmbeddingProvider::class, FakeEmbeddingProvider::class);
    $this->vault = storage_path('framework/testing/wf_vault_'.uniqid());
    config(['notes.skynet_vault_path' => $this->vault, 'notes.skynet_vault_git' => false]);

    $this->brain = new class implements ChatModel
    {
        /** @var list<array{content: string, tool_calls: list<array{name: string, arguments: array<string, mixed>}>}> */
        public array $script = [];

        public function chat(array $messages, array $tools = []): array
        {
            return array_shift($this->script) ?? ['content' => 'ok', 'tool_calls' => []];
        }
    };
    app()->instance(ChatModel::class, $this->brain);
});

afterEach(function () {
    File::deleteDirectory($this->vault);
});

function weather_and_time_turn(object $brain, string $reply = 'En Girona hace sol.'): void
{
    $brain->script = [
        ['content' => '', 'tool_calls' => [
            ['name' => 'get_current_time', 'arguments' => []],
            ['name' => 'get_weather_mock', 'arguments' => ['city' => 'Girona']],
        ]],
        ['content' => $reply, 'tool_calls' => []],
    ];
}

/** A new request: the registry is rebuilt, with saved workflows as tools. */
function fresh_registry(): ToolRegistry
{
    app()->forgetInstance(ToolRegistry::class);

    return app(ToolRegistry::class);
}

it('offers to save a successful multi-tool turn, once per chain of tools', function () {
    weather_and_time_turn($this->brain);
    $turn = app(ChatOrchestrator::class)->handle('¿Qué tiempo hace en Girona ahora?', 's1');

    expect($turn->reply)->toEndWith(WorkflowRecorder::OFFER)
        ->and(WorkflowOffer::query()->count())->toBe(1);
});

it('folds the offer into the follow-up question instead of asking twice', function () {
    weather_and_time_turn($this->brain, 'Hace sol. ¿Quieres saber algo más?');

    $turn = app(ChatOrchestrator::class)->handle('¿Qué tiempo hace en Girona?', 's1');

    expect($turn->reply)->toBe('Hace sol. ¿Quieres saber algo más, o que guarde esto como flujo para tenerlo siempre listo?');
});

it('does not offer for a single tool or a failed call', function () {
    $this->brain->script = [
        ['content' => '', 'tool_calls' => [['name' => 'get_weather_mock', 'arguments' => ['city' => 'Girona']]]],
        ['content' => 'Sol.', 'tool_calls' => []],
    ];
    expect(app(ChatOrchestrator::class)->handle('tiempo', 's1')->reply)->toBe('Sol.');

    $this->brain->script = [
        ['content' => '', 'tool_calls' => [
            ['name' => 'get_current_time', 'arguments' => []],
            ['name' => 'get_weather_mock', 'arguments' => []],
        ]],
        ['content' => 'No pude.', 'tool_calls' => []],
    ];
    expect(app(ChatOrchestrator::class)->handle('tiempo', 's1')->reply)->toBe('No pude.')
        ->and(WorkflowOffer::query()->count())->toBe(0);
});

it('saves the offer as a parameterised workflow, mirrored in the vault, and replays it as a tool', function () {
    weather_and_time_turn($this->brain);
    app(ChatOrchestrator::class)->handle('¿Qué tiempo hace en Girona ahora?', 's1');

    $this->brain->script = [
        ['content' => '', 'tool_calls' => [['name' => 'guardar_flujo', 'arguments' => [
            'nombre' => 'Tiempo ahora', 'descripcion' => 'La hora y el tiempo en una ciudad', 'parametros' => ['ciudad' => 'Girona'],
        ]]]],
        ['content' => 'Guardado.', 'tool_calls' => []],
    ];
    $saved = app(ChatOrchestrator::class)->handle('Sí, guárdalo', 's1');

    expect($saved->toolCalls[0]['result'])->toBe([
        'status' => 'saved', 'herramienta' => 'flujo_tiempo_ahora', 'parametros' => ['ciudad'], 'pasos' => ['get_current_time', 'get_weather_mock'],
    ])->and($saved->reply)->toBe('Guardado.')
        ->and(File::get($this->vault.'/Flujos/tiempo_ahora.md'))->toContain('2. Ver el tiempo en «ciudad»')
        ->and(File::get($this->vault.'/Flujos/tiempo_ahora.md'))->toContain('"city": "{{param.ciudad}}"')
        ->and(Workflow::query()->sole()->graph['steps'][1]['args'])->toBe(['city' => '{{param.ciudad}}']);

    $tool = fresh_registry()->get('flujo_tiempo_ahora');

    expect($tool->schema()['required'])->toBe(['ciudad'])
        ->and($tool->effect())->toBe(Effect::Read);

    $run = $tool->execute(['ciudad' => 'Lleida']);

    expect($run['pasos'][1]['resultado']['city'])->toBe('Lleida')
        ->and(Workflow::query()->sole()->runs)->toBe(1);

    // The same chain isn't offered again.
    weather_and_time_turn($this->brain);
    expect(app(ChatOrchestrator::class)->handle('tiempo en Girona', 's1')->reply)->not->toContain('flujo');
});

it('refuses a parameter whose value the turn never used', function () {
    weather_and_time_turn($this->brain);
    app(ChatOrchestrator::class)->handle('¿Qué tiempo hace en Girona?', 's1');

    $result = app(WorkflowRecorder::class)->save(User::query()->first(), 's1', 'x', '', ['ciudad' => 'Madrid']);

    expect($result['error'])->toBe('parametro_no_encontrado');
});

it('asks once for a workflow with an external step, and marks it broken when a tool disappears', function () {
    app()->instance(CalendarEventsWriter::class, $writer = new FakeCalendarEventsWriter);
    $workflow = Workflow::create([
        'user_id' => 1, 'name' => 'cena', 'description' => 'Apuntar cena', 'signature' => 'x',
        'parameters' => [['name' => 'dia', 'description' => 'p. ej. 2026-12-05']],
        'steps' => [['tool' => 'crear_evento', 'arguments' => ['titulo' => 'Cena', 'inicio' => '{{dia}}T21:00']]],
    ]);

    $registry = fresh_registry();
    $tool = $registry->get('flujo_cena');

    expect($tool->effect())->toBe(Effect::External);

    $result = app(ApprovalGate::class)->run($tool, ['dia' => '2026-12-05']);

    expect($result['status'])->toBe('pending_approval')
        ->and($result['resumen'])->toBe('Ejecutar el flujo «cena»: 1) Crear el evento «Cena» el sábado 5 de diciembre a las 21:00 hasta las 22:00')
        ->and($writer->created)->toBe([]);

    // A step's own checks run before the gate asks.
    expect(fn () => app(ApprovalGate::class)->run($tool, ['dia' => 'mañana']))->toThrow(InvalidArgumentException::class);

    app(ApprovalGate::class)->decide(PendingAction::query()->sole(), true, 'push');

    expect($writer->created[0]['start'])->toBe('2026-12-05T21:00:00');

    $workflow->update(['steps' => [['tool' => 'herramienta_borrada', 'arguments' => []]]]);
    expect(fresh_registry()->get('flujo_cena')->execute(['dia' => '2026-12-05'])['error'])->toBe('flujo_roto')
        ->and($workflow->fresh()->status)->toBe(Workflow::BROKEN)
        ->and(fresh_registry()->has('flujo_cena'))->toBeFalse();
});
