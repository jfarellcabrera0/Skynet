<?php

namespace App\Workflows;

use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Tools\ToolRegistry;
use App\Workflows\Graph\GraphRunner;
use App\Workflows\Graph\RunResult;
use Carbon\CarbonImmutable;

/**
 * Runs workflow graphs and keeps the record: every live or dry run is a
 * WorkflowRun with its step log. Live runs go through StepPolicy (argument
 * checks, retries for reads, effects at most once); a failed run can be
 * resumed, reusing its completed effect steps.
 *
 * For a saved workflow it also keeps the health count: a success resets
 * it, and workflows.failures_before_repair failures in a row mark the
 * workflow as needing repair (hidden from the brain until fixed).
 */
class WorkflowEngine
{
    public function __construct(private readonly ToolRegistry $registry) {}

    /**
     * $gateExternal sends every external step through the approval gate
     * (see StepPolicy).
     *
     * @param  array<string, mixed>  $graph
     * @param  array<string, mixed>  $parameters
     * @return array{result: RunResult, run: WorkflowRun}
     */
    public function run(array $graph, array $parameters, int $userId, ?Workflow $workflow = null, ?WorkflowRun $resume = null, bool $gateExternal = false): array
    {
        $record = $this->start($graph, $parameters, $userId, $workflow, WorkflowRun::LIVE, $resume);
        $policy = new StepPolicy($userId, $record->id, self::reusable($resume), $gateExternal);
        $result = (new GraphRunner($this->registry, $policy))->run($graph, $parameters);

        $this->finish($record, $result);

        if ($workflow !== null) {
            $this->health($workflow, $result);
        }

        return ['result' => $result, 'run' => $record];
    }

    /**
     * Read-only steps run for real; effect steps only validate and describe.
     *
     * @param  array<string, mixed>  $graph
     * @param  array<string, mixed>  $parameters
     * @return array{result: RunResult, run: WorkflowRun}
     */
    public function dryRun(array $graph, array $parameters, int $userId, ?Workflow $workflow = null): array
    {
        $record = $this->start($graph, $parameters, $userId, $workflow, WorkflowRun::DRY, null);
        $result = GraphRunner::dry($this->registry)->run($graph, $parameters);

        $this->finish($record, $result);

        return ['result' => $result, 'run' => $record];
    }

    /**
     * Steps that completed in a run, by path, so resuming it never repeats
     * an effect. StepPolicy reuses one only for the same tool at the same
     * path (a repaired graph may have moved things).
     *
     * @return array<string, array{tool: string, result: array<string, mixed>}>
     */
    public static function reusable(?WorkflowRun $run): array
    {
        if ($run === null || $run->mode !== WorkflowRun::LIVE) {
            return [];
        }

        $reuse = [];

        foreach ($run->steps ?? [] as $step) {
            if (in_array($step['mode'] ?? null, ['run', 'retried', 'reused'], true) && is_array($step['result'] ?? null) && ! isset($step['result']['error'])) {
                $reuse[(string) $step['path']] = ['tool' => (string) $step['tool'], 'result' => $step['result']];
            }
        }

        return $reuse;
    }

    /**
     * @param  array<string, mixed>  $graph
     * @param  array<string, mixed>  $parameters
     */
    private function start(array $graph, array $parameters, int $userId, ?Workflow $workflow, string $mode, ?WorkflowRun $resume): WorkflowRun
    {
        return WorkflowRun::create([
            'user_id' => $userId,
            'workflow_id' => $workflow?->id,
            'resumed_from_id' => $resume?->id,
            'mode' => $mode,
            'status' => 'running',
            'graph' => $graph,
            'parameters' => $parameters,
        ]);
    }

    private function finish(WorkflowRun $record, RunResult $result): void
    {
        $record->update([
            'status' => $result->status,
            'steps' => array_map(fn (array $step): array => [...$step, 'result' => self::capped($step['result'])], $result->steps),
            'failure' => $result->failure,
            'message' => $result->message !== null ? mb_substr($result->message, 0, 500) : null,
            'finished_at' => CarbonImmutable::now(),
        ]);
    }

    private function health(Workflow $workflow, RunResult $result): void
    {
        $failures = $result->ok() ? 0 : $workflow->consecutive_failures + 1;
        $limit = (int) config('workflows.failures_before_repair', 2);

        $workflow->update([
            'runs' => $workflow->runs + 1,
            'last_run_at' => CarbonImmutable::now(),
            'consecutive_failures' => $failures,
            ...($failures >= $limit && $workflow->status !== Workflow::BROKEN ? ['status' => Workflow::NEEDS_REPAIR] : []),
        ]);
    }

    /**
     * Keeps the step log small: an oversized result is replaced by a note.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private static function capped(array $result): array
    {
        $json = (string) json_encode($result, JSON_UNESCAPED_UNICODE);

        return strlen($json) <= 20000 ? $result : ['truncated' => true, 'bytes' => strlen($json)];
    }
}
