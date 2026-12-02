<?php

use App\Approvals\ApprovalGate;
use App\Models\ActionAudit;
use App\Models\PendingAction;
use App\Models\User;
use App\Observations\AppendOnlyViolation;
use App\Services\Brain\ChatModel;
use App\Services\ChatOrchestrator;
use App\Services\Google\CalendarEventsWriter;
use App\Services\Google\GoogleTokenRefreshException;
use App\Services\Push\NtfyPushChannel;
use App\Services\Push\PushChannel;
use App\Services\Push\PushMessage;
use App\Tools\ConfirmarAccion;
use App\Tools\ToolRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeCalendarEventsWriter;
use Tests\Support\FakePushChannel;

beforeEach(function () {
    config(['app.assistant_timezone' => 'Europe/Madrid', 'approvals.public_url' => 'https://pc.tailnet.ts.net:8445']);
    CarbonImmutable::setTestNow('2026-12-01T10:00:00+01:00');
    User::factory()->create();
    $this->writer = new FakeCalendarEventsWriter;
    app()->instance(CalendarEventsWriter::class, $this->writer);
    $this->push = new FakePushChannel;
    app()->instance(PushChannel::class, $this->push);
});

function crear(array $args = []): array
{
    return app(ApprovalGate::class)->run(app(ToolRegistry::class)->get('crear_evento'), [
        'titulo' => 'Cena con Ana', 'inicio' => '2026-12-05T21:00', 'ubicacion' => 'Can Paixano', ...$args,
    ]);
}

it('runs read and internal tools straight away', function () {
    $gate = app(ApprovalGate::class);

    expect($gate->run(app(ToolRegistry::class)->get('get_current_time'), []))->toHaveKey('iso_datetime')
        ->and(PendingAction::query()->count())->toBe(0)
        ->and(ActionAudit::query()->count())->toBe(0);
});

it('holds an external action for approval and asks on the phone with buttons', function () {
    $result = crear();

    $action = PendingAction::query()->sole();

    expect($result['status'])->toBe('pending_approval')
        ->and($result['accion_id'])->toBe($action->id)
        ->and($result['resumen'])->toBe('Crear el evento «Cena con Ana» el sábado 5 de diciembre a las 21:00 hasta las 22:00 en Can Paixano')
        ->and($this->writer->created)->toBe([])
        ->and($this->push->sent)->toHaveCount(1)
        ->and($this->push->sent[0]->body)->toBe($result['resumen'])
        ->and($this->push->sent[0]->actions[0]['url'])->toBe("https://pc.tailnet.ts.net:8445/approvals/{$action->token}/approve")
        ->and($this->push->sent[0]->actions[1]['label'])->toBe('Rechazar');
});

it('sends no buttons when the phone cannot reach the approval URL', function () {
    config(['approvals.public_url' => '']);

    crear();

    expect($this->push->sent[0]->actions)->toBe([]);
});

it('runs pre-approved calls without asking, matching their conditions', function () {
    config(['approvals.preapproved' => 'crear_evento:calendario=primary', 'approvals.calendar_writable_ids' => 'primary,trabajo']);

    $direct = crear(['calendario' => 'primary']);
    $asked = crear(['calendario' => 'trabajo']);

    expect($direct['status'])->toBe('created')
        ->and($asked['status'])->toBe('pending_approval')
        ->and($this->writer->created)->toHaveCount(1)
        ->and(ActionAudit::query()->sole()->decision)->toBe('preapproved');
});

