<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\ConversationService;
use Illuminate\Http\JsonResponse;

/**
 * Chat threads for the Android apps. Sending a turn and reading one thread
 * reuse ChatController; this lists the threads to pick from.
 */
class MobileChatController extends Controller
{
    public function sessions(ConversationService $conversations): JsonResponse
    {
        $user = User::query()->first();

        return response()->json([
            'sessions' => $user !== null ? $conversations->sessions($user->id) : [],
        ]);
    }
}
