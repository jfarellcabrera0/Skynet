<?php

return [

    // Speech-to-text: whisper.cpp server in docker/models, via the loopback gateway.
    'stt' => [
        'base_url' => env('STT_URL', 'http://127.0.0.1:5190/stt'),
        // Spoken language hint ("auto" to let Whisper detect it).
        'language' => env('STT_LANGUAGE', 'es'),
        'timeout' => (int) env('STT_TIMEOUT', 120),
        // Upload cap for POST /chat audio, in kilobytes.
        'max_upload_kb' => (int) env('STT_MAX_UPLOAD_KB', 25 * 1024),
    ],

    // Wake word for the Android app's hands-free mode: the phone sends short
    // clips of speech, Whisper transcribes them here and any of these words
    // (accent- and case-insensitive) wakes Skynet. Whisper spells the name
    // several ways, hence the variants. Comma-separated.
    'wake' => [
        'words' => env('VOICE_WAKE_WORDS', 'skynet,sky net,skainet,skinet,escainet,eskainet,skynnet'),
        // Clips are short; refuse anything bigger than this, in kilobytes.
        'max_upload_kb' => (int) env('VOICE_WAKE_MAX_UPLOAD_KB', 1024),
    ],

    // Text-to-speech: llama-server with Qwen3-TTS in docker/models, via the gateway.
    'tts' => [
        'base_url' => env('TTS_URL', 'http://127.0.0.1:5190/tts'),
        // ISO 639-1 code for Qwen3-TTS (es, en, fr, de, it, pt, ...).
        'language' => env('TTS_LANGUAGE', 'es'),
        // Optional reference voice for cloning (3-30 s WAV/MP3) and its transcript.
        // Qwen3-TTS Base sounds generic without one.
        'speaker_ref_path' => env('TTS_SPEAKER_REF'),
        'speaker_ref_text' => env('TTS_SPEAKER_REF_TEXT'),
        // Replies longer than this are cut at a sentence boundary before synthesis.
        'max_chars' => (int) env('TTS_MAX_CHARS', 1200),
        'timeout' => (int) env('TTS_TIMEOUT', 120),
    ],

];
