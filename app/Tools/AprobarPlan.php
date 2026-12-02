<?php

namespace App\Tools;

use App\Approvals\ApprovalGate;
use App\Approvals\Effect;
use App\Models\User;
use App\Models\WorkflowPlan;
use App\Tools\Contracts\DeclaresEffect;
use App\Tools\Contracts\DescribesOutput;
use App\Tools\Contracts\Routable;
use App\Tools\Contracts\Tool;
use App\Workflows\PlanApproval;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Records the user's answer to a pending plan. Approval counts only as the
 * owner's own short "yes" in the same session, typed after the plan was
 * shown (the same rule as confirmar_accion); then the plan runs and, when
 * it works, is saved as a workflow (or replaces the one it repairs).
 *
 * Internal here: the plan's approval is this owner-typed yes, which only
 * runs reads and Skynet's own writes directly. Every external step of the
 * plan asks on its own when reached, through the approval gate, with a
 * server-written summary of the exact call (PlanApproval).
 */
class AprobarPlan implements DeclaresEffect, DescribesOutput, Routable, Tool
{
    // PlanApproval is resolved when called: it needs the tool registry,
    // which holds this tool.
    public function __construct(private readonly ApprovalGate $gate) {}

    public function name(): string
    {
        return 'aprobar_plan';
    }

    /** Offered only while a plan waits for an answer in the session. */
    public function routes(): array
    {
        return ['auto.plan_pendiente'];
    }

    public function outputSchema(): array
    {
        return Schema::any('El resultado de la ejecución y, si se guardó, el flujo');
    }

    public function description(): string
    {
        return 'Registra la respuesta del usuario al plan que le mostraste (status plan_pendiente). '
            .'aprobar=true solo si el usuario acaba de decir claramente que sí; entonces se ejecuta y se guarda como flujo. '
            .'aprobar=false si dice que no o quiere cambios.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'plan_id' => ['type' => 'integer', 'description' => 'El plan_id devuelto por planificar_flujo'],
                'aprobar' => ['type' => 'boolean', 'description' => 'true si el usuario aprueba, false si no'],
                'guardar' => ['type' => 'boolean', 'description' => 'Guardarlo como flujo para repetirlo; por defecto true'],
            ],
            'required' => ['plan_id', 'aprobar'],
        ];
    }

    public function effect(): Effect
    {
        return Effect::Internal;
    }

    public function describe(array $args): string
    {
        return (($args['aprobar'] ?? false) === true ? 'Aprobar y ejecutar' : 'Rechazar').' el plan '.(is_int($args['plan_id'] ?? null) ? '#'.$args['plan_id'] : '');
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function execute(array $args): array
    {
        if (! is_int($args['plan_id'] ?? null) || ! is_bool($args['aprobar'] ?? null)) {
            throw new InvalidArgumentException('aprobar_plan requires an integer plan_id and a boolean aprobar.');
        }

        $plan = WorkflowPlan::query()->find($args['plan_id']);
        $session = $this->gate->sessionId();

        if ($plan === null || $plan->session_id !== $session) {
            return ['error' => 'plan_no_encontrado'];
        }

        if ($plan->status !== WorkflowPlan::PENDING) {
            return ['error' => 'ya_decidido', 'estado' => $plan->status];
        }

        $turn = $this->gate->turnStartedAt();

        if ($turn === null || $plan->created_at === null || ! $plan->created_at->lessThan($turn->startOfSecond())) {
            return ['error' => 'esperando_respuesta_del_usuario',
                'instrucciones' => 'Enseña el plan al usuario y espera su respuesta antes de aprobarlo.'];
        }

        if (! $args['aprobar']) {
            $plan->update(['status' => WorkflowPlan::REJECTED, 'decided_at' => CarbonImmutable::now()]);

            return ['status' => 'rechazado', 'instrucciones' => 'Pregunta al usuario qué quiere cambiar y vuelve a llamar a planificar_flujo con el objetivo corregido.'];
        }

        if (! ConfirmarAccion::isAffirmative((string) $this->gate->userMessage())) {
            return ['error' => 'aprobacion_no_valida',
                'instrucciones' => 'No se ha aprobado. Pide al usuario un "sí" claro a estos pasos.'];
        }

        $outcome = app(PlanApproval::class)->approve($plan, User::query()->findOrFail($plan->user_id), ($args['guardar'] ?? true) !== false);
        $run = $outcome['result'];

        return [
            ...($run->ok() ? [] : ['error' => 'paso_fallido']),
            ...$run->pendingApproval(),
            'ejecucion' => $outcome['run']->id,
            ...$run->toArray(),
            ...($outcome['saved'] !== null ? ['flujo' => $outcome['saved']] : []),
        ];
    }
}
