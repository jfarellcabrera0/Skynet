<?php

use App\Approvals\ApprovalGate;
use App\Approvals\Effect;
use App\Models\ActionAudit;
use App\Models\PendingAction;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Services\Gmail\GmailMessagesReader;
use App\Services\Google\CalendarEventsWriter;
use App\Services\Push\PushChannel;
use App\Tools\Contracts\DeclaresEffect;
use App\Tools\Contracts\DescribesOutput;
use App\Tools\Contracts\Tool;
use App\Tools\Schema;
use App\Tools\ToolRegistry;
use App\Workflows\Graph\RunResult;
use App\Workflows\Graph\WorkflowGraph;
use App\Workflows\WorkflowEngine;
use Tests\Support\FakeCalendarEventsWriter;
use Tests\Support\FakeGmailMessagesReader;
use Tests\Support\FakePushChannel;

/**
 * The execution policy: argument checks, retries for reads only, effects at
 * most once (reused when a failed run is resumed), per-step approval for
 * external calls built from run-time data, audit, run records and health.
 */
beforeEach(function () {
    $this->user = User::factory()->create();
    config(['workflows.retry_backoff_ms' => [0, 0]]);

    $gmail = new FakeGmailMessagesReader;
    $gmail->searchHandler = fn (): array => [['id' => 'm1', 'subject' => 'Cena con Ana', 'from' => 'ana', 'snippet' => '', 'date' => null]];
    app()->instance(GmailMessagesReader::class, $gmail);
    $this->writer = new FakeCalendarEventsWriter;
    app()->instance(CalendarEventsWriter::class, $this->writer);
    app()->instance(PushChannel::class, new FakePushChannel);
});

/**
 * A scripted test tool: returns the queued results in order (the last one
 * repeats) and counts its calls.
 *
 * @param  list<array<string, mixed>>  $results
 */
function scriptedTool(string $name, array $results, Effect $effect = Effect::Read): Tool
{
    $tool = new class($name, $results, $effect) implements DeclaresEffect, DescribesOutput, Tool
    {
        public int $calls = 0;

        public function __construct(private string $toolName, private array $results, private Effect $toolEffect) {}

        public function name(): string
        {
            return $this->toolName;
        }

        public function description(): string
        {
            return 'test';
        }

        public function schema(): array
        {
            return ['type' => 'object', 'properties' => ['n' => ['type' => 'integer']]];
        }

        public function outputSchema(): array
        {
            return Schema::any();
        }

        public function effect(): Effect
        {
            return $this->toolEffect;
        }

        public function describe(array $args): string
        {
            return "Prueba {$this->toolName}";
        }

        public function execute(array $args): array
        {
            $this->calls++;

            return $this->results[min($this->calls, count($this->results)) - 1];
        }
    };
    app(ToolRegistry::class)->register($tool);

    return $tool;
}

function engine(): WorkflowEngine
{
    return app(WorkflowEngine::class);
}

it('retries a read-only step on a temporary error', function () {
    $flaky = scriptedTool('lectura', [['error' => 'google_api_error'], ['error' => 'google_api_error'], ['ok' => true]]);

    ['result' => $result, 'run' => $run] = engine()->run(['version' => 2, 'steps' => [['id' => 'a', 'tool' => 'lectura', 'args' => []]]], [], $this->user->id);

    expect($result->status)->toBe(RunResult::DONE)
        ->and($flaky->calls)->toBe(3)
        ->and($result->steps[0]['mode'])->toBe('retried')
        ->and($run->fresh()->status)->toBe('done');
});

it('gives up after read_attempts and does not retry permanent errors', function () {
    $down = scriptedTool('caida', [['error' => 'opencode_unavailable']]);
    $broken = scriptedTool('rota', [['error' => 'no_result']]);

    engine()->run(['version' => 2, 'steps' => [['id' => 'a', 'tool' => 'caida', 'args' => []]]], [], $this->user->id);
    engine()->run(['version' => 2, 'steps' => [['id' => 'a', 'tool' => 'rota', 'args' => []]]], [], $this->user->id);

    expect($down->calls)->toBe(3)->and($broken->calls)->toBe(1);
});

it('never retries a step with an effect', function () {
    $write = scriptedTool('escritura', [['error' => 'google_api_error'], ['ok' => true]], Effect::Internal);

    ['result' => $result] = engine()->run(['version' => 2, 'steps' => [['id' => 'a', 'tool' => 'escritura', 'args' => []]]], [], $this->user->id);

    expect($result->status)->toBe(RunResult::FAILED)->and($write->calls)->toBe(1);
});

it('checks arguments before calling the tool', function () {
    $tool = scriptedTool('estricta', [['ok' => true]]);

    ['result' => $result] = engine()->run(['version' => 2, 'steps' => [['id' => 'a', 'tool' => 'estricta', 'args' => ['n' => 'tres']]]], [], $this->user->id);

    expect($result->failure['error'])->toBe('invalid_arguments')->and($tool->calls)->toBe(0);
});

