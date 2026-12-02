<?php

namespace Tests\Support;

use App\Services\Speech\SpeechServiceException;
use App\Services\Speech\SynthesizedSpeech;
use App\Services\Speech\TextToSpeech;

class FakeTextToSpeech implements TextToSpeech
{
    /** @var list<array{text: string, language: string|null}> */
    public array $calls = [];

    public function __construct(public bool $unavailable = false) {}

    public function synthesize(string $text, ?string $language = null): SynthesizedSpeech
    {
        $this->calls[] = ['text' => $text, 'language' => $language];

        if ($this->unavailable) {
            throw new SpeechServiceException('TTS (llama-server) is not reachable at http://tts.test/v1/audio/speech.');
        }

        return new SynthesizedSpeech("RIFF\x24\x00\x00\x00WAVEfake", 'audio/wav');
    }
}