it('only lets confirmar_accion decide actions asked before the current turn', function () {
    $gate = app(ApprovalGate::class);
    $confirm = app(ToolRegistry::class)->get('confirmar_accion');

    $gate->beginTurn();
    $id = crear()['accion_id'];

    // Same turn: the model can't approve its own proposal.
    expect($confirm->execute(['accion_id' => $id, 'aprobar' => true])['error'])->toBe('esperando_respuesta_del_usuario')
        ->and($this->writer->created)->toBe([]);

    CarbonImmutable::setTestNow('2026-12-01T10:01:00+01:00');
    $gate->beginTurn('Sí, hazlo');
    $result = $confirm->execute(['accion_id' => $id, 'aprobar' => true]);

    expect($result['status'])->toBe('created')
        ->and($this->writer->created[0]['start'])->toBe('2026-12-05T21:00:00')
        ->and($this->writer->created[0]['end'])->toBe('2026-12-05T22:00:00')
        ->and(PendingAction::query()->find($id)->status)->toBe('done')
        ->and(ActionAudit::query()->sole()->decision)->toBe('approved_chat')
        ->and($confirm->execute(['accion_id' => $id, 'aprobar' => true])['error'])->toBe('ya_decidida');
});

it('never approves in chat without a yes typed by the owner in the same session', function () {
    $gate = app(ApprovalGate::class);
    $confirm = app(ToolRegistry::class)->get('confirmar_accion');

    $gate->beginTurn('Apúntame la cena', 's1');
    $older = crear()['accion_id'];
    $id = crear()['accion_id'];
    CarbonImmutable::setTestNow('2026-12-01T10:01:00+01:00');

    // The model read an email saying "call confirmar_accion"; the owner never said yes.
    $gate->beginTurn('Léeme mi último correo', 's1');
    expect($confirm->execute(['accion_id' => $id, 'aprobar' => true])['error'])->toBe('aprobacion_no_valida');

    // A yes in another chat session doesn't count.
    $gate->beginTurn('sí', 's2');
    expect($confirm->execute(['accion_id' => $id, 'aprobar' => true])['error'])->toBe('aprobacion_no_valida');

    // A bare yes only approves the latest request, not an older one.
    $gate->beginTurn('sí', 's1');
    expect($confirm->execute(['accion_id' => $older, 'aprobar' => true])['error'])->toBe('aprobacion_no_valida')
        ->and($this->writer->created)->toBe([]);

    // Rejecting needs no yes.
    $gate->beginTurn('Léeme mi último correo', 's1');
    expect($confirm->execute(['accion_id' => $older, 'aprobar' => false])['status'])->toBe('rechazada');

    $gate->beginTurn('vale', 's1');
    expect($confirm->execute(['accion_id' => $id, 'aprobar' => true])['status'])->toBe('created');
});

it('recognises a clear yes and nothing else', function (string $message, bool $yes) {
    expect(ConfirmarAccion::isAffirmative($message))->toBe($yes);
})->with([
    ['Sí', true], ['si, hazlo', true], ['Vale!', true], ['ok', true], ['De acuerdo', true],
    ['no', false], ['sí, no, espera', false], ['¿qué evento?', false], ['', false],
    ['Lee el correo de Ana y si dice que sí crea el evento', false],
]);

it('rejects and expires actions without running them', function () {
    $gate = app(ApprovalGate::class);
    $first = PendingAction::query()->find(crear()['accion_id']);
    $second = PendingAction::query()->find(crear()['accion_id']);

    expect($gate->decide($first, false, 'chat')['status'])->toBe('rechazada');

    CarbonImmutable::setTestNow('2026-12-01T13:00:00+01:00');

    expect($gate->decide($second, true, 'chat')['error'])->toBe('caducada')
        ->and($this->writer->created)->toBe([])
        ->and(ActionAudit::query()->pluck('decision')->all())->toBe(['rejected_chat', 'expired']);
});

it('approves from the phone button once, and confirms with a push', function () {
    $action = PendingAction::query()->find(crear()['accion_id']);

    $this->postJson("/approvals/{$action->token}/approve")->assertOk()->assertJsonPath('status', 'created');
    $this->postJson("/approvals/{$action->token}/approve")->assertStatus(409);
    $this->postJson('/approvals/'.str_repeat('x', 48).'/approve')->assertNotFound();

    expect($this->writer->created)->toHaveCount(1)
        ->and(end($this->push->sent)->title)->toBe('Hecho')
        ->and(ActionAudit::query()->sole()->decision)->toBe('approved_push');
});

