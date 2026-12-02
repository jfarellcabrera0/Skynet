<?php

use App\Approvals\Preapprovals;
use App\Http\Controllers\MobileSettingsController;
use App\Models\Device;
use App\Models\User;
use App\Services\Devices\DevicePairingService;
use App\Services\Ollama\EmbeddingProvider;
use App\Services\Push\PushChannel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\FakeEmbeddingProvider;
use Tests\Support\FakePushChannel;

/**
 * Ajustes from the phone: tool switches and pre-approvals, OwnTracks setup,
 * integration status.
 */
beforeEach(function () {
    $owner = User::create(['name' => 'Tester', 'email' => 'tester@example.com']);
    $code = app(DevicePairingService::class)->start($owner, 'Pixel', [Device::SCOPE_CHAT]);
    $this->auth = ['Authorization' => 'Bearer '.$this->postJson('/mobile/pair', ['code' => $code->code])->json('token')];
});

it('lists every tool with its effect and switches', function () {
    $tools = collect($this->getJson('/mobile/settings/tools', $this->auth)->assertOk()->json('tools'))->keyBy('name');

    expect($tools)->toHaveKey('crear_evento')
        ->and($tools['crear_evento'])->toMatchArray(['effect' => 'external', 'enabled' => true, 'preapproved' => false])
        ->and($tools['buscar_notas']['effect'])->toBe('read');
});

