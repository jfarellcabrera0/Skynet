import type { ServiceName } from '../shared/api.ts';

const env = (key: string, fallback: string) => process.env[key]?.trim() || fallback;

export const config = {
    port: Number(env('LAB_PORT', '5180')),
    host: env('LAB_HOST', '0.0.0.0'),
    composeProject: env('LAB_COMPOSE_PROJECT', 'skynet-models'),
    dockerSocket: env('LAB_DOCKER_SOCKET', '/var/run/docker.sock'),
    services: {
        brain: env('BRAIN_URL', 'http://brain:8080'),
        stt: env('STT_URL', 'http://stt:8080'),
        tts: env('TTS_URL', 'http://tts:8080'),
        'tts-python': env('TTS_PY_URL', 'http://tts-python:8080'),
        decision: env('DECISION_URL', 'http://decision:8000'),
        // The Skynet Laravel app (host or the root compose `app` container).
        app: env('SKYNET_APP_URL', 'http://host.docker.internal:8000'),
    } satisfies Record<ServiceName, string>,
    /** Model labels for services whose server does not report the model file. */
    labels: {
        stt: env('LAB_STT_MODEL', 'whisper'),
        tts: env('LAB_TTS_MODEL', 'qwen3-tts'),
    },
};
