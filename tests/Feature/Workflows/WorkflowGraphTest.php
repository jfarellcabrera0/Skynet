<?php

use App\Models\User;
use App\Services\Gmail\GmailMessagesReader;
use App\Services\Google\CalendarEventsWriter;
use App\Tools\ToolRegistry;
use App\Workflows\Graph\GraphDescriber;
use App\Workflows\Graph\GraphRunner;
use App\Workflows\Graph\GraphValidator;
use App\Workflows\Graph\RunResult;
use App\Workflows\RecordedTurn;
use Carbon\CarbonImmutable;
use Tests\Support\FakeCalendarEventsWriter;
use Tests\Support\FakeGmailMessagesReader;

/**
 * Workflow graphs: static validation, running (references, conditions,
 * loops, stops, dry runs), plain-language description, and turning a
 * recorded turn into a graph.
 */
beforeEach(function () {
    User::factory()->create();
    $this->gmail = new FakeGmailMessagesReader;
    $this->gmail->searchHandler = fn (string $q): array => [
        ['id' => 'm1', 'subject' => 'Tu pedido ha salido', 'from' => 'amazon', 'snippet' => '', 'date' => null],
        ['id' => 'm2', 'subject' => 'Factura', 'from' => 'amazon', 'snippet' => '', 'date' => null],
    ];
    $this->gmail->getHandler = fn (string $id): array => ['subject' => '', 'from' => '', 'date' => null, 'body' => "cuerpo de {$id}"];
    app()->instance(GmailMessagesReader::class, $this->gmail);
    $this->writer = new FakeCalendarEventsWriter;
    app()->instance(CalendarEventsWriter::class, $this->writer);
});

function graph(array $steps): array
{
    return ['version' => 2, 'steps' => $steps];
}

function problems(array $graph, array $params = []): array
{
    return app(GraphValidator::class)->validate($graph, $params)['problems'];
}

$readFirst = graph([
    ['id' => 'buscar', 'tool' => 'buscar_correos', 'args' => ['query' => 'from:amazon {{param.extra}}']],
    ['id' => 'leer', 'tool' => 'leer_correo', 'args' => ['message_id' => '{{buscar.messages.0.id}}'], 'when' => ['not_empty' => '{{buscar.messages}}']],
]);

it('accepts a well-wired graph', function () use ($readFirst) {
    expect(app(GraphValidator::class)->validate($readFirst, ['extra']))->toBe(['problems' => [], 'warnings' => []]);
});

