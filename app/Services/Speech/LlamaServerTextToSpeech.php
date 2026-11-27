<?php

namespace App\Services\Speech;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * llama-server Qwen3-TTS adapter (POST /v1/audio/speech).
 *
 * Replies are written for the screen (Markdown), so they are flattened to
 * plain speakable text first and capped at a sentence boundary. A configured
 * reference clip is sent with each request so the voice stays consistent.
 */
class LlamaServerTextToSpeech implements TextToSpeech
{
    public function synthesize(string $text, ?string $language = null): SynthesizedSpeech
    {
        $speakable = self::speakable($text, (int) config('voice.tts.max_chars'));

        if ($speakable === '') {
            throw new SpeechServiceException('Nothing to synthesize.');
        }

        $payload = array_filter([
            'model' => 'tts',
            'input' => $speakable,
            'lang' => $language ?? (string) config('voice.tts.language'),
            'response_format' => 'wav',
            ...$this->speakerReference(),
        ], fn (string $v): bool => $v !== '');

        $url = rtrim((string) config('voice.tts.base_url'), '/').'/v1/audio/speech';

        try {
            $response = Http::timeout((int) config('voice.tts.timeout'))
                ->connectTimeout(5)
                ->post($url, $payload);
        } catch (ConnectionException $e) {
            throw new SpeechServiceException("TTS (llama-server) is not reachable at {$url}. Start docker/models: {$e->getMessage()}", previous: $e);
        }

        if (! $response->successful()) {
            throw new SpeechServiceException("TTS (llama-server) answered HTTP {$response->status()}: ".mb_substr($response->body(), 0, 300));
        }

        return new SynthesizedSpeech($response->body(), $response->header('Content-Type') ?: 'audio/wav');
    }

    /**
     * Flatten Markdown into text worth speaking: drop code blocks, links keep
     * their label, emphasis/heading/list markers go, whitespace collapses.
     */
    public static function speakable(string $text, int $maxChars): string
    {
        $text = preg_replace('/```.*?```/s', ' ', $text) ?? $text;
        $text = preg_replace('/`([^`]*)`/', '$1', $text) ?? $text;
        $text = preg_replace('/!?\[([^\]]*)\]\([^)]*\)/', '$1', $text) ?? $text;
        $text = preg_replace('/^\s{0,3}(#{1,6}|[-*+]|\d+\.|>)\s+/m', '', $text) ?? $text;
        $text = str_replace(['**', '__', '*', '_', '~~', '|'], ['', '', '', ' ', '', ' '], $text);
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        if (mb_strlen($text) <= $maxChars) {
            return $text;
        }

        $cut = mb_substr($text, 0, $maxChars);
        $lastStop = max(mb_strrpos($cut, '. ') ?: 0, mb_strrpos($cut, '? ') ?: 0, mb_strrpos($cut, '! ') ?: 0);

        return $lastStop > $maxChars / 2 ? mb_substr($cut, 0, $lastStop + 1) : Str::of($cut)->beforeLast(' ')->append('…')->toString();
    }

    /** @return array{speaker_ref_b64?: string, speaker_ref_text?: string} */
    private function speakerReference(): array
    {
        $path = config('voice.tts.speaker_ref_path');

        if (! is_string($path) || $path === '') {
            return [];
        }

        $resolved = is_file($path) ? $path : base_path($path);

        if (! is_file($resolved)) {
            throw new SpeechServiceException("TTS_SPEAKER_REF points to a missing file: {$path}");
        }

        return array_filter([
            'speaker_ref_b64' => base64_encode((string) file_get_contents($resolved)),
            'speaker_ref_text' => (string) config('voice.tts.speaker_ref_text'),
        ]);
    }
}
