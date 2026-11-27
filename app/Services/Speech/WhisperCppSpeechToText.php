<?php

namespace App\Services\Speech;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * whisper.cpp `whisper-server` adapter (POST /inference, multipart `file`).
 * The server runs with `--convert`, so any ffmpeg-readable format works,
 * including the webm/opus a browser MediaRecorder produces.
 */
class WhisperCppSpeechToText implements SpeechToText
{
    public function transcribe(string $audio, string $filename, ?string $language = null): Transcription
    {
        $url = rtrim((string) config('voice.stt.base_url'), '/').'/inference';

        try {
            $response = Http::timeout((int) config('voice.stt.timeout'))
                ->connectTimeout(5)
                ->attach('file', $audio, $filename)
                ->post($url, [
                    'response_format' => 'verbose_json',
                    'temperature' => '0.0',
                    'language' => $language ?? (string) config('voice.stt.language'),
                ]);
        } catch (ConnectionException $e) {
            throw new SpeechServiceException("STT (whisper.cpp) is not reachable at {$url}. Start docker/models: {$e->getMessage()}", previous: $e);
        }

        if (! $response->successful()) {
            throw new SpeechServiceException("STT (whisper.cpp) answered HTTP {$response->status()}: ".mb_substr($response->body(), 0, 300));
        }

        // whisper-server reports failures (e.g. undecodable audio) as 200 + {"error": ...}.
        if (is_string($response->json('error'))) {
            throw new SpeechServiceException('STT (whisper.cpp) failed: '.$response->json('error'));
        }

        $language = $response->json('language');

        return new Transcription(
            text: trim((string) $response->json('text', '')),
            language: is_string($language) ? $language : null,
        );
    }
}