it('reports what is wrong, without running anything', function (array $graph, string $expected) {
    expect(implode("\n", problems($graph, ['extra'])))->toContain($expected);
})->with([
    'unknown tool' => [graph([['id' => 'a', 'tool' => 'borrar_todo', 'args' => []]]), 'unknown tool [borrar_todo]'],
    'forbidden tool' => [graph([['id' => 'a', 'tool' => 'confirmar_accion', 'args' => ['accion_id' => 1, 'aprobar' => true]]]), "can't be used inside a workflow"],
    'missing arg' => [graph([['id' => 'a', 'tool' => 'leer_correo', 'args' => []]]), 'needs the argument `message_id`'],
    'unknown arg' => [graph([['id' => 'a', 'tool' => 'buscar_web', 'args' => ['consulta' => 'x', 'idioma' => 'es']]]), 'has no argument `idioma`'],
    'wrong literal type' => [graph([['id' => 'a', 'tool' => 'buscar_correos', 'args' => ['query' => 'x', 'max_results' => 'diez']]]), 'must be integer'],
    'later step' => [graph([['id' => 'a', 'tool' => 'leer_correo', 'args' => ['message_id' => '{{b.messages.0.id}}']], ['id' => 'b', 'tool' => 'buscar_correos', 'args' => ['query' => 'x']]]), '[b] is not a parameter, an earlier step'],
    'missing field' => [graph([['id' => 'b', 'tool' => 'buscar_correos', 'args' => ['query' => 'x']], ['id' => 'a', 'tool' => 'leer_correo', 'args' => ['message_id' => '{{b.mensajes.0.id}}']]]), 'it has messages'],
    'type mismatch' => [graph([['id' => 'b', 'tool' => 'buscar_correos', 'args' => ['query' => 'x']], ['id' => 'a', 'tool' => 'leer_correo', 'args' => ['message_id' => '{{b.messages}}']]]), 'is array, but the argument takes string'],
    'undeclared param' => [graph([['id' => 'a', 'tool' => 'buscar_web', 'args' => ['consulta' => '{{param.tema}}']]]), 'is not in what [param] returns'],
    'bad date' => [graph([['id' => 'a', 'tool' => 'buscar_web', 'args' => ['consulta' => '{{date:mañana}}']]]), 'not a valid date expression'],
    'duplicate id' => [graph([['id' => 'a', 'tool' => 'buscar_web', 'args' => ['consulta' => 'x']], ['id' => 'a', 'tool' => 'buscar_web', 'args' => ['consulta' => 'y']]]), 'already used'],
    'loop without max' => [graph([['id' => 'b', 'tool' => 'buscar_correos', 'args' => ['query' => 'x']], ['id' => 'cada', 'foreach' => '{{b.messages}}', 'as' => 'm', 'steps' => [['id' => 'l', 'tool' => 'leer_correo', 'args' => ['message_id' => '{{m.id}}']]]]]), 'needs "max" between 1 and 20'],
    'loop over a non-list' => [graph([['id' => 'b', 'tool' => 'buscar_web', 'args' => ['consulta' => 'x']], ['id' => 'cada', 'foreach' => '{{b.title}}', 'as' => 'm', 'max' => 3, 'steps' => [['id' => 'l', 'tool' => 'buscar_web', 'args' => ['consulta' => '{{m}}']]]]]), 'is not a list'],
    'nested loop' => [graph([['id' => 'b', 'tool' => 'buscar_correos', 'args' => ['query' => 'x']], ['id' => 'c1', 'foreach' => '{{b.messages}}', 'as' => 'm', 'max' => 2, 'steps' => [['id' => 'c2', 'foreach' => '{{b.messages}}', 'as' => 'n', 'max' => 2, 'steps' => [['id' => 'l', 'tool' => 'leer_correo', 'args' => ['message_id' => '{{n.id}}']]]]]]]), 'nested at most 1 deep'],
    'run-time data into an external call' => [graph([['id' => 'b', 'tool' => 'buscar_correos', 'args' => ['query' => 'x']], ['id' => 'c', 'tool' => 'crear_evento', 'args' => ['titulo' => '{{b.messages.0.subject}}', 'inicio' => '{{date:today+1 21:00}}']]]), "affects others, so `titulo` can't use run-time results"],
    'bad condition' => [graph([['id' => 'a', 'tool' => 'buscar_web', 'args' => ['consulta' => 'x'], 'when' => ['maybe' => true]]]), 'unknown operator'],
    'two kinds' => [graph([['id' => 'a', 'tool' => 'buscar_web', 'stop' => 'x']]), 'exactly one of'],
    'no steps' => [graph([]), 'non-empty "steps"'],
]);

it('warns about a fixed id, which was probably an earlier result', function () {
    $check = app(GraphValidator::class)->validate(graph([['id' => 'a', 'tool' => 'leer_correo', 'args' => ['message_id' => '18c2f']]]));

    expect($check['problems'])->toBe([])
        ->and($check['warnings'][0])->toContain('`message_id` is a fixed value');
});

it('runs a graph, feeding one step into the next', function () use ($readFirst) {
    $run = app(GraphRunner::class)->run($readFirst, ['extra' => 'newer_than:7d']);

    expect($run->status)->toBe(RunResult::DONE)
        ->and($this->gmail->calls[0]['query'])->toBe('from:amazon newer_than:7d')
        ->and($run->steps[1]['arguments'])->toBe(['message_id' => 'm1'])
        ->and($run->outputs['leer'])->toBe(['body' => 'cuerpo de m1']);
});

