<?php

use App\Approvals\ApprovalGate;
use App\Approvals\Effect;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowPlan;
use App\Models\WorkflowVersion;
use App\Routing\DecisionEngine;
use App\Services\Brain\ChatModel;
use App\Services\Brain\StructuredChatModel;
use App\Services\Gmail\GmailMessagesReader;
use App\Services\Web\WebKnowledgeReader;
use App\Tools\Contracts\DeclaresEffect;
use App\Tools\Contracts\Tool;
use App\Tools\ToolRegistry;
use App\Workflows\Planner;
use App\Workflows\StepPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeDecisionEngine as Laya;
use Tests\Support\FakeGmailMessagesReader;
use Tests\Support\FakeWebKnowledgeReader;

/**
 * Repair: a saved workflow that fails because of its graph comes back with
 * a fix planned from the failure; approving it resumes the failed run and
 * replaces the graph, keeping the old one as a version.
 */
beforeEach(function () {
    $this->user = User::factory()->create();
    $this->vault = storage_path('framework/testing/repair_vault_'.uniqid());
    config(['notes.skynet_vault_path' => $this->vault, 'notes.skynet_vault_git' => false]);

    $this->gmail = new FakeGmailMessagesReader;
    $this->gmail->searchHandler = fn (): array => [];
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

    $this->workflow = Workflow::create([
        'user_id' => $this->user->id, 'name' => 'ultimo_pedido', 'description' => 'Lee el último email de una tienda',
        'signature' => 'x', 'parameters' => [['name' => 'tienda', 'description' => 'p. ej. amazon.com']],
        'steps' => [],
        'graph' => ['version' => 2, 'steps' => [
            ['id' => 'buscar', 'tool' => 'buscar_correos', 'args' => ['query' => 'from:{{param.tienda}}']],
            ['id' => 'leer', 'tool' => 'leer_correo', 'args' => ['message_id' => '{{buscar.messages.0.id}}']],
        ]],
    ]);

    $this->fixed = ['nombre' => 'ultimo_pedido', 'descripcion' => 'Lee el último email de una tienda', 'parametros' => [['name' => 'tienda', 'description' => 'Tienda', 'ejemplo' => 'x']], 'grafo' => ['steps' => [
        ['id' => 'buscar', 'tool' => 'buscar_correos', 'args' => ['query' => 'from:{{param.tienda}}']],
        ['id' => 'nada', 'stop' => 'No hay emails de esa tienda.', 'when' => ['empty' => '{{buscar.messages}}']],
        ['id' => 'leer', 'tool' => 'leer_correo', 'args' => ['message_id' => '{{buscar.messages.0.id}}']],
    ]]];
});

afterEach(fn () => File::deleteDirectory($this->vault));

function run_saved(Workflow $workflow, array $args): array
{
    app()->forgetInstance(ToolRegistry::class);
    app(ApprovalGate::class)->beginTurn('hazlo', 's1');

    return app(ToolRegistry::class)->get($workflow->toolName())->execute($args);
}

it('proposes a fix planned from the failure when the graph is at fault', function () {
    $this->brain->answers = [$this->fixed];

    $result = run_saved($this->workflow, ['tienda' => 'amazon.com']);

    expect($result['error'])->toBe('paso_fallido')
        ->and($result['fallo']['error'])->toBe('reference_failed')
        ->and($result['reparacion']['status'])->toBe('plan_pendiente')
        ->and($result['reparacion']['ensayo'])->toContain('Terminaría aquí: No hay emails de esa tienda.')
        ->and($result['reparacion']['instrucciones'])->toContain('ha fallado (reference_failed en el paso leer)')
        ->and(WorkflowPlan::query()->sole()->workflow_id)->toBe($this->workflow->id)
        ->and(WorkflowPlan::query()->sole()->parameterValues())->toBe(['tienda' => 'amazon.com']);

    $request = end($this->brain->seen[0])['content'];
    expect($request)->toContain('Repair this saved workflow')
        ->and($request)->toContain('It failed at step [leer]: reference_failed');
});

