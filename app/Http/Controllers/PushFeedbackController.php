<?php

namespace App\Http\Controllers;

use App\Models\PushLog;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

/**
 * Target of the "No me sirve" button: marks one push as not useful, which
 * lowers the priority of that kind of notification for 30 days.
 */
class PushFeedbackController extends Controller
{
    public function notUseful(string $token): JsonResponse
    {
        $push = PushLog::query()->where('token', $token)->first();

        if ($push === null) {
            return response()->json(['error' => 'not_found'], 404);
        }

        if ($push->feedback !== null) {
            return response()->json(['status' => 'already_recorded']);
        }

        $push->update(['feedback' => PushLog::NOT_USEFUL, 'feedback_at' => CarbonImmutable::now()]);

        return response()->json(['status' => 'recorded', 'type' => $push->type]);
    }
}