it('never offers a switched-off tool to the brain and refuses a call to it', function () {
    $this->app->bind(EmbeddingProvider::class, FakeEmbeddingProvider::class);
    config(['ollama.base_url' => 'http://ollama.test']);
    Http::fake(['http://ollama.test/api/chat' => Http::sequence()
        ->push(['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['function' => ['name' => 'buscar_notas', 'arguments' => ['consulta' => 'pan']]]]]])
        ->push(['message' => ['role' => 'assistant', 'content' => 'Está desactivada.']])]);

    $this->patchJson('/mobile/settings/tools/buscar_notas', ['enabled' => false], $this->auth)
        ->assertOk()
        ->assertJsonPath('tools.'.collect($this->getJson('/mobile/settings/tools', $this->auth)->json('tools'))->search(fn ($t) => $t['name'] === 'buscar_notas').'.enabled', false);

    $turn = $this->postJson('/mobile/chat', ['message' => 'Busca pan en mis notas'], $this->auth)->assertOk();

    expect($turn->json('tool_calls.0.result.error'))->toBe('tool_disabled');
    Http::assertSent(function (Request $request): bool {
        $offered = array_map(fn (array $tool): string => $tool['function']['name'], $request['tools'] ?? []);

        return ! in_array('buscar_notas', $offered, true);
    });
});

it('asks for a second confirmation before pre-approving, through a push', function () {
    $push = new FakePushChannel;
    $this->app->instance(PushChannel::class, $push);
    config(['push.driver' => 'ntfy', 'approvals.public_url' => 'https://pc.tailnet.ts.net:8445', 'approvals.preapproved' => 'otra_cosa']);

    // A device token alone doesn't switch the approval gate off.
    $this->patchJson('/mobile/settings/tools/crear_evento', ['preapproved' => true], $this->auth)
        ->assertStatus(202)
        ->assertJsonPath('confirmation', ['tool' => 'crear_evento', 'via' => 'push']);
    expect(Preapprovals::allows('crear_evento', ['calendario' => 'primary']))->toBeFalse();

    $approve = $push->sent[0]->actions[0]['url'];
    expect($approve)->toStartWith('https://pc.tailnet.ts.net:8445/approvals/preapproval/');

    $this->postJson(Str::after($approve, '8445'))->assertOk()->assertJsonPath('preapproved', true);
    expect(Preapprovals::allows('crear_evento', ['calendario' => 'primary']))->toBeTrue()
        ->and(Preapprovals::allows('otra_cosa', []))->toBeTrue();

    // The button works once.
    $this->postJson(Str::after($approve, '8445'))->assertNotFound();
});

it('lets the No button refuse, and turning a pre-approval off needs no confirmation', function () {
    $push = new FakePushChannel;
    $this->app->instance(PushChannel::class, $push);
    config(['push.driver' => 'ntfy', 'approvals.public_url' => 'https://pc.tailnet.ts.net:8445']);

    $this->patchJson('/mobile/settings/tools/crear_evento', ['preapproved' => true], $this->auth)->assertStatus(202);
    $this->postJson(Str::after($push->sent[0]->actions[1]['url'], '8445'))->assertOk()->assertJsonPath('preapproved', false);
    expect(Preapprovals::allows('crear_evento', []))->toBeFalse();

    $this->artisan('tool:preapprove', ['tool' => 'crear_evento'])->assertSuccessful();
    expect(Preapprovals::allows('crear_evento', []))->toBeTrue();

    $this->patchJson('/mobile/settings/tools/crear_evento', ['preapproved' => false], $this->auth)->assertOk();
    expect(Preapprovals::allows('crear_evento', []))->toBeFalse();
});

it('falls back to confirming on the PC when push is off', function () {
    config(['push.driver' => 'null']);

    $this->patchJson('/mobile/settings/tools/crear_evento', ['preapproved' => true], $this->auth)
        ->assertStatus(202)
        ->assertJsonPath('confirmation.via', 'pc');

    $this->artisan('tool:preapprove', ['tool' => 'buscar_notas'])->assertFailed();
    $this->artisan('tool:preapprove', ['tool' => 'crear_evento', '--revoke' => true])->assertSuccessful();
});

it('pre-approves external tools only', function () {
    $this->patchJson('/mobile/settings/tools/buscar_notas', ['preapproved' => true], $this->auth)
        ->assertUnprocessable()
        ->assertJsonPath('error', 'not_external');
    $this->patchJson('/mobile/settings/tools/no_existe', ['enabled' => false], $this->auth)->assertNotFound();
});

it('hands the phone a one-tap OwnTracks setup link', function () {
    config([
        'location.owntracks.username' => 'skynet',
        'location.owntracks.password' => 's3cret',
        'location.owntracks.public_url' => 'https://pc.tailnet.ts.net:8444/',
    ]);

    $response = $this->getJson('/mobile/settings/owntracks', $this->auth)->assertOk();

    expect($response->json('enabled'))->toBeTrue()
        ->and($response->json('url'))->toBe('https://pc.tailnet.ts.net:8444/ingest/owntracks');
    // parse_url() can't read owntracks:/// (no host), so split the query off.
    parse_str(Str::after((string) $response->json('config_link'), '?'), $query);
    $config = json_decode((string) base64_decode($query['inline'], true), true);
    expect($response->json('config_link'))->toStartWith('owntracks:///config?inline=')
        ->and($config)->toMatchArray(['_type' => 'configuration', 'mode' => 3, 'url' => 'https://pc.tailnet.ts.net:8444/ingest/owntracks', 'username' => 'skynet', 'password' => 's3cret', 'auth' => true]);
});

it('gives no OwnTracks link while ingestion is off', function () {
    config(['location.owntracks.password' => '', 'location.owntracks.public_url' => 'https://pc.tailnet.ts.net:8444']);

    $this->getJson('/mobile/settings/owntracks', $this->auth)
        ->assertOk()
        ->assertJsonPath('enabled', false)
        ->assertJsonPath('config_link', null);
});

it('reports every integration, with an ntfy subscribe link when push is on', function () {
    config(['push.driver' => 'ntfy', 'push.ntfy.public_url' => 'https://pc.tailnet.ts.net:8443', 'push.ntfy.topic' => 'skynet']);

    $items = collect($this->getJson('/mobile/settings/integrations', $this->auth)->assertOk()->json('integrations'))->keyBy('key');

    expect($items->keys()->all())->toContain('google', 'owntracks', 'push', 'approvals', 'routing', 'notes', 'opencode')
        ->and($items['google']['status'])->toBe('off')
        ->and($items['push']['action_link'])->toBe('ntfy://pc.tailnet.ts.net:8443/skynet');
});

it('builds the OwnTracks link with standard base64', function () {
    $link = MobileSettingsController::owntracksConfigLink('https://x/ingest/owntracks', 'u', 'p+/?');

    expect(base64_decode(rawurldecode(substr($link, strlen('owntracks:///config?inline='))), true))->toContain('"password":"p+/?"');
});

it('needs a device token for the settings', function () {
    $this->getJson('/mobile/settings/tools')->assertUnauthorized();
    $this->getJson('/mobile/settings/owntracks')->assertUnauthorized();
});