it('applies an approved fix as a new version and resumes the failed run', function () {
    $this->brain->answers = [$this->fixed];
    CarbonImmutable::setTestNow(CarbonImmutable::now()->subMinute());
    $failed = run_saved($this->workflow, ['tienda' => 'amazon.com']);
    CarbonImmutable::setTestNow();

    app(ApprovalGate::class)->beginTurn('Sí, arréglalo', 's1');
    $result = app(ToolRegistry::class)->get('aprobar_plan')->execute(['plan_id' => $failed['reparacion']['plan_id'], 'aprobar' => true]);

    $workflow = $this->workflow->fresh();
    expect($result['estado'])->toBe('detenido')
        ->and($result['mensaje'])->toBe('No hay emails de esa tienda.')
        ->and($result['flujo'])->toBe(['status' => 'reparado', 'herramienta' => 'flujo_ultimo_pedido', 'version' => 2])
        ->and($workflow->version)->toBe(2)
        ->and($workflow->status)->toBe(Workflow::ACTIVE)
        ->and($workflow->consecutive_failures)->toBe(0)
        ->and($workflow->graph['steps'][1]['id'])->toBe('nada')
        ->and(WorkflowVersion::query()->sole()->version)->toBe(1)
        ->and(WorkflowVersion::query()->sole()->graph['steps'])->toHaveCount(2)
        ->and(fn () => WorkflowVersion::query()->sole()->update(['version' => 9]))->toThrow(LogicException::class);
});

it('does not repair a failure caused by missing data', function () {
    $web = new FakeWebKnowledgeReader;
    app()->instance(WebKnowledgeReader::class, $web);
    $workflow = Workflow::create([
        'user_id' => $this->user->id, 'name' => 'buscar', 'description' => 'Busca un tema', 'signature' => 'y',
        'parameters' => [], 'steps' => [], 'graph' => ['version' => 2, 'steps' => [['id' => 'web', 'tool' => 'buscar_web', 'args' => ['consulta' => 'algo raro']]]],
    ]);

    $result = run_saved($workflow, []);

    expect($result['fallo']['error'])->toBe('no_result')
        ->and($result)->not->toHaveKey('reparacion')
        ->and($this->brain->seen)->toBe([]);
});

it('offers a repair when the user asks again for a workflow hidden as needing repair', function () {
    $this->brain->answers = [$this->fixed, $this->fixed];
    run_saved($this->workflow, ['tienda' => 'amazon.com']);
    WorkflowPlan::query()->update(['status' => WorkflowPlan::REJECTED]);
    $this->workflow->update(['status' => Workflow::NEEDS_REPAIR]);
    app()->instance(DecisionEngine::class, new Laya(['flujo' => Laya::choice('flujo_ultimo_pedido')]));

    $result = app(Planner::class)->plan('Lee el último email de amazon', $this->user->id, 's2');

    expect($result['status'])->toBe('plan_pendiente')
        ->and(WorkflowPlan::query()->latest('id')->first()->workflow_id)->toBe($this->workflow->id);
});

it('reuses a completed effect step on resume only for the same tool at the same path', function () {
    $tool = new class implements DeclaresEffect, Tool
    {
        public int $calls = 0;

        public function name(): string
        {
            return 'otra_escritura';
        }

        public function description(): string
        {
            return 'test';
        }

        public function schema(): array
        {
            return ['type' => 'object', 'properties' => (object) []];
        }

        public function effect(): Effect
        {
            return Effect::Internal;
        }

        public function describe(array $args): string
        {
            return 'Prueba';
        }

        public function execute(array $args): array
        {
            $this->calls++;

            return ['ok' => true];
        }
    };

    $policy = new StepPolicy(reuse: ['w' => ['tool' => 'escritura_vieja', 'result' => ['old' => true]]]);

    expect($policy($tool, [], 'w')['mode'])->toBe('run')
        ->and($tool->calls)->toBe(1);

    $same = new StepPolicy(reuse: ['w' => ['tool' => 'otra_escritura', 'result' => ['old' => true]]]);

    expect($same($tool, [], 'w'))->toBe(['result' => ['old' => true], 'mode' => 'reused'])
        ->and($tool->calls)->toBe(1);
});
