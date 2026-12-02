<?php

namespace App\Services\Speech;

final readonly class Transcription
{
    public function __construct(
        public string $text,
        public ?string $language = null,
    ) {}
}
