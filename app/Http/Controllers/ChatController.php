<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Brain\BrainConnectionException;
use App\Services\ChatLoopExhaustedException;
use App\Services\ChatOrchestrator;
use App\Services\ConversationService;
use App\Services\Ollama\OllamaConnectionException;
use App\Services\Speech\SpeechServiceException;
use App\Services\Speech\SpeechToText;
use App\Services\Speech\TextToSpeech;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;

class ChatController extends Controller
{
    /**
     * Sync JSON endpoint with optional session continuity (D2/D3). Stateful via
     * the orchestrator: an omitted session_id falls back to the default session
     * so single-turn behaviour is unchanged. Swappable to SSE later without
     * touching the orchestrator core.
     *
     * Takes either a text `message`, which goes straight to the brain, or an
     * `audio` upload (multipart), which is transcribed by the local STT first;
     * the transcript then runs the same turn. The response says which input was
     * used and, for audio, carries the transcript.
     */
    public function store(Request $request, ChatOrchestrator $orchestrator, SpeechToText $stt): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required_without:audio', 'nullable', 'string', 'min:1'],
            'audio' => ['required_without:message', 'nullable', 'file', 'max:'.(int) config('voice.stt.max_upload_kb')],
            'language' => ['sometimes', 'nullable', 'string', 'max:8'],
            'session_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            // Optional allow-list of tool names for this turn (the model lab's
            // toggles). Omitted = every tool; [] = none. Multipart sends
            // `tools[]=` (one blank entry) to mean none.
            'tools' => ['sometimes', 'nullable', 'array'],
            'tools.*' => ['nullable', 'string', 'max:100'],
        ]);

        $enabledTools = is_array($validated['tools'] ?? null)
            ? array_values(array_filter($validated['tools'], fn (mixed $name): bool => is_string($name) && $name !== ''))
            : null;

        $audio = $request->file('audio');
        $transcript = null;
        $sttMs = null;
        $startedAt = hrtime(true);

        if ($audio instanceof UploadedFile && ! filled($validated['message'] ?? null)) {
            try {
                $sttStarted = hrtime(true);
                $transcript = $stt->transcribe(
                    (string) $audio->get(),
                    $audio->getClientOriginalName() ?: 'audio.webm',
                    $validated['language'] ?? null,
                )->text;
                $sttMs = round((hrtime(true) - $sttStarted) / 1e6, 1);
            } catch (SpeechServiceException $e) {
                return response()->json([
                    'error' => 'stt_unreachable',
                    'message' => $e->getMessage(),
                ], 502);
            }

            if ($transcript === '') {
                return response()->json([
                    'error' => 'empty_transcript',
                    'message' => 'No speech was recognized in the audio.',
                ], 422);
            }
        }

        $message = $transcript ?? (string) $validated['message'];

        try {
            $result = $orchestrator->handle($message, $validated['session_id'] ?? null, $enabledTools);
        } catch (BrainConnectionException $e) {
            return response()->json([
                'error' => 'brain_unreachable',
                'message' => $e->getMessage(),
            ], 502);
        } catch (OllamaConnectionException $e) {
            return response()->json([
                'error' => 'ollama_unreachable',
                'message' => $e->getMessage(),
            ], 502);
        } catch (ChatLoopExhaustedException $e) {
            return response()->json([
                'error' => 'max_iterations',
                'message' => $e->getMessage(),
            ], 500);
        }

        return response()->json([
            ...$result->toArray(),
            'input' => $transcript !== null ? 'audio' : 'text',
            'transcript' => $transcript,
            'timings' => [
                'stt_ms' => $sttMs,
                'total_ms' => round((hrtime(true) - $startedAt) / 1e6, 1),
            ],
        ]);
    }

    /** Speak a text (usually an assistant reply) with the local TTS; returns audio/wav. */
    public function speak(Request $request, TextToSpeech $tts): Response|JsonResponse
    {
        $validated = $request->validate([
            'text' => ['required', 'string', 'min:1', 'max:20000'],
            'language' => ['sometimes', 'nullable', 'string', 'max:8'],
        ]);

        try {
            $speech = $tts->synthesize($validated['text'], $validated['language'] ?? null);
        } catch (SpeechServiceException $e) {
            return response()->json([
                'error' => 'tts_unreachable',
                'message' => $e->getMessage(),
            ], 502);
        }

        return response($speech->audio, 200, [
            'Content-Type' => $speech->mimeType,
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Read-only display history for a session (last 10 by default, oldest→newest).
     *
     * Mirrors the POST /chat payload shape ({role, content, tool_trace}) so
     * the frontend can preload history on mount without sending a message. An
     * omitted or blank session_id resolves the default session and returns an
     * empty history for a fresh thread.
     */
    public function history(Request $request, ConversationService $conversations): JsonResponse
    {
        $validated = $request->validate([
            'session_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            // The phone shows longer threads than the web's last 10.
            'limit' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);

        $user = User::query()->first();
        $conversation = $user !== null
            ? $conversations->resolve($validated['session_id'] ?? null, $user->id)
            : null;

        return response()->json([
            'session_id' => $conversation?->session_id,
            'history' => $conversation !== null ? $conversations->recent($conversation, (int) ($validated['limit'] ?? 10)) : [],
        ]);
    }
}
