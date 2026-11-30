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
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A saved workflow, exposed as one tool: one call replays the whole chain
 * of tool calls with the given parameters, no re-planning.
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
            .' (ejecuta '.implode(' → ', array_column($this->workflow->steps, 'tool')).'). '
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
        $registry = app(ToolRegistry::class);
        $effect = Effect::Read;

        foreach ($this->workflow->steps as $step) {
            if (! $registry->has($step['tool'])) {
                continue;
            }

            $stepEffect = ApprovalGate::effectOf($registry->get($step['tool']));

            if ($stepEffect === Effect::External) {
                return Effect::External;
            }

            if ($stepEffect === Effect::Internal) {
                $effect = Effect::Internal;
            }
        }

        return $effect;
    }

    public function describe(array $args): string
    {
        // Show what will really run: each step, described by its own tool
        // when it has an effect, with the parameters filled in.
        $values = [];

        foreach ($this->workflow->parameters as $param) {
            $value = $args[$param['name']] ?? null;
            $values['{{'.$param['name'].'}}'] = is_scalar($value) ? (string) $value : '';
        }

        $registry = app(ToolRegistry::class);
        $steps = [];

        foreach ($this->workflow->steps as $i => $step) {
            $filled = self::fill($step['arguments'], $values);
            $tool = $registry->has($step['tool']) ? $registry->get($step['tool']) : null;

            $steps[] = ($i + 1).') '.($tool instanceof DeclaresEffect
                ? $tool->describe($filled)
                : $step['tool'].' '.mb_substr((string) json_encode($filled, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 150));
        }

        return mb_substr('Ejecutar el flujo «'.$this->workflow->name.'»: '.implode('; ', $steps), 0, 500);
    }

    /**
     * Every external step's own checks (e.g. allowed calendars) run before
     * the gate asks.
     *
     * @param  array<string, mixed>  $args
     */
    public function validate(array $args): void
    {
        $values = [];

        foreach ($this->workflow->parameters as $param) {
            $value = $args[$param['name']] ?? null;
            $values['{{'.$param['name'].'}}'] = is_scalar($value) ? (string) $value : '';
        }

        $registry = app(ToolRegistry::class);

        foreach ($this->workflow->steps as $step) {
            if ($registry->has($step['tool']) && method_exists($registry->get($step['tool']), 'validate')) {
                $registry->get($step['tool'])->validate(self::fill($step['arguments'], $values));
            }
        }
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function execute(array $args): array
    {
        $values = [];

        foreach ($this->workflow->parameters as $param) {
            $value = $args[$param['name']] ?? null;

            if (! is_scalar($value) || (string) $value === '') {
                throw new InvalidArgumentException("{$this->name()} requires {$param['name']}.");
            }

            $values['{{'.$param['name'].'}}'] = (string) $value;
        }

        $registry = app(ToolRegistry::class);
        $results = [];

        foreach ($this->workflow->steps as $step) {
            if (! $registry->has($step['tool'])) {
                $this->workflow->update(['status' => Workflow::BROKEN]);

                return ['error' => 'flujo_roto', 'herramienta' => $step['tool'],
                    'instrucciones' => 'Una herramienta de este flujo ya no existe; el flujo se ha desactivado.'];
            }

            $arguments = self::fill($step['arguments'], $values);
            $result = $registry->get($step['tool'])->execute($arguments);
            $results[] = ['herramienta' => $step['tool'], 'resultado' => $result];

            if (isset($result['error'])) {
                break;
            }
        }

        $this->workflow->update(['runs' => $this->workflow->runs + 1, 'last_run_at' => CarbonImmutable::now()]);

        return ['flujo' => $this->workflow->name, 'pasos' => $results];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, string>  $values
     * @return array<string, mixed>
     */
    private static function fill(array $arguments, array $values): array
    {
        $walk = function (mixed $node) use (&$walk, $values): mixed {
            if (is_array($node)) {
                return array_map($walk, $node);
            }

            return is_string($node) ? strtr($node, $values) : $node;
        };

        return $walk($arguments);
    }
}
