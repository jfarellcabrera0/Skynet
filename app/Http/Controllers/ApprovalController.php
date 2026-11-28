<?php

namespace App\Http\Controllers;

use App\Approvals\ApprovalGate;
use App\Models\PendingAction;
use Illuminate\Http\JsonResponse;

/**
 * Target of the Approve / Reject buttons on an approval push. The 48-char
 * random token in the URL is the credential; it works once.
 */
class ApprovalController extends Controller
{
    public function decide(string $token, string $decision, ApprovalGate $gate): JsonResponse
    {
        $action = PendingAction::query()->where('token', $token)->first();

        if ($action === null || ! in_array($decision, ['approve', 'reject'], true)) {
            return response()->json(['error' => 'not_found'], 404);
        }

        $result = $gate->decide($action, $decision === 'approve', 'push');

        return response()->json($result, isset($result['error']) && in_array($result['error'], ['ya_decidida', 'caducada'], true) ? 409 : 200);
    }
}
