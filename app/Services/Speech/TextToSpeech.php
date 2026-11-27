<?php

namespace App\Services\Speech;

/**
 * Seam for text-to-speech. The live adapter is llama-server + Qwen3-TTS in
 * docker/models; tests bind FakeTextToSpeech.
 */
interface TextToSpeech
{
    /**
     * @throws SpeechServiceException
     */
    public function synthesize(string $text, ?string $language = null): SynthesizedSpeech;
}
