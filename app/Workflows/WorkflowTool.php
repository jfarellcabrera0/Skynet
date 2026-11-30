<?php

namespace App\Workflows;

use App\Approvals\ApprovalGate;
use App\Approvals\Effect;
use App\Models\Workflow;
use App\Tools\Contracts\DeclaresEffect;
use App\Tools\Contracts\DescribesOutput;
use App\Tools\Contracts\HasExampleArguments;
use App\Tools\Contracts\Routable;
use App\Tools\Contracts\Tool;
use App\Tools\Schema;
use App\Tools\ToolRegistry;
use App\Workflows\Graph\GraphDescriber;
use App\Workflows\Graph\RefResolver;
use App\Workflows\Graph\UnresolvedReference;
use App\Workflows\Graph\WorkflowGraph;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A saved workflow, exposed as one tool: one call runs its graph with the
 * given parameters, no re-planning (docs/workflows.md).
 *
 * Its effect is the strongest effect of its steps, so the approval gate
 * asks once for the whole workflow when any step is external; the steps
 * then run directly. A step whose tool is gone marks the workflow broken.
 */
class WorkflowTool implements DeclaresEffect, DescribesOutput, HasExampleArguments, Routable, Tool
{
    public function __construct(private readonly Workflow $workflow) {}

    public function name(): string
    {
        return $this->workflow->toolName();
    }

    /** Routing tree position (config/routing.php, docs/tool-routing.md). */
    public function routes(): array
    {
        return ['flujo.'.$this->name()];
    }

    public function outputSchema(): array
    {
        return Schema::any('Los resultados de cada paso del flujo');
    }

    public function description(): string
    {
        return 'Flujo guardado por el usuario: '.$this->workflow->description
            .' (ejecuta '.implode(' → ', array_column(WorkflowGraph::flatten($this->workflow->graph()), 'tool')).'). '
            .'Úsalo cuando el usuario pida exactamente esto.';
    }

    /**
     * The values used in the turn the workflow was saved from: the recorder
     * keeps each one in the parameter description as "p. ej. <value>".
     */
    public function exampleArguments(): array
    {
        $args = [];

        foreach ($this->workflow->parameters as $param) {
            $args[$param['name']] = preg_replace('/^p\. ej\. /u', '', (string) $param['description']);
        }

        return $args;
    }

    public function schema(): array
    {
        $properties = [];

        foreach ($this->workflow->parameters as $param) {
            $properties[$param['name']] = ['type' => 'string', 'description' => $param['description']];
        }

        return [
            'type' => 'object',
            'properties' => $properties === [] ? new \stdClass : $properties,
            'required' => array_column($this->workflow->parameters, 'name'),
        ];
    }

    public function effect(): Effect
    {
        return WorkflowGraph::effect($this->workflow->graph(), app(ToolRegistry::class));
    }

    public function describe(array $args): string
    {
        // Show what will really run: each step in plain words, with the
        // parameters and dates filled in.
        $lines = GraphDescriber::lines($this->workflow->graph(), $args, app(ToolRegistry::class));
        $numbered = array_map(fn (string $line, int $i): string => ($i + 1).') '.trim($line), $lines, array_keys($lines));

        return mb_substr('Ejecutar el flujo «'.$this->workflow->name.'»: '.implode('; ', $numbered), 0, 500);
    }

    /**
     * Every step's own checks (e.g. allowed calendars) run before the gate
     * asks, for the steps whose arguments are already known.
     *
     * @param  array<string, mixed>  $args
     */
    public function validate(array $args): void
    {
        $registry = app(ToolRegistry::class);
        $now = CarbonImmutable::now((string) config('app.assistant_timezone'));

        foreach (WorkflowGraph::toolNodes($this->workflow->graph()) as $node) {
            $name = (string) $node['tool'];

            if (! $registry->has($name) || ! method_exists($registry->get($name), 'validate')) {
                continue;
            }

            try {
                $filled = RefResolver::fill(is_array($node['args'] ?? null) ? $node['args'] : [], ['param' => $args], $now);
            } catch (UnresolvedReference) {
                continue; // depends on an earlier step's result
            }

            $registry->get($name)->validate($filled);
        }
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function execute(array $args): array
    {
        $parameters = [];

        foreach ($this->workflow->parameters as $param) {
            $value = $args[$param['name']] ?? null;

            if (! is_scalar($value) || (string) $value === '') {
                throw new InvalidArgumentException("{$this->name()} requires {$param['name']}.");
            }

            $parameters[$param['name']] = (string) $value;
        }

        $registry = app(ToolRegistry::class);
        $graph = $this->workflow->graph();

        foreach (WorkflowGraph::toolNodes($graph) as $node) {
            if (! $registry->has((string) $node['tool'])) {
                $this->workflow->update(['status' => Workflow::BROKEN]);
                $failure = ['path' => (string) $node['id'], 'id' => (string) $node['id'], 'tool' => (string) $node['tool'], 'error' => 'unknown_tool', 'message' => "La herramienta [{$node['tool']}] ya no existe."];

                return array_filter(['error' => 'flujo_roto', 'herramienta' => $node['tool'],
                    'instrucciones' => 'Una herramienta de este flujo ya no existe; el flujo se ha desactivado.',
                    'reparacion' => $this->repair($failure, $parameters)]);
            }
        }

        ['result' => $run, 'run' => $record] = app(WorkflowEngine::class)->run($graph, $parameters, $this->workflow->user_id, $this->workflow);

        // A failed step surfaces as an error, so the model reports it; a step
        // waiting for approval surfaces as a pending approval, so the model
        // asks the user and calls confirmar_accion with its accion_id.
        // A failure caused by the graph itself comes back with a proposed fix.
        $repair = ! $run->ok() && $run->failure !== null ? $this->repair($run->failure, $parameters) : null;

        return array_filter([
            ...($run->ok() ? [] : ['error' => 'paso_fallido']),
            ...$run->pendingApproval(),
            'flujo' => $this->workflow->name,
            'ejecucion' => $record->id,
            ...$run->toArray(),
            'reparacion' => $repair,
        ], fn (mixed $v): bool => $v !== null);
    }

    /**
     * @param  array<string, mixed>  $failure
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>|null
     */
    private function repair(array $failure, array $parameters): ?array
    {
        try {
            return app(WorkflowRepair::class)->propose($this->workflow->fresh() ?? $this->workflow, $failure, $parameters, app(ApprovalGate::class)->sessionId());
        } catch (\Throwable) {
            return null; // the failure is still reported
        }
    }
}
