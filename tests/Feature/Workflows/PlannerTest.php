<?php

use App\Approvals\ApprovalGate;
use App\Models\PendingAction;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowPlan;
use App\Routing\DecisionEngine;
use App\Services\Brain\ChatModel;
use App\Services\Brain\StructuredChatModel;
use App\Services\Gmail\GmailMessagesReader;
use App\Services\Google\CalendarEventsWriter;
use App\Services\Push\PushChannel;
use App\Tools\ToolRegistry;
use App\Workflows\Planner;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeCalendarEventsWriter;
use Tests\Support\FakeDecisionEngine as Laya;
use Tests\Support\FakeGmailMessagesReader;
use Tests\Support\FakePushChannel;

/**
 * Planning: the brain writes a graph from the tools Laya routes to, the
 * planner validates and dry-runs it (sending problems back for a fix), and
 * the user approves the plan with aprobar_plan, which runs and saves it.
 */
beforeEach(function () {
    $this->user = User::factory()->create();
    $this->vault = storage_path('framework/testing/plan_vault_'.uniqid());
    config(['notes.skynet_vault_path' => $this->vault, 'notes.skynet_vault_git' => false]);

    $this->gmail = new FakeGmailMessagesReader;
    $this->gmail->searchHandler = fn (): array => [['id' => 'm1', 'subject' => 'Tu pedido', 'from' => 'amazon', 'snippet' => '', 'date' => null]];
    $this->gmail->getHandler = fn (string $id): array => ['subject' => '', 'from' => '', 'date' => null, 'body' => "cuerpo {$id}"];
    app()->instance(GmailMessagesReader::class, $this->gmail);

    $this->brain = new class implements ChatModel, StructuredChatModel
    {
        /** @var list<array<string, mixed>> */
        public array $answers = [];

        /** @var list<array<int, array<string, mixed>>> */
        public array $seen = [];

        public function chat(array $messages, array $tools = []): array
        {
            return ['content' => 'ok', 'tool_calls' => []];
        }

        public function chatJson(array $messages, array $schema): array
        {
            $this->seen[] = $messages;

            return array_shift($this->answers) ?? throw new RuntimeException('no more answers');
        }
    };
    app()->instance(ChatModel::class, $this->brain);
    app()->instance(DecisionEngine::class, Laya::down());
});

afterEach(fn () => File::deleteDirectory($this->vault));

function plan_answer(array $steps, array $params = [['name' => 'tienda', 'description' => 'Tienda', 'ejemplo' => 'amazon.com']]): array
{
    return ['nombre' => 'Leer último pedido', 'descripcion' => 'Lee el último email de una tienda', 'parametros' => $params, 'grafo' => ['steps' => $steps]];
}

$good = [
    ['id' => 'buscar', 'tool' => 'buscar_correos', 'args' => ['query' => 'from:{{param.tienda}}']],
    ['id' => 'nada', 'stop' => 'No hay emails.', 'when' => ['empty' => '{{buscar.messages}}']],
    ['id' => 'leer', 'tool' => 'leer_correo', 'args' => ['message_id' => '{{buscar.messages.0.id}}']],
];

it('plans, validates and dry-runs a request, and stores it pending', function () use ($good) {
    $this->brain->answers = [plan_answer($good)];

    $result = app(Planner::class)->plan('Lee el último email de amazon.com', $this->user->id, 's1');

    expect($result['status'])->toBe('plan_pendiente')
        ->and($result['pasos'])->toBe(['Buscar emails: from:amazon.com', 'Si «messages de buscar» está vacío: terminar y decir: «No hay emails.»', 'Leer un email'])
        ->and($result['ensayo'])->toBe(['Buscar emails: from:amazon.com → 1 resultado', 'Leer un email → ok'])
        ->and(WorkflowPlan::query()->sole()->status)->toBe(WorkflowPlan::PENDING)
        ->and(WorkflowPlan::query()->sole()->name)->toBe('leer_ultimo_pedido');

    $system = $this->brain->seen[0][0]['content'];
    expect($system)->toContain('- buscar_correos:')
        ->and($system)->toContain('returns: {messages: [] {id, subject, from, snippet, date}}')
        ->and($system)->not->toContain('- confirmar_accion')
        ->and($system)->not->toContain('- planificar_flujo');
});

it('sends validation problems back to the brain for a corrected graph', function () use ($good) {
    $this->brain->answers = [
        plan_answer([['id' => 'buscar', 'tool' => 'buscar_correos', 'args' => ['consulta' => 'x']]]),
        plan_answer($good),
    ];

    $result = app(Planner::class)->plan('Lee el último email de amazon.com', $this->user->id, 's1');

    expect($result['status'])->toBe('plan_pendiente')
        ->and(end($this->brain->seen[1])['content'])->toContain('has no argument `consulta`');
});

it('sends a dry-run plan bug back to the brain', function () use ($good) {
    $this->brain->answers = [
        plan_answer([['id' => 'buscar', 'tool' => 'buscar_correos', 'args' => ['query' => 'x']], ['id' => 'leer', 'tool' => 'leer_correo', 'args' => ['message_id' => '{{buscar.messages.3.id}}']]], []),
        plan_answer($good),
    ];

    $result = app(Planner::class)->plan('Lee el último email de amazon.com', $this->user->id, 's1');

    expect($result['status'])->toBe('plan_pendiente')
        ->and(end($this->brain->seen[1])['content'])->toContain('The dry run failed at step [leer]: reference_failed');
});

