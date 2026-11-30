<?php

namespace App\Workflows;

use App\Approvals\ApprovalGate;
use App\Approvals\Effect;
use App\Models\ActionAudit;
use App\Tools\Contracts\Tool;
use App\Tools\Schema;
use App\Tools\ToolArguments;
use App\Workflows\Graph\WorkflowGraph;
use Illuminate\Http\Client\ConnectionException;

/**
 * How a workflow step runs live (docs/workflows.md, "Execution policy"):
 *
 * - arguments are checked against the tool's schema first; a bad call
 *   never reaches the tool (`invalid_arguments`, which repair can fix);
 * - a read-only step that fails with a temporary error (workflows
 *   .transient_errors, or a dropped connection) is retried with backoff;
 * - a step with an effect runs at most once: never retried, and when a
 *   failed run is resumed, its completed effect steps are reused instead
 *   of repeated (idempotency per run and step path);
 * - an external step whose arguments use run-time results (an email
 *   subject, a found id) goes through the approval gate with its resolved
 *   arguments: the user approves the real call, and the run waits there.
 *   With $gateExternal (the first run of a just-approved plan) every
 *   external step does, since the user's yes answered the brain's
 *   paraphrase of the plan, not a server-written description of the call;
 * - other external steps (covered by the run's own approval) are written
 *   to the action audit, as the approval gate does for single calls.
 */
final class StepPolicy
{
    /**
     * @param  array<string, array{tool: string, result: array<string, mixed>}>  $reuse  path => a step completed in the run being resumed
     */
    public function __construct(
        private readonly ?int $userId = null,
        private readonly ?int $runId = null,
        private readonly array $reuse = [],
        private readonly bool $gateExternal = false,
    ) {}

    /**
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>  $raw  the step's arguments before references were filled
     * @return array{result: array<string, mixed>, mode: string}
     */
    public function __invoke(Tool $tool, array $args, string $path, array $raw = []): array
    {
        $errors = Schema::validate($args, $tool->schema(), 'arguments');
        if ($errors === []) {
            $errors = ToolArguments::validate($tool->schema(), $args);
        }

        if ($errors !== []) {
            return ['result' => ['error' => 'invalid_arguments', 'validation' => $errors], 'mode' => 'run'];
        }

        $effect = ApprovalGate::effectOf($tool);

        if ($effect !== Effect::Read && ($this->reuse[$path]['tool'] ?? null) === $tool->name()) {
            return ['result' => $this->reuse[$path]['result'], 'mode' => 'reused'];
        }

        if ($effect === Effect::External && ($this->gateExternal || WorkflowGraph::runtimeReferences($raw) !== [])) {
            try {
                return ['result' => app(ApprovalGate::class)->run($tool, $args), 'mode' => 'approval'];
            } catch (\Throwable $e) {
                return ['result' => ['error' => 'execution_failed', 'message' => mb_substr($e->getMessage(), 0, 300)], 'mode' => 'approval'];
            }
        }

        $attempts = $effect === Effect::Read ? max(1, (int) config('workflows.read_attempts', 3)) : 1;
        $backoff = (array) config('workflows.retry_backoff_ms', [200, 800]);
        $attempt = 0;

        do {
            $result = self::call($tool, $args);
            $attempt++;

            if (! self::transient($result) || $attempt >= $attempts) {
                break;
            }

            usleep(1000 * (int) ($backoff[$attempt - 1] ?? end($backoff) ?: 0));
        } while (true);

        if ($effect === Effect::External && $this->userId !== null) {
            ActionAudit::create([
                'user_id' => $this->userId,
                'tool' => $tool->name(),
                'effect' => Effect::External->value,
                'arguments' => $args,
                'decision' => 'workflow_run:'.($this->runId ?? 0),
                'result' => $result,
            ]);
        }

        return ['result' => $result, 'mode' => $attempt > 1 ? 'retried' : 'run'];
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public static function transient(array $result): bool
    {
        return isset($result['error']) && in_array($result['error'], (array) config('workflows.transient_errors', []), true);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private static function call(Tool $tool, array $args): array
    {
        try {
            return $tool->execute($args);
        } catch (ConnectionException $e) {
            return ['error' => 'connection_failed', 'message' => mb_substr($e->getMessage(), 0, 300)];
        } catch (\Throwable $e) {
            return ['error' => 'execution_failed', 'message' => mb_substr($e->getMessage(), 0, 300)];
        }
    }
}
