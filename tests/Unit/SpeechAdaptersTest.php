<?php

use App\Services\Speech\LlamaServerTextToSpeech;
use App\Services\Speech\SpeechServiceException;
use App\Services\Speech\WhisperCppSpeechToText;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'voice.stt.base_url' => 'http://gw.test/stt',
        'voice.stt.language' => 'es',
        'voice.tts.base_url' => 'http://gw.test/tts',
        'voice.tts.language' => 'es',
        'voice.tts.speaker_ref_path' => null,
        'voice.tts.max_chars' => 1200,
    ]);
});

it('posts audio to whisper-server as multipart and returns the transcript', function () {
    Http::fake(['http://gw.test/stt/inference' => Http::response(['text' => " Hola, ¿qué tal?\n", 'language' => 'spanish'])]);

    $t = app(WhisperCppSpeechToText::class)->transcribe('bytes', 'turn.webm');

    expect($t->text)->toBe('Hola, ¿qué tal?')->and($t->language)->toBe('spanish');

    Http::assertSent(function (Request $request) {
        $parts = collect($request->data())->keyBy('name');

        return $request->isMultipart()
            && $parts['file']['filename'] === 'turn.webm'
            && $parts['file']['contents'] === 'bytes'
            && $parts['language']['contents'] === 'es';
    });
});

it('surfaces whisper-server errors reported inside a 200', function () {
    Http::fake(['*' => Http::response(['error' => 'failed to read audio data'])]);

    app(WhisperCppSpeechToText::class)->transcribe('x', 'a.wav');
})->throws(SpeechServiceException::class, 'failed to read audio');

it('throws when whisper-server is unreachable', function () {
    config(['voice.stt.base_url' => 'http://127.0.0.1:59997/stt']);

    app(WhisperCppSpeechToText::class)->transcribe('x', 'a.wav');
})->throws(SpeechServiceException::class, 'not reachable');

it('requests wav speech from llama-server in the configured language', function () {
    Http::fake(['http://gw.test/tts/v1/audio/speech' => Http::response('RIFFwav', 200, ['Content-Type' => 'audio/wav'])]);

    $speech = app(LlamaServerTextToSpeech::class)->synthesize('**Hola**, mira [esto](http://x).');

    expect($speech->audio)->toBe('RIFFwav')->and($speech->mimeType)->toBe('audio/wav');

    Http::assertSent(fn (Request $r) => $r['input'] === 'Hola, mira esto.'
        && $r['lang'] === 'es'
        && $r['response_format'] === 'wav'
        && ! isset($r['speaker_ref_b64']));
});

it('sends the configured reference voice with each request', function () {
    $ref = storage_path('framework/testing/ref-voice.wav');
    @mkdir(dirname($ref), 0777, true);
    file_put_contents($ref, 'REFAUDIO');
    config(['voice.tts.speaker_ref_path' => $ref, 'voice.tts.speaker_ref_text' => 'Hola, esta es mi voz.']);
    Http::fake(['*' => Http::response('RIFF', 200, ['Content-Type' => 'audio/wav'])]);

    app(LlamaServerTextToSpeech::class)->synthesize('Hola');

    Http::assertSent(fn (Request $r) => $r['speaker_ref_b64'] === base64_encode('REFAUDIO')
        && $r['speaker_ref_text'] === 'Hola, esta es mi voz.');
    @unlink($ref);
});

it('flattens markdown into speakable text and cuts long replies at a sentence', function () {
    expect(LlamaServerTextToSpeech::speakable("## Agenda\n- **10:00** reunión\n- `code`\n```php\necho 1;\n```", 1200))
        ->toBe('Agenda 10:00 reunión code');

    $long = str_repeat('Frase corta de prueba. ', 20);
    $cut = LlamaServerTextToSpeech::speakable($long, 100);

    expect(mb_strlen($cut))->toBeLessThanOrEqual(100)->and($cut)->toEndWith('.');
});

it('refuses to synthesize an empty reply', function () {
    Http::fake();

    app(LlamaServerTextToSpeech::class)->synthesize('```only code```');
})->throws(SpeechServiceException::class, 'Nothing to synthesize');
