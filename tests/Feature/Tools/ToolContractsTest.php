<?php

use App\Models\TrackedPackage;
use App\Models\User;
use App\Services\Gmail\GmailMessagesReader;
use App\Services\Google\CalendarEventsReader;
use App\Services\Google\CalendarEventsWriter;
use App\Services\Ollama\EmbeddingProvider;
use App\Services\Opencode\OpencodeStatusReader;
use App\Services\Web\WebKnowledgeReader;
use App\Tools\Contracts\DescribesCall;
use App\Tools\Contracts\DescribesOutput;
use App\Tools\Contracts\Tool;
use App\Tools\Schema;
use App\Tools\ToolDryRun;
use App\Tools\ToolRegistry;
use Tests\Support\FakeCalendarEventsReader;
use Tests\Support\FakeCalendarEventsWriter;
use Tests\Support\FakeEmbeddingProvider;
use Tests\Support\FakeGmailMessagesReader;
use Tests\Support\FakeWebKnowledgeReader;

/**
 * Every tool says what it returns (DescribesOutput) and what a call does in
 * plain words (DescribesCall). Workflows depend on both: the output schema
 * wires and checks references between steps, describe() is what the user
 * approves. Real outputs are checked against the declared schema here.
 */
beforeEach(function () {
    User::factory()->create();

    $gmail = new FakeGmailMessagesReader;
    $gmail->searchHandler = fn (): array => [['id' => 'm1', 'subject' => 'Tu pedido', 'from' => 'amazon', 'snippet' => '…', 'date' => null]];
    $gmail->getHandler = fn (): array => ['subject' => 'Tu pedido', 'from' => 'amazon', 'date' => null, 'body' => 'Hola'];
    app()->instance(GmailMessagesReader::class, $gmail);

    $calendar = new FakeCalendarEventsReader;
    $calendar->handler = fn (): array => [['id' => 'g1', 'title' => 'Cena', 'start' => '2026-12-04T21:00:00+01:00', 'end' => null, 'all_day' => false, 'location' => null]];
    app()->instance(CalendarEventsReader::class, $calendar);

    $web = new FakeWebKnowledgeReader;
    $web->searchHandler = fn (): array => ['title' => 'Alan Turing', 'abstract' => 'Matemático', 'url' => 'https://example.test'];
    app()->instance(WebKnowledgeReader::class, $web);

    app()->instance(OpencodeStatusReader::class, new class implements OpencodeStatusReader
    {
        public function status(?string $sessionId = null): array
        {
            return [['id' => 's1', 'title' => 'Refactor', 'status' => 'busy', 'last_activity' => null, 'summary' => 'Tests']];
        }
    });

    $this->writer = new FakeCalendarEventsWriter;
    app()->instance(CalendarEventsWriter::class, $this->writer);
    $this->app->bind(EmbeddingProvider::class, FakeEmbeddingProvider::class);
});

it('gives every registered tool an output schema and a description of its calls', function () {
    $missing = array_values(array_map(
        fn (Tool $tool): string => $tool->name(),
        array_filter(app(ToolRegistry::class)->all(), fn (Tool $tool): bool => ! $tool instanceof DescribesOutput || ! $tool instanceof DescribesCall),
    ));

    expect($missing)->toBe([]);
});

it('declares output schemas as objects', function () {
    foreach (app(ToolRegistry::class)->all() as $tool) {
        expect(Schema::types($tool->outputSchema()))->toBe(['object'], $tool->name());
    }
});

it('returns what each tool declares', function (string $name, array $args) {
    $tool = app(ToolRegistry::class)->get($name);
    $result = $tool->execute($args);

    expect($result)->not->toHaveKey('error')
        ->and(Schema::validate($result, $tool->outputSchema()))->toBe([]);
})->with([
    ['buscar_correos', ['query' => 'from:amazon.com']],
    ['leer_correo', ['message_id' => 'm1']],
    ['listar_eventos_calendario', ['desde' => '2026-12-01T00:00:00+01:00', 'hasta' => '2026-12-07T23:59:59+01:00']],
    ['buscar_web', ['consulta' => 'Alan Turing']],
    ['buscar_notas', ['tema' => 'docker']],
    ['recordar_preferencia', ['preferencia' => 'Prueba: no me gusta el picante']],
    ['consultar_estado_opencode', []],
    ['donde_estuve', ['desde' => '2026-11-01']],
    ['calculate_sum', ['a' => 2, 'b' => 3]],
    ['get_current_time', []],
    ['get_weather_mock', ['city' => 'Madrid']],
]);

it('describes calls in plain words', function () {
    $registry = app(ToolRegistry::class);

    expect($registry->get('buscar_correos')->describe(['query' => 'from:amazon.com']))->toBe('Buscar emails: from:amazon.com')
        ->and($registry->get('planificar_ruta')->describe(['destino' => 'Oficina', 'llegar_a' => '2026-12-01T09:00']))->toBe('Calcular cuánto se tarda en llegar a Oficina para llegar a las 09:00');
});

it('runs read-only tools for real in a dry run', function () {
    $run = ToolDryRun::run(app(ToolRegistry::class)->get('buscar_web'), ['consulta' => 'Alan Turing']);

    expect($run['mode'])->toBe(ToolDryRun::RAN)
        ->and($run['result']['title'])->toBe('Alan Turing')
        ->and($run['description'])->toBe('Buscar en internet: Alan Turing');
});

it('only validates and describes effect tools in a dry run', function () {
    $run = ToolDryRun::run(app(ToolRegistry::class)->get('crear_evento'), ['titulo' => 'Prueba', 'inicio' => '2026-12-04T21:00']);

    expect($run['mode'])->toBe(ToolDryRun::SIMULATED)
        ->and($run['result'])->toBe([])
        ->and($run['description'])->toContain('Prueba')
        ->and($this->writer->created)->toBe([]);
});

it('does not save a package in a dry run of extraer_tracking_amazon', function () {
    $run = ToolDryRun::run(app(ToolRegistry::class)->get('extraer_tracking_amazon'), ['message_id' => 'm1']);

    expect($run['mode'])->toBe(ToolDryRun::SIMULATED)
        ->and(TrackedPackage::query()->count())->toBe(0);
});

it('reports invalid arguments in a dry run without running anything', function () {
    $run = ToolDryRun::run(app(ToolRegistry::class)->get('crear_evento'), ['titulo' => 'Prueba']);

    expect($run['result']['error'])->toBe('invalid_arguments')
        ->and($this->writer->created)->toBe([]);
});

it('surfaces an effect tool own validation in a dry run', function () {
    $run = ToolDryRun::run(app(ToolRegistry::class)->get('crear_evento'), ['titulo' => 'Prueba', 'inicio' => 'mañana']);

    expect($run['result']['error'])->toBe('execution_failed')
        ->and($run['result']['message'])->not->toContain('Array to string');
});