it('skips a step whose condition does not hold', function () use ($readFirst) {
    $this->gmail->searchHandler = fn (): array => [];

    $run = app(GraphRunner::class)->run($readFirst, ['extra' => '']);

    expect($run->status)->toBe(RunResult::DONE)
        ->and(array_column($run->steps, 'id'))->toBe(['buscar']);
});

it('loops over a list, capped by max', function () {
    $run = app(GraphRunner::class)->run(graph([
        ['id' => 'buscar', 'tool' => 'buscar_correos', 'args' => ['query' => 'x']],
        ['id' => 'cada', 'foreach' => '{{buscar.messages}}', 'as' => 'm', 'max' => 1, 'steps' => [
            ['id' => 'leer', 'tool' => 'leer_correo', 'args' => ['message_id' => '{{m.id}}']],
        ]],
    ]));

    expect(array_column($run->steps, 'path'))->toBe(['buscar', 'cada[0].leer'])
        ->and($run->outputs['cada'])->toBe(['items' => [['leer' => ['body' => 'cuerpo de m1']]]]);
});

it('repeats until a condition holds, capped by max', function () {
    $sums = graph([
        ['id' => 'otra', 'repeat' => ['max' => 3, 'until' => ['gt' => ['{{s.sum}}', 100]]], 'steps' => [
            ['id' => 's', 'tool' => 'calculate_sum', 'args' => ['a' => 1, 'b' => 2]],
        ]],
    ]);

    $run = app(GraphRunner::class)->run($sums);

    expect($run->outputs['otra']['iterations'])->toBe(3)
        ->and(array_column($run->steps, 'path'))->toBe(['otra[0].s', 'otra[1].s', 'otra[2].s']);
});

it('ends early on a stop step whose condition holds', function () {
    $this->gmail->searchHandler = fn (): array => [];

    $run = app(GraphRunner::class)->run(graph([
        ['id' => 'buscar', 'tool' => 'buscar_correos', 'args' => ['query' => 'x']],
        ['id' => 'nada', 'stop' => 'No hay emails nuevos.', 'when' => ['empty' => '{{buscar.messages}}']],
        ['id' => 'leer', 'tool' => 'leer_correo', 'args' => ['message_id' => '{{buscar.messages.0.id}}']],
    ]));

    expect($run->status)->toBe(RunResult::STOPPED)
        ->and($run->message)->toBe('No hay emails nuevos.')
        ->and($run->steps)->toHaveCount(1);
});

it('fails at the step whose reference has no value, saying why', function () {
    $this->gmail->searchHandler = fn (): array => [];

    $run = app(GraphRunner::class)->run(graph([
        ['id' => 'buscar', 'tool' => 'buscar_correos', 'args' => ['query' => 'x']],
        ['id' => 'leer', 'tool' => 'leer_correo', 'args' => ['message_id' => '{{buscar.messages.0.id}}']],
    ]));

    expect($run->status)->toBe(RunResult::FAILED)
        ->and($run->failure['id'])->toBe('leer')
        ->and($run->failure['error'])->toBe('reference_failed');
});

it('dry-runs: reads run for real, writes are only described', function () {
    $run = GraphRunner::dry(app(ToolRegistry::class))->run(graph([
        ['id' => 'buscar', 'tool' => 'buscar_correos', 'args' => ['query' => 'x']],
        ['id' => 'apuntar', 'tool' => 'crear_evento', 'args' => ['titulo' => 'Revisar {{param.tienda}}', 'inicio' => '{{date:today+1 21:00}}']],
    ]), ['tienda' => 'Amazon']);

    expect($run->status)->toBe(RunResult::DONE)
        ->and(array_column($run->steps, 'mode'))->toBe(['ran', 'simulated'])
        ->and($run->steps[1]['description'])->toContain('Revisar Amazon')
        ->and($this->writer->created)->toBe([]);
});