it('gives up after workflows.plan_attempts invalid graphs', function () {
    $bad = plan_answer([['id' => 'x', 'tool' => 'borrar_todo', 'args' => []]]);
    $this->brain->answers = [$bad, $bad, $bad];

    $result = app(Planner::class)->plan('Borra todo', $this->user->id, 's1');

    expect($result['error'])->toBe('plan_no_valido')
        ->and(WorkflowPlan::query()->count())->toBe(0);
});

it('points to a saved workflow that already does it, without planning', function () {
    Workflow::create(['user_id' => $this->user->id, 'name' => 'pedidos', 'description' => 'Revisa los pedidos de Amazon', 'signature' => 'x', 'parameters' => [], 'steps' => [['tool' => 'buscar_correos', 'arguments' => ['query' => 'from:amazon']]]]);
    app()->instance(DecisionEngine::class, new Laya(['flujo' => Laya::choice('flujo_pedidos')]));

    $result = app(Planner::class)->plan('Mira mis pedidos de Amazon', $this->user->id, 's1');

    expect($result['status'])->toBe('flujo_existente')
        ->and($result['herramienta'])->toBe('flujo_pedidos')
        ->and($this->brain->seen)->toBe([]);
});

it('replaces the previous pending plan of the session', function () use ($good) {
    $this->brain->answers = [plan_answer($good), plan_answer($good)];

    app(Planner::class)->plan('primero', $this->user->id, 's1');
    app(Planner::class)->plan('segundo', $this->user->id, 's1');

    expect(WorkflowPlan::query()->orderBy('id')->pluck('status')->all())->toBe([WorkflowPlan::SUPERSEDED, WorkflowPlan::PENDING]);
});

function approve_plan(array $args, string $typed): array
{
    app(ApprovalGate::class)->beginTurn($typed, 's1');

    return app(ToolRegistry::class)->get('aprobar_plan')->execute($args);
}

it('runs and saves an approved plan on the owner’s clear yes', function () use ($good) {
    $this->brain->answers = [plan_answer($good)];
    CarbonImmutable::setTestNow(CarbonImmutable::now()->subMinute());
    $plan = app(Planner::class)->plan('Lee el último email de amazon.com', $this->user->id, 's1');
    CarbonImmutable::setTestNow();

    $result = approve_plan(['plan_id' => $plan['plan_id'], 'aprobar' => true], 'Sí, adelante');

    expect($result['estado'])->toBe('hecho')
        ->and($result['flujo']['herramienta'])->toBe('flujo_leer_ultimo_pedido')
        ->and(WorkflowPlan::query()->sole()->status)->toBe(WorkflowPlan::APPROVED)
        ->and(Workflow::query()->sole()->graph['steps'][2]['args'])->toBe(['message_id' => '{{buscar.messages.0.id}}'])
        ->and(Workflow::query()->sole()->parameters)->toBe([['name' => 'tienda', 'description' => 'Tienda (p. ej. amazon.com)']]);
});

it('still asks for each external step of an approved plan, with the exact call', function () {
    app()->instance(CalendarEventsWriter::class, $writer = new FakeCalendarEventsWriter);
    app()->instance(PushChannel::class, new FakePushChannel);
    $this->brain->answers = [plan_answer([
        ['id' => 'cena', 'tool' => 'crear_evento', 'args' => ['titulo' => 'Cena con {{param.con}}', 'inicio' => '{{date:today+1 21:00}}']],
    ], [['name' => 'con', 'description' => 'Con quién', 'ejemplo' => 'Ana']])];
    CarbonImmutable::setTestNow(CarbonImmutable::now()->subMinute());
    $plan = app(Planner::class)->plan('Apunta una cena con Ana mañana a las 21', $this->user->id, 's1');
    CarbonImmutable::setTestNow();

    $result = approve_plan(['plan_id' => $plan['plan_id'], 'aprobar' => true], 'Sí');

    expect($result['status'])->toBe('pending_approval')
        ->and($result['resumen'])->toContain('Crear el evento «Cena con Ana»')
        ->and($writer->created)->toBe([])
        ->and(PendingAction::query()->sole()->tool)->toBe('crear_evento');
});

it('does not approve without a clear yes typed after the plan was shown', function () use ($good) {
    $this->brain->answers = [plan_answer($good)];
    $plan = app(Planner::class)->plan('Lee el último email', $this->user->id, 's1');

    expect(approve_plan(['plan_id' => $plan['plan_id'], 'aprobar' => true], 'Sí')['error'])->toBe('esperando_respuesta_del_usuario');

    WorkflowPlan::query()->update(['created_at' => CarbonImmutable::now()->subMinute()]);

    expect(approve_plan(['plan_id' => $plan['plan_id'], 'aprobar' => true], 'bueno, no sé')['error'])->toBe('aprobacion_no_valida')
        ->and(approve_plan(['plan_id' => $plan['plan_id'], 'aprobar' => false], 'no, cámbialo')['status'])->toBe('rechazado')
        ->and(Workflow::query()->count())->toBe(0);
});
