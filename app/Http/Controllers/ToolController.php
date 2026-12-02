<?php

namespace App\Http\Controllers;

use App\Approvals\ApprovalGate;
use App\Tools\Contracts\HasExampleArguments;
use App\Tools\Contracts\Tool;
use App\Tools\ToolArguments;
use App\Tools\ToolRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The model lab's Tools tab: list the registered tools and run one directly,
 * without the brain. A run takes the same path as a model's call after the
 * model has chosen it: the orchestrator's argument check, then the approval
 * gate. External tools therefore still stop for the owner's approval (a
 * pending action plus the phone push) unless a pre-approval covers them.
 */
class ToolController extends Controller
{
    /** Session id recorded on pending actions asked from the lab. */
    private const LAB_SESSION = 'lab-tools';

    public function index(ToolRegistry $registry): JsonResponse
    {
        return response()->json([
            'tools' => array_map(fn (Tool $tool): array => [
                'name' => $tool->name(),
                'description' => $tool->description(),
                'schema' => (object) $tool->schema(),
                'effect' => ApprovalGate::effectOf($tool)->value,
                // Sample arguments to pre-fill the lab form; null when the tool
                // takes none or needs an id from an earlier result.
                'example' => $tool instanceof HasExampleArguments ? (object) $tool->exampleArguments() : null,
            ], $registry->all()),
        ]);
    }

    public function run(Request $request, string $name, ToolRegistry $registry, ApprovalGate $gate): JsonResponse
    {
        if (! $registry->has($name)) {
            return response()->json(['error' => 'unknown_tool', 'message' => "Unknown tool [{$name}]."], 404);
        }

        $validated = $request->validate([
            'arguments' => ['present', 'array'],
        ]);

        $tool = $registry->get($name);
        /** @var array<string, mixed> $args */
        $args = $validated['arguments'];

        if ($errors = ToolArguments::validate($tool->schema(), $args)) {
            return response()->json(['error' => 'invalid_arguments', 'validation' => $errors], 422);
        }

        // No owner message in a direct run, so confirmar_accion cannot approve
        // anything from here; approvals go through the phone or the chat.
        $gate->beginTurn(null, self::LAB_SESSION);
        $started = hrtime(true);

        try {
            $result = $gate->run($tool, $args);
        } catch (\Throwable $e) {
            $result = ['error' => 'execution_failed', 'message' => mb_substr($e->getMessage(), 0, 500)];
        }

        return response()->json([
            'name' => $name,
            'arguments' => (object) $args,
            'result' => $result,
            'effect' => ApprovalGate::effectOf($tool)->value,
            'duration_ms' => round((hrtime(true) - $started) / 1e6, 1),
        ]);
    }
}
