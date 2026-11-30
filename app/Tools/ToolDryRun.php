<?php

namespace App\Tools;

use App\Approvals\ApprovalGate;
use App\Approvals\Effect;
use App\Tools\Contracts\DescribesCall;
use App\Tools\Contracts\DryRunnable;
use App\Tools\Contracts\Tool;

/**
 * Runs one tool call without side effects:
 *
 * - read-only tools execute for real (real data, nothing changes);
 * - effect tools with DryRunnable predict their result;
 * - other effect tools only validate the arguments (schema, plus the tool's
 *   own validate() when it has one) and describe the call.
 *
 * Returns the mode, the (real, predicted or empty) result and the one-line
 * description, so a workflow dry run can show the user what would happen.
 */
final class ToolDryRun
{
    public const RAN = 'ran';

    public const PREDICTED = 'predicted';

    public const SIMULATED = 'simulated';

    /**
     * @param  array<string, mixed>  $args
     * @return array{mode: string, result: array<string, mixed>, description: string}
     */
    public static function run(Tool $tool, array $args): array
    {
        $description = self::describe($tool, $args);
        $effect = ApprovalGate::effectOf($tool);

        $errors = Schema::validate($args, $tool->schema(), 'arguments');
        if ($errors === []) {
            $errors = ToolArguments::validate($tool->schema(), $args);
        }

        if ($errors !== []) {
            return ['mode' => $effect === Effect::Read ? self::RAN : self::SIMULATED, 'result' => ['error' => 'invalid_arguments', 'validation' => $errors], 'description' => $description];
        }

        try {
            if ($effect === Effect::Read) {
                return ['mode' => self::RAN, 'result' => $tool->execute($args), 'description' => $description];
            }

            if ($tool instanceof DryRunnable) {
                return ['mode' => self::PREDICTED, 'result' => $tool->dryRun($args), 'description' => $description];
            }

            if (method_exists($tool, 'validate')) {
                $tool->validate($args);
            }
        } catch (\Throwable $e) {
            return ['mode' => $effect === Effect::Read ? self::RAN : self::SIMULATED, 'result' => ['error' => 'execution_failed', 'message' => mb_substr($e->getMessage(), 0, 300)], 'description' => $description];
        }

        return ['mode' => self::SIMULATED, 'result' => [], 'description' => $description];
    }

    /**
     * @param  array<string, mixed>  $args
     */
    public static function describe(Tool $tool, array $args): string
    {
        if ($tool instanceof DescribesCall) {
            return $tool->describe($args);
        }

        return $tool->name().' '.mb_substr((string) json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 150);
    }
}
