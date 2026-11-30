<?php

namespace App\Http\Controllers;

use App\Services\Speech\SpeechServiceException;
use App\Services\Speech\SpeechToText;
use App\Services\Speech\WakeWordMatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * Hands-free mode of the Android app. The phone listens with a cheap voice
 * detector and sends each short clip of speech here; Whisper on the PC
 * decides whether it held the wake word, as the web's voice page does. The
 * clip is transcribed and dropped: nothing is stored unless it woke Skynet,
 * and even then only the command becomes a chat turn (sent by the phone).
 */
class MobileVoiceController extends Controller
{
    public function wake(Request $request, SpeechToText $stt, WakeWordMatcher $matcher): JsonResponse
    {
        $request->validate([
            'audio' => ['required', 'file', 'max:'.(int) config('voice.wake.max_upload_kb')],
            'language' => ['sometimes', 'nullable', 'string', 'max:8'],
        ]);

        /** @var UploadedFile $audio */
        $audio = $request->file('audio');

        try {
            $transcript = $stt->transcribe(
                (string) $audio->get(),
                $audio->getClientOriginalName() ?: 'wake.wav',
                $request->input('language'),
            )->text;
        } catch (SpeechServiceException $e) {
            return response()->json(['error' => 'stt_unreachable', 'message' => $e->getMessage()], 502);
        }

        $match = $matcher->match($transcript);

        return response()->json([
            'matched' => $match['matched'],
            'command' => $match['command'],
            // Only echoed back when it woke Skynet; other speech is not returned.
            'transcript' => $match['matched'] ? $transcript : null,
        ]);
    }
}
