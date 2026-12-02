<?php

use App\Models\PendingAction;
use App\Models\User;
use App\Models\Workflow;
use App\Services\Google\CalendarEventsWriter;
use App\Services\Ollama\EmbeddingProvider;
use App\Services\Push\PushChannel;
use App\Tools\Contracts\HasExampleArguments;
use App\Tools\ToolArguments;
use App\Tools\ToolRegistry;
use App\Workflows\WorkflowTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeCalendarEventsWriter;
use Tests\Support\FakeEmbeddingProvider;
use Tests\Support\FakePushChannel;

beforeEach(function () {
    User::factory()->create();
    $this->app->bind(EmbeddingProvider::class, FakeEmbeddingProvider::class);
    $this->writer = new FakeCalendarEventsWriter;
    app()->instance(CalendarEventsWriter::class, $this->writer);
    $this->push = new FakePushChannel;
    app()->instance(PushChannel::class, $this->push);
});

it('lists every registered tool with its schema and effect', function () {
    $response = $this->getJson('/tools')->assertOk();

    $tools = collect($response->json('tools'))->keyBy('name');

    expect($tools)->toHaveKeys(['get_current_time', 'calculate_sum', 'crear_evento', 'guardar_nota'])
        ->and($tools['calculate_sum']['schema']['required'])->toBe(['a', 'b'])
        ->and($tools['get_current_time']['effect'])->toBe('read')
        ->and($tools['crear_evento']['effect'])->toBe('external');
});

it('lists example arguments for tools that take them', function () {
    $tools = collect($this->getJson('/tools')->assertOk()->json('tools'))->keyBy('name');

    expect($tools['calculate_sum']['example'])->toBe(['a' => 1234, 'b' => 5678])
        ->and($tools['get_current_time']['example'])->toBeNull()
        ->and($tools['leer_correo']['example'])->toBeNull(); // needs a real message id
});

it('keeps every example valid against its own schema', function () {
    $tools = array_filter(app(ToolRegistry::class)->all(), fn ($tool) => $tool instanceof HasExampleArguments);

    expect($tools)->not->toBeEmpty();

    foreach ($tools as $tool) {
        $example = $tool->exampleArguments();
        $properties = array_keys($tool->schema()['properties'] ?? []);

        expect(ToolArguments::validate($tool->schema(), $example))->toBe([], "{$tool->name()} example breaks its schema")
            ->and(array_diff(array_keys($example), $properties))->toBe([], "{$tool->name()} example has keys outside its schema");
    }
});

it('runs a tool directly and times it', function () {
    $this->postJson('/tools/calculate_sum', ['arguments' => ['a' => 2, 'b' => 3]])
        ->assertOk()
        ->assertJsonPath('name', 'calculate_sum')
        ->assertJsonPath('effect', 'read')
        ->assertJsonStructure(['result' => ['sum'], 'duration_ms']);
});

it('accepts an empty arguments object for zero-arg tools', function () {
    $this->postJson('/tools/get_current_time', ['arguments' => (object) []])
        ->assertOk()
        ->assertJsonStructure(['result' => ['iso_datetime']]);
});

it('rejects arguments that break the schema, like the orchestrator does', function () {
    $this->postJson('/tools/calculate_sum', ['arguments' => ['a' => 'two']])
        ->assertStatus(422)
        ->assertJsonPath('error', 'invalid_arguments')
        ->assertJsonFragment(['Missing required argument [b].']);
});

it('returns 404 for an unknown tool', function () {
    $this->postJson('/tools/nope', ['arguments' => []])
        ->assertNotFound()
        ->assertJsonPath('error', 'unknown_tool');
});

it('still stops external tools at the approval gate', function () {
    $this->postJson('/tools/crear_evento', ['arguments' => ['titulo' => 'Cena', 'inicio' => '2026-12-05T21:00']])
        ->assertOk()
        ->assertJsonPath('result.status', 'pending_approval');

    expect($this->writer->created)->toBe([])
        ->and(PendingAction::query()->sole()->session_id)->toBe('lab-tools')
        ->and($this->push->sent)->toHaveCount(1);
});

it('offers the model only the enabled tools in a chat turn', function () {
    config(['brain.driver' => 'ollama', 'ollama.base_url' => 'http://ollama.test']);
    Http::fake(['*/api/chat' => Http::response(['message' => ['role' => 'assistant', 'content' => 'Hola.']])]);

    $this->postJson('/chat', ['message' => 'Hola', 'tools' => ['calculate_sum']])->assertOk();

    Http::assertSent(function (Request $request): bool {
        $names = array_column(array_column($request['tools'] ?? [], 'function'), 'name');

        return $names === ['calculate_sum'];
    });
});

it('offers no tools when the allow-list is empty', function () {
    config(['brain.driver' => 'ollama', 'ollama.base_url' => 'http://ollama.test']);
    Http::fake(['*/api/chat' => Http::response(['message' => ['role' => 'assistant', 'content' => 'Hola.']])]);

    $this->postJson('/chat', ['message' => 'Hola', 'tools' => []])->assertOk();

    Http::assertSent(fn (Request $request): bool => ($request['tools'] ?? []) === []);
});

it('refuses a call to a disabled tool and tells the model', function () {
    config(['brain.driver' => 'ollama', 'ollama.base_url' => 'http://ollama.test']);
    Http::fake(['*/api/chat' => Http::sequence([
        ['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [
            ['function' => ['name' => 'calculate_sum', 'arguments' => ['a' => 1, 'b' => 2]]],
        ]]],
        ['message' => ['role' => 'assistant', 'content' => 'No puedo sumar ahora.']],
    ])]);

    $this->postJson('/chat', ['message' => 'Suma 1 y 2', 'tools' => ['get_current_time']])
        ->assertOk()
        ->assertJsonPath('tool_calls.0.name', 'calculate_sum')
        ->assertJsonPath('tool_calls.0.result.error', 'tool_disabled');
});

it('uses the saved values as the example for a workflow tool', function () {
    $workflow = new Workflow([
        'name' => 'tiempo_a_oficina',
        'description' => 'Cuánto tardo a un sitio',
        'parameters' => [['name' => 'destino', 'description' => 'p. ej. Oficina']],
        'steps' => [['tool' => 'planificar_ruta', 'arguments' => ['destino' => '{{destino}}']]],
    ]);

    expect((new WorkflowTool($workflow))->exampleArguments())->toBe(['destino' => 'Oficina']);
});

it('refuses a non-JSON tool run, so a web page cannot post a form to it', function () {
    $this->post('/tools/recordar_preferencia', ['arguments' => ['preferencia' => 'prueba']])
        ->assertStatus(415)
        ->assertJson(['error' => 'json_required']);
});

it('refuses requests for an unknown host', function () {
    $this->postJson('http://evil.example/tools/get_current_time', ['arguments' => (object) []])
        ->assertForbidden();
});

it('refuses a text/plain body that only mentions json', function () {
    $this->call('POST', '/tools/recordar_preferencia', [], [], [], ['CONTENT_TYPE' => 'text/plain; x=/json'], '{"arguments":{"preferencia":"prueba"}}')
        ->assertStatus(415);
});

it('refuses a request the browser marks as cross-site', function () {
    $this->withHeader('Sec-Fetch-Site', 'cross-site')
        ->postJson('/tools/get_current_time', ['arguments' => (object) []])
        ->assertForbidden();
});
