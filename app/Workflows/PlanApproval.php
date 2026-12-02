<?php

namespace App\Workflows;

use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowPlan;
use App\Models\WorkflowRun;
use App\Workflows\Graph\RunResult;
use Carbon\CarbonImmutable;

/**
 * What happens when the user approves a plan: it runs live with the values
 * from the request, and when the run works (done, stopped on purpose, or
 * waiting for a step's own approval) it is saved as a workflow, so next
 * time it runs without planning.
 *
 * In this first run every external step still goes through the approval
 * gate (server-written summary of the exact call, phone notification,
 * owner-typed yes): the yes that approved the plan answered the brain's
 * paraphrase, which content the brain read could have steered. Later runs
 * of the saved workflow are approved with GraphDescriber's own summary.
 *
 * A repair (a plan for an existing workflow) resumes the run that failed,
 * reusing its completed effect steps, and replaces the workflow's graph
 * when it works (WorkflowRepair::apply).
 */
class PlanApproval
{
    public function __construct(
        private readonly WorkflowEngine $engine,
        private readonly WorkflowRecorder $recorder,
        private readonly WorkflowRepair $repairs,
    ) {}

    /**
     * @return array{result: RunResult, run: WorkflowRun, saved: array<string, mixed>|null}
     */
    public function approve(WorkflowPlan $plan, User $user, bool $save = true): array
    {
        $plan->update(['status' => WorkflowPlan::APPROVED, 'decided_at' => CarbonImmutable::now()]);

        $workflow = $plan->workflow_id !== null ? Workflow::query()->find($plan->workflow_id) : null;

        if ($workflow !== null) {
            ['result' => $result, 'run' => $run] = $this->engine->run($plan->graph, $plan->parameterValues(), $user->id, $workflow, WorkflowRepair::failedRun($workflow), gateExternal: true);
            $saved = null;

            if ($result->ok()) {
                $repaired = $this->repairs->apply($plan, $workflow);
                $saved = ['status' => 'reparado', 'herramienta' => $repaired->toolName(), 'version' => $repaired->version];
            }

            return ['result' => $result, 'run' => $run, 'saved' => $saved];
        }

        ['result' => $result, 'run' => $run] = $this->engine->run($plan->graph, $plan->parameterValues(), $user->id, gateExternal: true);

        $saved = $save && $result->ok() ? $this->save($plan, $user) : null;

        return ['result' => $result, 'run' => $run, 'saved' => $saved];
    }

    /**
     * @return array<string, mixed>
     */
    private function save(WorkflowPlan $plan, User $user): array
    {
        $params = array_map(fn (array $p): array => [
            'name' => $p['name'],
            'description' => trim($p['description'].' (p. ej. '.mb_substr($p['ejemplo'], 0, 60).')'),
        ], $plan->parameters);

        // A taken name gets a number rather than failing the save.
        for ($i = 1; $i <= 9; $i++) {
            $name = $i === 1 ? $plan->name : mb_substr($plan->name, 0, 27).'_'.$i;
            $saved = $this->recorder->store($user, $name, $plan->description, $params, $plan->graph);

            if (($saved['error'] ?? null) !== 'nombre_en_uso') {
                return $saved;
            }
        }

        return ['error' => 'nombre_en_uso'];
    }
}
