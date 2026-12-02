<?php

use App\Models\Device;
use App\Models\User;
use App\Services\Devices\DevicePairingService;
use App\Services\Speech\SpeechToText;
use App\Services\Speech\WakeWordMatcher;
use Illuminate\Http\UploadedFile;
use Tests\Support\FakeSpeechToText;

/**
 * Hands-free wake word: the phone sends a short clip, the PC's Whisper
 * transcribes it, and the wake word is matched here.
 */
beforeEach(function () {
    $owner = User::create(['name' => 'Tester', 'email' => 'tester@example.com']);
    $code = app(DevicePairingService::class)->start($owner, 'Pixel', [Device::SCOPE_CHAT]);
    $this->auth = ['Authorization' => 'Bearer '.$this->postJson('/mobile/pair', ['code' => $code->code])->json('token'), 'Accept' => 'application/json'];
    $this->stt = new FakeSpeechToText;
    $this->app->instance(SpeechToText::class, $this->stt);
});

function wakeClip(): array
{
    return ['audio' => UploadedFile::fake()->createWithContent('wake.wav', str_repeat("\0", 3200))];
}

it('wakes on the wake word and returns what followed it', function () {
    $this->stt->transcript = 'Oye Skynet, ¿qué tengo mañana?';

    $this->post('/mobile/voice/wake', wakeClip(), $this->auth)
        ->assertOk()
        ->assertExactJson(['matched' => true, 'command' => 'qué tengo mañana', 'transcript' => 'Oye Skynet, ¿qué tengo mañana?']);
});

it('does not echo speech that was not for Skynet', function () {
    $this->stt->transcript = 'Pásame la sal, por favor.';

    $this->post('/mobile/voice/wake', wakeClip(), $this->auth)
        ->assertOk()
        ->assertExactJson(['matched' => false, 'command' => '', 'transcript' => null]);
});

it('reports the STT being down', function () {
    $this->stt->unavailable = true;

    $this->post('/mobile/voice/wake', wakeClip(), $this->auth)
        ->assertStatus(502)
        ->assertJsonPath('error', 'stt_unreachable');
});

it('needs a device token and a clip', function () {
    $this->post('/mobile/voice/wake', wakeClip(), ['Accept' => 'application/json'])->assertUnauthorized();
    $this->post('/mobile/voice/wake', [], $this->auth)->assertUnprocessable();
});

it('matches the ways Whisper spells the name', function (string $transcript, bool $matched, string $command) {
    $matcher = new WakeWordMatcher(['skynet', 'sky net', 'skainet']);

    expect($matcher->match($transcript))->toBe(['matched' => $matched, 'command' => $command]);
})->with([
    ['Skynet', true, ''],
    ['Hola, Sky Net.', true, ''],
    ['oye skainet apunta pan', true, 'apunta pan'],
    ['SKYNET — ¿Qué hora es?', true, 'Qué hora es'],
    ['Skynetwork es otra cosa', false, ''],
    ['El cielo está despejado', false, ''],
]);