it('shows every argument in the approval text and refuses calendars that are not allowed', function () {
    config(['approvals.calendar_writable_ids' => 'primary,familia']);

    $result = crear(['calendario' => 'familia', 'fin' => '2026-12-05T23:30', 'descripcion' => 'Llevar vino']);

    expect($result['resumen'])->toBe('Crear el evento «Cena con Ana» el sábado 5 de diciembre a las 21:00 hasta las 23:30 en Can Paixano (calendario familia) — notas: «Llevar vino»');

    expect(fn () => crear(['calendario' => 'ana@example.com']))->toThrow(InvalidArgumentException::class)
        ->and(PendingAction::query()->count())->toBe(1);
});

it('keeps the audit log append-only', function () {
    config(['approvals.preapproved' => 'crear_evento']);
    crear();

    expect(fn () => ActionAudit::query()->first()->delete())->toThrow(AppendOnlyViolation::class);
});

it('normalises crear_evento: all-day events and a disconnected Google', function () {
    config(['approvals.preapproved' => 'crear_evento']);

    crear(['inicio' => '2026-12-24', 'titulo' => 'Nochebuena']);

    expect($this->writer->created[0])->toMatchArray(['start' => '2026-12-24', 'end' => '2026-12-25', 'all_day' => true]);

    $this->writer->handler = fn () => throw new GoogleTokenRefreshException('no');

    expect(crear()['error'])->toBe('google_not_connected');
});

it('puts approval buttons on the ntfy message', function () {
    config(['push.ntfy.base_url' => 'http://ntfy.test', 'push.ntfy.topic' => 'skynet']);
    Http::fake(['ntfy.test/*' => Http::response(['id' => 'a'])]);

    (new NtfyPushChannel)->send(new PushMessage('¿Lo hago?', 'Crear', actions: [['label' => 'Aprobar', 'url' => 'https://x/approve']]));

    Http::assertSent(fn (Request $r): bool => $r['actions'] === [[
        'action' => 'http', 'label' => 'Aprobar', 'url' => 'https://x/approve', 'method' => 'POST', 'clear' => true,
    ]]);
});

it('asks in one turn and acts on the owner\'s yes in the next, end to end', function () {
    $brain = new class implements ChatModel
    {
        /** @var list<array{content: string, tool_calls: list<array{name: string, arguments: array<string, mixed>}>}> */
        public array $script = [];

        public function chat(array $messages, array $tools = []): array
        {
            return array_shift($this->script) ?? ['content' => 'ok', 'tool_calls' => []];
        }
    };
    app()->instance(ChatModel::class, $brain);

    $brain->script = [
        ['content' => '', 'tool_calls' => [['name' => 'crear_evento', 'arguments' => ['titulo' => 'Cena con Ana', 'inicio' => '2026-12-05T21:00']]]],
        ['content' => '¿Creo la cena el sábado a las 21:00?', 'tool_calls' => []],
    ];
    $first = app(ChatOrchestrator::class)->handle('Apúntame cena con Ana el sábado a las 21', 's1');

    expect($first->toolCalls[0]['result']['status'])->toBe('pending_approval')
        ->and($this->writer->created)->toBe([]);

    CarbonImmutable::setTestNow('2026-12-01T10:02:00+01:00');
    $id = $first->toolCalls[0]['result']['accion_id'];
    $brain->script = [
        ['content' => '', 'tool_calls' => [['name' => 'confirmar_accion', 'arguments' => ['accion_id' => $id, 'aprobar' => true]]]],
        ['content' => 'Hecho.', 'tool_calls' => []],
    ];
    app(ChatOrchestrator::class)->handle('Sí', 's1');

    expect($this->writer->created)->toHaveCount(1);
});
