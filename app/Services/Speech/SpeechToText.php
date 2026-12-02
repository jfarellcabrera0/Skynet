<?php

namespace App\Services\Speech;

/**
 * Seam for speech-to-text. The live adapter is whisper.cpp in docker/models;
 * tests bind FakeSpeechToText. Audio never leaves the machine.
 */
interface SpeechToText
{
    /**
     * @param  string  $audio  raw file bytes (wav, webm/opus, mp3... the server converts)
     *
     * @throws SpeechServiceException
     */
    public function transcribe(string $audio, string $filename, ?string $language = null): Transcription;
}
