<?php

namespace App\Workflows;

use App\Models\Workflow;
use App\Models\WorkflowPlan;
use App\Models\WorkflowRun;
use App\Models\WorkflowVersion;
use App\Workflows\Graph\WorkflowGraph;

/**
 * Repairs saved workflows (docs/workflows.md, "Repair").
 *
 * When a run fails because of the graph itself (a reference to a field that
 * isn't there, arguments a tool rejects, a tool that no longer exists), the
 * planner is asked for a corrected graph, built from the failure, and the
 * fix comes back as a plan for the user to approve (aprobar_plan). Missing
 * data (no results, a service down) is not a graph problem and isn't
 * repaired.
 *
 * Applying an approved fix keeps the old graph as a WorkflowVersion and
 * bumps the workflow's version; the workflow is active again.
 */
class WorkflowRepair
{
    /** Failures a new graph can fix. */
    public const REPAIRABLE = ['invalid_arguments', 'reference_failed', 'not_a_list', 'unknown_tool', 'invalid_step', 'execution_failed'];

    public function __construct(private readonly WorkflowRecorder $recorder) {}

    /**
     * A repair plan for a failure, or null when the failure isn't the
     * graph's fault. An existing pending repair of the workflow is reused.
     *
     * @param  array<string, mixed>  $failure  RunResult::$failure
     * @param  array<string, mixed>  $parameters  the failed run's parameters
     * @return array<string, mixed>|null the planner's result for the brain
     */
    public function propose(Workflow $workflow, array $failure, array $parameters, ?string $sessionId): ?array
    {
        if (! in_array($failure['error'] ?? null, self::REPAIRABLE, true)) {
            return null;
        }

        $pending = WorkflowPlan::query()->where('workflow_id', $workflow->id)->where('status', WorkflowPlan::PENDING)->latest('id')->first();

        if ($pending !== null && $pending->session_id === $sessionId) {
            return ['status' => 'plan_pendiente', 'plan_id' => $pending->id, 'nombre' => $pending->name,
                'instrucciones' => 'Ya hay un arreglo propuesto para este flujo; pregúntale al usuario si lo aplica (aprobar_plan).'];
        }

        $result = app(Planner::class)->plan($workflow->description, $workflow->user_id, $sessionId, [
            'workflow' => $workflow,
            'failure' => $failure,
            'parameters' => $parameters,
        ]);

        if (($result['status'] ?? null) === 'plan_pendiente') {
            $result['instrucciones'] = 'El flujo «'.$workflow->name.'» ha fallado ('.$failure['error'].' en el paso '.($failure['path'] ?? '?').'). '
                .'He preparado un arreglo: explícale al usuario en lenguaje sencillo qué falló y qué cambia, y pregúntale si lo aplica. '
                .'Si dice que sí, llama a aprobar_plan con este plan_id y aprobar=true.';
        }

        return $result;
    }

    /**
     * The failure to repair a workflow from: its last failed live run, or a
     * missing tool when it was marked broken without one.
     *
     * @return array{failure: array<string, mixed>, parameters: array<string, mixed>}|null
     */
    public function lastFailure(Workflow $workflow): ?array
    {
        $run = WorkflowRun::query()->where('workflow_id', $workflow->id)->where('mode', WorkflowRun::LIVE)
            ->where('status', 'failed')->latest('id')->first();

        if ($run !== null && is_array($run->failure)) {
            return ['failure' => $run->failure, 'parameters' => $run->parameters];
        }

        if ($workflow->status === Workflow::BROKEN) {
            return ['failure' => ['path' => '?', 'id' => '?', 'tool' => null, 'error' => 'unknown_tool', 'message' => 'Una herramienta del flujo ya no existe.'], 'parameters' => []];
        }

        return null;
    }

    /**
     * Replaces the workflow's graph with an approved repair, keeping the old
     * one as a version.
     */
    public function apply(WorkflowPlan $plan, Workflow $workflow): Workflow
    {
        WorkflowVersion::create([
            'workflow_id' => $workflow->id,
            'version' => $workflow->version,
            'graph' => $workflow->graph(),
            'parameters' => $workflow->parameters,
            'replaced_by_plan_id' => $plan->id,
        ]);

        $steps = WorkflowGraph::flatten($plan->graph);

        $workflow->update([
            'graph' => $plan->graph,
            'steps' => $steps,
            'signature' => WorkflowRecorder::signatureOf($steps),
            'parameters' => array_map(fn (array $p): array => [
                'name' => $p['name'],
                'description' => trim($p['description'].' (p. ej. '.mb_substr($p['ejemplo'], 0, 60).')'),
            ], $plan->parameters),
            'version' => $workflow->version + 1,
            'status' => Workflow::ACTIVE,
            'consecutive_failures' => 0,
        ]);

        $this->recorder->mirror($workflow->fresh() ?? $workflow);

        return $workflow;
    }

    /**
     * The last failed live run of a workflow, to resume after a repair
     * (completed effect steps are reused, never repeated).
     */
    public static function failedRun(Workflow $workflow): ?WorkflowRun
    {
        return WorkflowRun::query()->where('workflow_id', $workflow->id)->where('mode', WorkflowRun::LIVE)
            ->where('status', 'failed')->latest('id')->first();
    }
}