it('describes a graph in plain Spanish', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-30 10:00', config('app.assistant_timezone')));

    $lines = GraphDescriber::lines(graph([
        ['id' => 'buscar', 'tool' => 'buscar_correos', 'args' => ['query' => 'from:{{param.tienda}}']],
        ['id' => 'nada', 'stop' => 'No hay nada.', 'when' => ['empty' => '{{buscar.messages}}']],
        ['id' => 'cada', 'foreach' => '{{buscar.messages}}', 'as' => 'm', 'max' => 5, 'steps' => [
            ['id' => 'leer', 'tool' => 'leer_correo', 'args' => ['message_id' => '{{m.id}}']],
        ]],
        ['id' => 'dia', 'tool' => 'listar_eventos_calendario', 'args' => ['desde' => '{{date:today+1}}', 'hasta' => '{{date:today+1 23:59}}']],
    ]), ['tienda' => 'amazon.com'], app(ToolRegistry::class));

    expect($lines)->toBe([
        'Buscar emails: from:amazon.com',
        'Si «messages de buscar» está vacío: terminar y decir: «No hay nada.»',
        'Para cada uno de «messages de buscar» (como mucho 5):',
        '  Leer un email',
        'Ver tu calendario del 2026-12-01 al 2026-12-01T23:59',
    ]);
    CarbonImmutable::setTestNow();
});

it('turns a recorded turn into a graph that references results and relative dates', function () {
    config(['app.assistant_timezone' => 'Europe/Madrid']);

    $recorded = RecordedTurn::toGraph([
        ['tool' => 'buscar_correos', 'arguments' => ['query' => 'from:amazon.com', 'max_results' => 3], 'result' => ['messages' => [['id' => '18c2f9a7', 'subject' => 'x']]]],
        ['tool' => 'leer_correo', 'arguments' => ['message_id' => '18c2f9a7'], 'result' => ['body' => '…']],
        ['tool' => 'listar_eventos_calendario', 'arguments' => ['desde' => '2026-12-01T00:00:00+01:00', 'hasta' => '2026-12-01T23:59:59+01:00']],
    ], ['tienda' => 'amazon.com'], CarbonImmutable::parse('2026-11-30 10:00', 'Europe/Madrid'));

    expect($recorded['missing'])->toBe([])
        ->and($recorded['graph']['steps'][0]['args'])->toBe(['query' => 'from:{{param.tienda}}', 'max_results' => 3])
        ->and($recorded['graph']['steps'][1]['args'])->toBe(['message_id' => '{{paso1.messages.0.id}}'])
        ->and($recorded['graph']['steps'][2]['args'])->toBe([
            'desde' => '{{date:today+1 00:00:00|Y-m-d\TH:i:sP}}',
            'hasta' => '{{date:today+1 23:59:59|Y-m-d\TH:i:sP}}',
        ])
        ->and(app(GraphValidator::class)->validate($recorded['graph'], ['tienda']))->toBe(['problems' => [], 'warnings' => []]);
});

it('binds free text from a result only into read-only steps', function () {
    $steps = [
        ['tool' => 'buscar_correos', 'arguments' => ['query' => 'x'], 'result' => ['messages' => [['id' => 'm1', 'subject' => 'Cena con Ana']]]],
        ['tool' => 'crear_evento', 'arguments' => ['titulo' => 'Cena con Ana', 'inicio' => '2027-06-01T21:00']],
        ['tool' => 'buscar_web', 'arguments' => ['consulta' => 'Cena con Ana']],
    ];
    $readOnly = fn (string $tool): bool => $tool !== 'crear_evento';

    $graph = RecordedTurn::toGraph($steps, [], CarbonImmutable::now(), $readOnly)['graph'];

    expect($graph['steps'][1]['args']['titulo'])->toBe('Cena con Ana')
        ->and($graph['steps'][2]['args']['consulta'])->toBe('{{paso1.messages.0.subject}}');
});

it('reports a parameter whose value no argument contains', function () {
    $recorded = RecordedTurn::toGraph([['tool' => 'buscar_web', 'arguments' => ['consulta' => 'Turing']]], ['tema' => 'Lovelace'], CarbonImmutable::now());

    expect($recorded['missing'])->toBe(['tema']);
});
