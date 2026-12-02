<?php

use App\Workflows\Graph\Conditions;
use App\Workflows\Graph\References;
use App\Workflows\Graph\RefResolver;
use App\Workflows\Graph\UnresolvedReference;
use App\Workflows\Graph\WorkflowGraph;
use Carbon\CarbonImmutable;

$scope = [
    'param' => ['ciudad' => 'Girona'],
    'buscar' => ['messages' => [['id' => 'm1', 'subject' => 'Pedido'], ['id' => 'm2', 'subject' => 'Factura']]],
    'm' => ['id' => 'm2'],
];
$now = CarbonImmutable::parse('2026-11-30 10:00', 'Europe/Madrid');

it('keeps the type of a whole-string reference', function () use ($scope) {
    expect(RefResolver::fill('{{buscar.messages}}', $scope))->toHaveCount(2)
        ->and(RefResolver::fill('{{ buscar.messages.1.id }}', $scope))->toBe('m2');
});

it('inserts references inside text', function () use ($scope, $now) {
    expect(RefResolver::fill('El tiempo en {{param.ciudad}} el {{date:today+1}}', $scope, $now))->toBe('El tiempo en Girona el 2026-12-01')
        ->and(RefResolver::fill(['q' => 'subject:{{m.id}}', 'n' => 3], $scope))->toBe(['q' => 'subject:m2', 'n' => 3]);
});

it('fails on a missing step, field or index', function (string $reference) use ($scope) {
    expect(fn () => RefResolver::fill($reference, $scope))->toThrow(UnresolvedReference::class);
})->with(['{{leer.body}}', '{{buscar.nope}}', '{{buscar.messages.5.id}}', '{{date:mañana}}']);

it('parses references', function () {
    expect(References::parse('buscar.messages.0.id'))->toBe(['buscar', ['messages', '0', 'id']])
        ->and(References::parse('date:today+1 18:00|Y-m-d'))->toBe(['date', ['today+1 18:00|Y-m-d']])
        ->and(References::whole(' {{param.x}} '))->toBe('param.x')
        ->and(References::whole('a {{param.x}}'))->toBeNull();
});

it('evaluates conditions over run data', function () use ($scope) {
    expect(Conditions::holds(['not_empty' => '{{buscar.messages}}'], $scope))->toBeTrue()
        ->and(Conditions::holds(['empty' => '{{buscar.missing}}'], $scope))->toBeTrue()
        ->and(Conditions::holds(['eq' => ['{{m.id}}', 'M2']], $scope))->toBeTrue()
        ->and(Conditions::holds(['contains' => ['{{buscar.messages.1.subject}}', 'fact']], $scope))->toBeTrue()
        ->and(Conditions::holds(['all' => [['gt' => ['{{buscar.messages.0.id}}', 1]], ['ne' => ['{{m.id}}', 'm2']]]], $scope))->toBeFalse()
        ->and(Conditions::holds(['not' => ['empty' => '{{param.ciudad}}']], $scope))->toBeTrue();
});

it('reports malformed conditions', function () {
    expect(Conditions::shapeErrors(['eq' => 'x'], 'when'))->not->toBe([])
        ->and(Conditions::shapeErrors(['raro' => '{{a}}'], 'when')[0])->toContain('unknown operator')
        ->and(Conditions::shapeErrors(['gt' => ['{{a.b}}', 'mucho']], 'when'))->not->toBe([])
        ->and(Conditions::shapeErrors(['any' => [['empty' => '{{a.b}}']]], 'when'))->toBe([]);
});

it('converts legacy steps into a linear graph', function () {
    expect(WorkflowGraph::fromLegacy([['tool' => 'crear_evento', 'arguments' => ['titulo' => 'Cena', 'inicio' => '{{dia}}T21:00']]]))->toBe([
        'version' => 2,
        'steps' => [['id' => 'paso1', 'tool' => 'crear_evento', 'args' => ['titulo' => 'Cena', 'inicio' => '{{param.dia}}T21:00']]],
    ]);
});
