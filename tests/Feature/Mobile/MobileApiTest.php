<?php

use App\Models\Device;
use App\Models\DevicePairing;
use App\Models\User;
use App\Services\Devices\DevicePairingService;
use App\Services\Ollama\EmbeddingProvider;
use App\Services\Speech\TextToSpeech;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeEmbeddingProvider;
use Tests\Support\FakeTextToSpeech;

/**
 * The Android apps reach Skynet under /mobile: a one-time code from
 * `device:pair` buys a device token, and every other route needs that token
 * with the right scope.
 */
beforeEach(function () {
    $this->owner = User::create(['name' => 'Tester', 'email' => 'tester@example.com']);
    $this->pairing = app(DevicePairingService::class);
});

/** Pair a device and return its token. */
function pairDevice(array $scopes = [Device::SCOPE_CHAT]): string
{
    $code = app(DevicePairingService::class)->start(User::query()->firstOrFail(), 'Pixel', $scopes);

    return (string) test()->postJson('/mobile/pair', ['code' => $code->code])->assertCreated()->json('token');
}

it('trades a pairing code for a device token once', function () {
    $code = $this->pairing->start($this->owner, 'Pixel', [Device::SCOPE_CHAT, Device::SCOPE_LAB]);

    $response = $this->postJson('/mobile/pair', ['code' => $code->code, 'device_name' => 'Pixel 9']);

    $response->assertCreated()
        ->assertJsonPath('device.name', 'Pixel 9')
        ->assertJsonPath('device.scopes', ['chat', 'lab']);
    expect($response->json('token'))->toBeString()->toHaveLength(64);

    $this->postJson('/mobile/pair', ['code' => $code->code])
        ->assertStatus(422)
        ->assertJsonPath('error', 'invalid_pairing_code');
});

it('stores only hashes of codes and tokens', function () {
    $code = $this->pairing->start($this->owner, 'Pixel', [Device::SCOPE_CHAT]);
    $token = $this->postJson('/mobile/pair', ['code' => $code->code])->json('token');

    expect(DevicePairing::query()->where('code_hash', $code->code)->exists())->toBeFalse()
        ->and(Device::query()->where('token_hash', $token)->exists())->toBeFalse()
        ->and(Device::query()->firstOrFail()->token_hash)->toBe(hash('sha256', $token));
});

it('refuses expired and unknown codes', function () {
    $code = $this->pairing->start($this->owner, 'Pixel', [Device::SCOPE_CHAT], ttlMinutes: 5);

    $this->travel(6)->minutes();

    $this->postJson('/mobile/pair', ['code' => $code->code])->assertStatus(422);
    $this->postJson('/mobile/pair', ['code' => 'not-a-code'])->assertStatus(422);
    expect(Device::query()->count())->toBe(0);
});

it('puts the public URL and the code in the QR link', function () {
    config(['mobile.public_url' => 'https://pc.tailnet.ts.net:8446/']);

    $code = $this->pairing->start($this->owner, 'Pixel', [Device::SCOPE_CHAT]);

    parse_str((string) parse_url($code->uri(), PHP_URL_QUERY), $query);
    expect($code->uri())->toStartWith('skynet://pair?')
        ->and($query)->toBe(['url' => 'https://pc.tailnet.ts.net:8446/mobile', 'code' => $code->code]);
});

it('requires a device token on the mobile routes', function (string $method, string $uri) {
    $this->json($method, $uri)->assertUnauthorized()->assertJsonPath('error', 'unauthenticated');
    $this->json($method, $uri, [], ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
})->with([
    ['GET', '/mobile/me'],
    ['DELETE', '/mobile/me'],
    ['POST', '/mobile/chat'],
    ['GET', '/mobile/chat/history'],
    ['POST', '/mobile/tts'],
    ['GET', '/mobile/tools'],
    ['POST', '/mobile/tools/buscar_notas'],
]);

it('tells the app who the token belongs to', function () {
    $token = pairDevice();

    $this->getJson('/mobile/me', ['Authorization' => "Bearer {$token}"])
        ->assertOk()
        ->assertJsonPath('device.name', 'Pixel')
        ->assertJsonPath('device.scopes', ['chat'])
        ->assertJsonPath('server.name', config('app.name'));

    expect(Device::query()->firstOrFail()->last_seen_at)->not->toBeNull();
});

it('chats through the same orchestrator as the web app', function () {
    $this->app->bind(EmbeddingProvider::class, FakeEmbeddingProvider::class);
    config(['ollama.base_url' => 'http://ollama.test']);
    Http::fake(['http://ollama.test/api/chat' => Http::response(['message' => ['role' => 'assistant', 'content' => 'Hola desde el PC.']])]);
    $token = pairDevice();

    $this->postJson('/mobile/chat', ['message' => 'Hola', 'session_id' => 'phone'], ['Authorization' => "Bearer {$token}"])
        ->assertOk()
        ->assertJsonPath('reply', 'Hola desde el PC.')
        ->assertJsonPath('session_id', 'phone');

    $this->getJson('/mobile/chat/history?session_id=phone', ['Authorization' => "Bearer {$token}"])
        ->assertOk()
        ->assertJsonPath('history.1.content', 'Hola desde el PC.');
});

it('speaks replies for the phone', function () {
    $this->app->instance(TextToSpeech::class, new FakeTextToSpeech);
    $token = pairDevice();

    $this->postJson('/mobile/tts', ['text' => 'Hola'], ['Authorization' => "Bearer {$token}"])
        ->assertOk()
        ->assertHeader('Content-Type', 'audio/wav');
});

it('keeps the lab routes for devices paired with --lab', function () {
    $chatOnly = pairDevice([Device::SCOPE_CHAT]);
    $lab = pairDevice([Device::SCOPE_CHAT, Device::SCOPE_LAB]);

    $this->getJson('/mobile/tools', ['Authorization' => "Bearer {$chatOnly}"])
        ->assertForbidden()
        ->assertJsonPath('error', 'forbidden_scope');

    $this->getJson('/mobile/tools', ['Authorization' => "Bearer {$lab}"])
        ->assertOk()
        ->assertJsonStructure(['tools' => [['name', 'description', 'schema', 'effect']]]);
});

it('stops accepting a revoked token', function () {
    $token = pairDevice();

    $this->artisan('device:revoke', ['id' => Device::query()->firstOrFail()->id])->assertSuccessful();

    $this->getJson('/mobile/me', ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
    expect(Device::query()->count())->toBe(1);
});

it('lets a phone revoke its own token when it unpairs', function () {
    $token = pairDevice();
    $other = pairDevice();

    $this->deleteJson('/mobile/me', [], ['Authorization' => "Bearer {$token}"])->assertNoContent();

    $this->getJson('/mobile/me', ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
    $this->getJson('/mobile/me', ['Authorization' => "Bearer {$other}"])->assertOk();
});

it('never deletes devices', function () {
    pairDevice();

    expect(fn () => Device::query()->firstOrFail()->delete())->toThrow(LogicException::class);
});
