<?php

namespace Tests\Support;

use App\Services\Speech\SpeechServiceException;
use App\Services\Speech\SpeechToText;
use App\Services\Speech\Transcription;

class FakeSpeechToText implements SpeechToText
{
    /** @var list<array{bytes: int, filename: string, language: string|null}> */
    public array $calls = [];

    public function __construct(
        public string $transcript = 'Hola',
        public bool $unavailable = false,
    ) {}

    public function transcribe(string $audio, string $filename, ?string $language = null): Transcription
    {
        $this->calls[] = ['bytes' => strlen($audio), 'filename' => $filename, 'language' => $language];

        if ($this->unavailable) {
            throw new SpeechServiceException('STT (whisper.cpp) is not reachable at http://stt.test/inference.');
        }

        return new Transcription($this->transcript, 'es');
    }
}
