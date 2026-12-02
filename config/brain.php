<?php

return [

    // Which backend answers ChatModel: 'llama' (llama-server in docker/models,
    // through the loopback gateway) or 'ollama' (config/ollama.php).
    'driver' => env('BRAIN_DRIVER', 'llama'),

    'llama' => [
        'base_url' => env('BRAIN_URL', 'http://127.0.0.1:5190/brain'),

        // llama-server serves one model and ignores this; it is sent for logs.
        'model' => env('BRAIN_MODEL', 'qwen3.5-9b'),

        // Qwen3.5 thinks by default. Off keeps turns fast; on trades latency
        // for better tool planning.
        'thinking' => (bool) env('BRAIN_THINKING', false),

        // Qwen3.5 model-card "instruct, general" sampling.
        'temperature' => (float) env('BRAIN_TEMPERATURE', 0.7),
        'top_p' => (float) env('BRAIN_TOP_P', 0.8),
        'top_k' => (int) env('BRAIN_TOP_K', 20),
        'presence_penalty' => (float) env('BRAIN_PRESENCE_PENALTY', 1.5),

        'max_tokens' => (int) env('BRAIN_MAX_TOKENS', 1024),

        // Generous on purpose: a larger, CPU-offloaded brain (BRAIN_FILE)
        // decodes at single-digit tok/s, and the first turn also prefills
        // the tool definitions.
        'timeout' => (int) env('BRAIN_TIMEOUT', 300),
    ],

];
