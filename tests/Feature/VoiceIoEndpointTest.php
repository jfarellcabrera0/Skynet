<?php

use App\Models\User;
use App\Services\Ollama\EmbeddingProvider;
use App\Services\Speech\LlamaServerTextToSpeech;
use App\Services\Speech\SpeechToText;
use App\Services\Speech\TextToSpeech;
use App\Services\Speech\WhisperCppSpeechToText;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeEmbeddingProvider;
use Tests\Support\FakeSpeechToText;
use Tests\Support\FakeTextToSpeech;

/**
 * POST /chat routes audio through the STT before the brain and sends text
 * straight to the brain; POST /tts speaks a reply. The brain is faked on the
 * Ollama wire format (phpunit.xml sets BRAIN_DRIVER=ollama).
 */
beforeEach(function () {
    User::create(['name' => 'Tester', 'email' => 'tester@example.com']);
    $this->app->bind(EmbeddingProvider::class, FakeEmbeddingProvider::class);
    config(['ollama.base_url' => 'http://ollama.test']);

    $this->stt = new FakeSpeechToText('¿Qué tengo mañana?');
    $this->app->instance(SpeechToText::class, $this->stt);
});

function fakeBrainReply(string $content): void
{
    Http::fake(['http://ollama.test/api/chat' => Http::response(['message' => ['role' => 'assistant', 'content' => $content]])]);
}

it('binds the speech seams to the docker/models adapters', function () {
    $this->app->forgetInstance(SpeechToText::class);
    $this->app->bind(SpeechToText::class, WhisperCppSpeechToText::class);

    expect(app(SpeechToText::class))->toBeInstanceOf(WhisperCppSpeechToText::class)
        ->and(app(TextToSpeech::class))->toBeInstanceOf(LlamaServerTextToSpeech::class);
});

it('transcribes audio and sends the transcript to the brain', function () {
    fakeBrainReply('Mañana tienes una reunión a las diez.');

    $response = $this->post('/chat', [
        'audio' => UploadedFile::fake()->createWithContent('turn.webm', 'webm-bytes'),
        'session_id' => 'ses-voice',
    ], ['Accept' => 'application/json']);

    $response->assertOk()
        ->assertJsonPath('input', 'audio')
        ->assertJsonPath('transcript', '¿Qué tengo mañana?')
        ->assertJsonPath('reply', 'Mañana tienes una reunión a las diez.')
        ->assertJsonPath('history.0.content', '¿Qué tengo mañana?')
        ->assertJsonPath('metrics.brain_calls', 1);

    expect($response->json('timings.stt_ms'))->toBeNumeric()
        ->and($response->json('timings.total_ms'))->toBeGreaterThanOrEqual($response->json('timings.stt_ms'))
        ->and($this->stt->calls)->toHaveCount(1)
        ->and($this->stt->calls[0]['filename'])->toBe('turn.webm');

    Http::assertSent(fn ($request) => collect($request['messages'])->last()['content'] === '¿Qué tengo mañana?');
});

it('sends text straight to the brain without touching the STT', function () {
    fakeBrainReply('Hola.');

    $this->postJson('/chat', ['message' => 'Hola'])
        ->assertOk()
        ->assertJsonPath('input', 'text')
        ->assertJsonPath('transcript', null)
        ->assertJsonPath('reply', 'Hola.');

    expect($this->stt->calls)->toBe([]);
});

it('rejects audio with no recognizable speech', function () {
    $this->stt->transcript = '';
    Http::fake();

    $this->post('/chat', ['audio' => UploadedFile::fake()->createWithContent('a.wav', 'x')], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('error', 'empty_transcript');

    Http::assertNothingSent();
});

it('maps an unreachable STT to a 502 before calling the brain', function () {
    $this->stt->unavailable = true;
    Http::fake();

    $this->post('/chat', ['audio' => UploadedFile::fake()->createWithContent('a.wav', 'x')], ['Accept' => 'application/json'])
        ->assertStatus(502)
        ->assertJsonPath('error', 'stt_unreachable');

    Http::assertNothingSent();
});

it('requires a message or an audio file', function () {
    $this->postJson('/chat', ['session_id' => 's'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['message', 'audio']);
});

it('speaks a reply as audio/wav', function () {
    $tts = new FakeTextToSpeech;
    $this->app->instance(TextToSpeech::class, $tts);

    $response = $this->postJson('/tts', ['text' => 'Hola, soy Skynet.']);

    $response->assertOk()->assertHeader('Content-Type', 'audio/wav');
    expect($response->getContent())->toStartWith('RIFF')
        ->and($tts->calls[0]['text'])->toBe('Hola, soy Skynet.');
});

it('maps an unreachable TTS to a 502', function () {
    $this->app->instance(TextToSpeech::class, new FakeTextToSpeech(unavailable: true));

    $this->postJson('/tts', ['text' => 'Hola'])
        ->assertStatus(502)
        ->assertJsonPath('error', 'tts_unreachable');
});
