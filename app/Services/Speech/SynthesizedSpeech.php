<?php

namespace App\Services\Speech;

final readonly class SynthesizedSpeech
{
    public function __construct(
        public string $audio,
        public string $mimeType = 'audio/wav',
    ) {}
}
