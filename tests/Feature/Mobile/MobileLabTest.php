<?php

use App\Models\Device;
use App\Models\User;
use App\Services\Devices\DevicePairingService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * The Android test lab's model tabs go through /mobile/lab to the lab server,
 * for devices paired with --lab only.
 */
beforeEach(function () {
    config(['mobile.lab_url' => 'http://lab.test']);
    $owner = User::create(['name' => 'Tester', 'email' => 'tester@example.com']);
    $pair = function (array $scopes) use ($owner): array {
        $code = app(DevicePairingService::class)->start($owner, 'Pixel', $scopes);

        return ['Authorization' => 'Bearer '.$this->postJson('/mobile/pair', ['code' => $code->code])->json('token')];
    };
    $this->lab = $pair([Device::SCOPE_CHAT, Device::SCOPE_LAB]);
    $this->chatOnly = $pair([Device::SCOPE_CHAT]);
});

it('passes the system snapshot and health through', function () {
    Http::fake([
        'http://lab.test/api/system' => Http::response(['at' => 1, 'gpus' => [['name' => 'RTX', 'utilizationPct' => 40]]]),
        'http://lab.test/api/health' => Http::response(['services' => [['name' => 'brain', 'ok' => true]]]),
    ]);

    $this->getJson('/mobile/lab/system', $this->lab)->assertOk()->assertJsonPath('gpus.0.name', 'RTX');
    $this->getJson('/mobile/lab/health', $this->lab)->assertOk()->assertJsonPath('services.0.ok', true);
});

it('forwards a WAV to the STT tab with the language', function () {
    Http::fake(['http://lab.test/api/stt*' => Http::response(['text' => 'hola', 'metrics' => ['totalMs' => 120]])]);

    $this->call('POST', '/mobile/lab/stt?language=es', [], [], [], [
        'HTTP_AUTHORIZATION' => $this->lab['Authorization'],
        'CONTENT_TYPE' => 'audio/wav',
        'HTTP_ACCEPT' => 'application/json',
    ], 'RIFF-bytes')->assertOk()->assertJsonPath('text', 'hola');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://lab.test/api/stt?language=es'
        && $request->body() === 'RIFF-bytes'
        && $request->hasHeader('Content-Type', 'audio/wav'));
});

it('forwards TTS and decision requests and keeps upstream errors', function () {
    Http::fake([
        'http://lab.test/api/tts' => Http::response(['audioB64' => 'UklGRg==', 'mime' => 'audio/wav', 'metrics' => ['totalMs' => 900]]),
        'http://lab.test/api/decision' => Http::response(['error' => 'questions required'], 422),
    ]);

    $this->postJson('/mobile/lab/tts', ['engine' => 'llama', 'input' => 'Hola'], $this->lab)->assertOk()->assertJsonPath('mime', 'audio/wav');
    $this->postJson('/mobile/lab/decision', ['state' => []], $this->lab)->assertStatus(422)->assertJsonPath('error', 'questions required');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://lab.test/api/tts' && $request['input'] === 'Hola');
});

it('streams the brain events', function () {
    Http::fake(['http://lab.test/api/brain/chat' => Http::response("data: {\"type\":\"content\",\"text\":\"Hola\"}\n\n", 200, ['Content-Type' => 'text/event-stream'])]);

    $response = $this->postJson('/mobile/lab/brain', ['messages' => [['role' => 'user', 'content' => 'hola']], 'thinking' => false], $this->lab);

    $response->assertOk()->assertHeader('Content-Type', 'text/event-stream; charset=utf-8');
    expect($response->streamedContent())->toContain('"text":"Hola"');
});

it('says when the lab is down', function () {
    Http::fake(fn () => throw new ConnectionException('refused'));

    $this->getJson('/mobile/lab/system', $this->lab)->assertStatus(502)->assertJsonPath('error', 'lab_unreachable');
});

it('keeps the lab to devices paired with --lab', function () {
    Http::fake();

    $this->getJson('/mobile/lab/system', $this->chatOnly)->assertForbidden();
    $this->getJson('/mobile/lab/system')->assertUnauthorized();
    Http::assertNothingSent();
});
