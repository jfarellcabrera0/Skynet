<?php

namespace App\Tools;

use App\Approvals\ApprovalGate;
use App\Approvals\Effect;
use App\Models\User;
use App\Tools\Contracts\DeclaresEffect;
use App\Tools\Contracts\DescribesOutput;
use App\Tools\Contracts\HasExampleArguments;
use App\Tools\Contracts\Routable;
use App\Tools\Contracts\Tool;
use App\Workflows\Planner;

/**
 * Plans a multi-step request as a workflow (App\Workflows\Planner): checks
 * for a saved one first, builds the graph with the brain and Laya, dry-runs
 * it and returns the steps for the user to approve with aprobar_plan.
 *
 * Internal effect: it stores a draft plan and a dry-run record; the dry run
 * changes nothing else.
 */
class PlanificarFlujo implements DeclaresEffect, DescribesOutput, HasExampleArguments, Routable, Tool
{
    // The planner is resolved when called: it needs the tool registry,
    // which holds this tool.
    public function __construct(private readonly ApprovalGate $gate) {}

    public function name(): string
    {
        return 'planificar_flujo';
    }

    /** Always offered: complex requests can come from any branch of the tree. */
    public function routes(): array
    {
        return ['auto.siempre'];
    }

    public function outputSchema(): array
    {
        return Schema::object([
            'status' => Schema::string('plan_pendiente o flujo_existente'),
            'plan_id' => Schema::integer(),
            'pasos' => Schema::list(Schema::string()),
            'ensayo' => Schema::list(Schema::string()),
        ], ['status']);
    }

    public function description(): string
    {
        return 'Planifica una tarea de varios pasos encadenados (o algo que el usuario quiera repetir) como un flujo: '
            .'elige las herramientas, lo ensaya sin hacer cambios y devuelve los pasos para que el usuario los apruebe. '
            .'objetivo: la petición completa, con todos los datos que sepas (fechas, nombres, lugares).';
    }

    public function exampleArguments(): array
    {
        return ['objetivo' => 'Prueba: busca mis emails de Amazon de esta semana y dime qué paquetes llegan mañana'];
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'objetivo' => ['type' => 'string', 'description' => 'La petición completa, con todos los datos conocidos'],
            ],
            'required' => ['objetivo'],
        ];
    }

    public function effect(): Effect
    {
        return Effect::Internal;
    }

    public function describe(array $args): string
    {
        return 'Planificar un flujo: '.(is_string($args['objetivo'] ?? null) ? mb_substr($args['objetivo'], 0, 200) : '');
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function execute(array $args): array
    {
        return app(Planner::class)->plan(
            is_string($args['objetivo'] ?? null) ? $args['objetivo'] : '',
            User::query()->firstOrFail()->id,
            $this->gate->sessionId(),
        );
    }
}