it('reuses completed effect steps when a failed run is resumed, and reruns the reads', function () {
    $write = scriptedTool('apuntar', [['saved' => 1]], Effect::Internal);
    $read = scriptedTool('consulta', [['error' => 'no_result'], ['ok' => true]]);
    $graph = ['version' => 2, 'steps' => [['id' => 'w', 'tool' => 'apuntar', 'args' => []], ['id' => 'r', 'tool' => 'consulta', 'args' => []]]];

    ['result' => $first, 'run' => $failed] = engine()->run($graph, [], $this->user->id);
    ['result' => $second, 'run' => $resumed] = engine()->run($graph, [], $this->user->id, null, $failed->fresh());

    expect($first->status)->toBe(RunResult::FAILED)
        ->and($second->status)->toBe(RunResult::DONE)
        ->and($write->calls)->toBe(1)
        ->and(array_column($second->steps, 'mode'))->toBe(['reused', 'run'])
        ->and($read->calls)->toBe(2)
        ->and($resumed->resumed_from_id)->toBe($failed->id);
});

it('audits external steps the run approval covers', function () {
    ['result' => $result, 'run' => $run] = engine()->run(['version' => 2, 'steps' => [
        ['id' => 'cena', 'tool' => 'crear_evento', 'args' => ['titulo' => 'Cena {{param.con}}', 'inicio' => '{{date:today+1 21:00}}']],
    ]], ['con' => 'Ana'], $this->user->id);

    expect($result->status)->toBe(RunResult::DONE)
        ->and($this->writer->created[0]['summary'] ?? $this->writer->created[0]['title'] ?? null)->toBe('Cena Ana')
        ->and(ActionAudit::query()->sole()->decision)->toBe('workflow_run:'.$run->id);
});

it('asks for an external step built from run-time data on its own, with the real values', function () {
    app(ApprovalGate::class)->beginTurn('hazlo', 's1');

    ['result' => $result] = engine()->run(['version' => 2, 'steps' => [
        ['id' => 'buscar', 'tool' => 'buscar_correos', 'args' => ['query' => 'from:ana']],
        ['id' => 'cena', 'tool' => 'crear_evento', 'args' => ['titulo' => '{{buscar.messages.0.subject}}', 'inicio' => '{{date:today+1 21:00}}']],
        ['id' => 'despues', 'tool' => 'calculate_sum', 'args' => ['a' => 1, 'b' => 2]],
    ]], [], $this->user->id);

    expect($result->status)->toBe(RunResult::WAITING)
        ->and(array_column($result->steps, 'mode'))->toBe(['run', 'approval'])
        ->and($this->writer->created)->toBe([])
        ->and(PendingAction::query()->sole()->summary)->toContain('«Cena con Ana»')
        ->and(PendingAction::query()->sole()->arguments['titulo'])->toBe('Cena con Ana')
        ->and($result->message)->toContain('Los pasos siguientes no se han hecho');
});

it('counts a run as external only for external steps without run-time data', function () {
    $registry = app(ToolRegistry::class);
    $static = ['version' => 2, 'steps' => [['id' => 'c', 'tool' => 'crear_evento', 'args' => ['titulo' => 'Cena', 'inicio' => '{{date:today+1 21:00}}']]]];
    $dynamic = ['version' => 2, 'steps' => [
        ['id' => 'b', 'tool' => 'buscar_correos', 'args' => ['query' => 'x']],
        ['id' => 'c', 'tool' => 'crear_evento', 'args' => ['titulo' => '{{b.messages.0.subject}}', 'inicio' => '{{date:today+1 21:00}}']],
    ]];

    expect(WorkflowGraph::effect($static, $registry))->toBe(Effect::External)
        ->and(WorkflowGraph::effect($dynamic, $registry))->toBe(Effect::Internal);
});

it('marks a workflow as needing repair after failing twice in a row, and a success resets the count', function () {
    $flaky = scriptedTool('a_veces', [['error' => 'no_result'], ['ok' => true], ['error' => 'no_result'], ['error' => 'no_result']]);
    $workflow = Workflow::create([
        'user_id' => $this->user->id, 'name' => 'prueba', 'description' => 'x', 'signature' => 'x', 'parameters' => [],
        'steps' => [['tool' => 'a_veces', 'arguments' => []]],
    ]);
    $graph = $workflow->graph();

    engine()->run($graph, [], $this->user->id, $workflow);
    expect($workflow->fresh()->consecutive_failures)->toBe(1);

    engine()->run($graph, [], $this->user->id, $workflow->fresh());
    expect($workflow->fresh()->consecutive_failures)->toBe(0);

    engine()->run($graph, [], $this->user->id, $workflow->fresh());
    engine()->run($graph, [], $this->user->id, $workflow->fresh());

    expect($workflow->fresh()->status)->toBe(Workflow::NEEDS_REPAIR)
        ->and($workflow->fresh()->runs)->toBe(4)
        ->and($flaky->calls)->toBe(4);
});

it('records dry runs and never deletes run records', function () {
    ['result' => $result, 'run' => $run] = engine()->dryRun(['version' => 2, 'steps' => [
        ['id' => 'c', 'tool' => 'crear_evento', 'args' => ['titulo' => 'Cena', 'inicio' => '{{date:today+1 21:00}}']],
    ]], [], $this->user->id);

    expect($run->mode)->toBe(WorkflowRun::DRY)
        ->and($result->steps[0]['mode'])->toBe('simulated')
        ->and($this->writer->created)->toBe([])
        ->and(fn () => $run->delete())->toThrow(LogicException::class);
});
