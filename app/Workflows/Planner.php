<?php

namespace App\Workflows;

use App\Models\Workflow;
use App\Models\WorkflowPlan;
use App\Routing\DecisionEngine;
use App\Routing\DecisionEngineException;
use App\Routing\RoutingTree;
use App\Routing\ToolRouter;
use App\Services\Brain\ChatModel;
use App\Services\Brain\StructuredChatModel;
use App\Tools\Contracts\DescribesOutput;
use App\Tools\Schema;
use App\Tools\ToolRegistry;
use App\Workflows\Graph\GraphDescriber;
use App\Workflows\Graph\GraphValidator;
use App\Workflows\Graph\RunResult;
use App\Workflows\Graph\WorkflowGraph;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Plans a workflow for a request, with the brain and Laya together
 * (docs/workflows.md, "Planning"):
 *
 * 1. Laya checks whether a saved workflow already does this; if so, the
 *    brain is told to run it instead.
 * 2. Laya routes the objective to the branches of the tool tree it needs;
 *    those tools head the catalog of inputs and outputs the brain gets.
 * 3. The brain writes the graph (JSON constrained when the backend can).
 * 4. The graph is validated and dry-run (reads for real, writes only
 *    described); problems or a plan bug in the dry run go back to the brain
 *    for a corrected graph, up to workflows.plan_attempts in all.
 * 5. The plan is stored pending, and its steps come back in plain words for
 *    the user to approve (aprobar_plan).
 */
class Planner
{
    /** Dry-run errors that mean the graph is wrong, not that data is missing. */
    private const PLAN_BUGS = ['invalid_arguments', 'reference_failed', 'not_a_list', 'unknown_tool', 'execution_failed', 'invalid_step'];

    /** Tools a plan may not use besides WorkflowGraph::FORBIDDEN_TOOLS. */
    private const PLANNING_TOOLS = ['planificar_flujo', 'aprobar_plan'];

    public function __construct(
        private readonly ToolRegistry $registry,
        private readonly ToolRouter $router,
        private readonly DecisionEngine $decision,
        private readonly ChatModel $brain,
        private readonly WorkflowEngine $engine,
        private readonly GraphValidator $validator,
    ) {}

    /**
     * @param  array<string, mixed>|null  $repair  for a repair: ['workflow' => Workflow, 'failure' => array]
     * @return array<string, mixed> the tool result for the brain
     */
    public function plan(string $objective, int $userId, ?string $sessionId, ?array $repair = null): array
    {
        $objective = trim(mb_substr($objective, 0, 1000));

        if ($objective === '') {
            return ['error' => 'objetivo_vacio', 'instrucciones' => 'Describe la tarea completa en `objetivo`.'];
        }

        if ($repair === null && ($existing = $this->existing($objective)) !== null) {
            if ($existing->status !== Workflow::ACTIVE) {
                $repairs = app(WorkflowRepair::class);
                $last = $repairs->lastFailure($existing);
                $proposal = $last !== null ? $repairs->propose($existing, $last['failure'], $last['parameters'], $sessionId) : null;

                if ($proposal !== null) {
                    return $proposal;
                }
            }

            return [
                'status' => 'flujo_existente',
                'herramienta' => $existing->toolName(),
                'parametros' => $existing->parameters,
                'instrucciones' => 'Ya hay un flujo guardado que hace esto. Llama a '.$existing->toolName().' con sus parámetros en vez de planificar uno nuevo.',
            ];
        }

        $tools = $this->tools($objective, $repair);
        $messages = [
            ['role' => 'system', 'content' => $this->instructions($tools)],
            ['role' => 'user', 'content' => $this->request($objective, $repair)],
        ];

        $attempts = max(1, (int) config('workflows.plan_attempts', 3));
        $draft = null;
        $check = ['problems' => [], 'warnings' => []];
        $dry = null;
        $dryRunId = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $draft = self::normalise($this->ask($messages));
                $draft['parametros'] = self::withValues($draft['parametros'], (array) ($repair['parameters'] ?? []));
            } catch (\RuntimeException $e) {
                return ['error' => 'planificador_no_disponible', 'detalle' => mb_substr($e->getMessage(), 0, 200)];
            }

            $check = $this->validator->validate($draft['grafo'], array_column($draft['parametros'], 'name'));

            if ($check['problems'] !== []) {
                $messages[] = ['role' => 'assistant', 'content' => (string) json_encode($draft, JSON_UNESCAPED_UNICODE)];
                $messages[] = ['role' => 'user', 'content' => "That graph has problems:\n- ".implode("\n- ", array_slice($check['problems'], 0, 8))."\nReturn the whole corrected JSON."];

                continue;
            }

            ['result' => $dry, 'run' => $run] = $this->engine->dryRun($draft['grafo'], self::values($draft['parametros']), $userId);
            $dryRunId = $run->id;

            $failure = $dry->failure;

            if ($failure !== null && in_array($failure['error'], self::PLAN_BUGS, true) && $attempt < $attempts) {
                $messages[] = ['role' => 'assistant', 'content' => (string) json_encode($draft, JSON_UNESCAPED_UNICODE)];
                $messages[] = ['role' => 'user', 'content' => 'The dry run failed at step ['.$failure['path'].']: '.$failure['error'].' — '.mb_substr($failure['message'], 0, 300)."\nReturn the whole corrected JSON."];

                continue;
            }

            break;
        }

        if ($check['problems'] !== []) {
            return ['error' => 'plan_no_valido', 'problemas' => array_slice($check['problems'], 0, 5),
                'instrucciones' => 'No he conseguido un plan válido. Díselo al usuario y pregúntale si quiere hacerlo paso a paso.'];
        }

        WorkflowPlan::query()->where('session_id', $sessionId)->where('status', WorkflowPlan::PENDING)
            ->update(['status' => WorkflowPlan::SUPERSEDED, 'decided_at' => CarbonImmutable::now()]);

        $plan = WorkflowPlan::create([
            'user_id' => $userId,
            'session_id' => $sessionId,
            'workflow_id' => $repair !== null ? $repair['workflow']->id : null,
            'dry_run_id' => $dryRunId,
            'objective' => $objective,
            'name' => $draft['nombre'],
            'description' => $draft['descripcion'],
            'parameters' => $draft['parametros'],
            'graph' => $draft['grafo'],
            'status' => WorkflowPlan::PENDING,
        ]);

        return [
            'status' => 'plan_pendiente',
            'plan_id' => $plan->id,
            'nombre' => $plan->name,
            'descripcion' => $plan->description,
            'pasos' => GraphDescriber::lines($plan->graph, $plan->parameterValues(), $this->registry),
            'ensayo' => $dry !== null ? self::rehearsal($dry) : [],
            'avisos' => array_slice($check['warnings'], 0, 5),
            'instrucciones' => 'Explica estos pasos al usuario en lenguaje sencillo (qué hará, no qué herramientas usa), menciona lo que salió en el ensayo '
                .'y pregúntale si es correcto. Si dice que sí, llama a aprobar_plan con este plan_id y aprobar=true. '
                .'Si quiere cambios, vuelve a llamar a planificar_flujo con el objetivo corregido.',
        ];
    }

    /**
     * The dry run in plain words, one line per step.
     *
     * @return list<string>
     */
    public static function rehearsal(RunResult $dry): array
    {
        $lines = [];

        foreach ($dry->steps as $step) {
            $result = $step['result'];
            $outcome = match (true) {
                isset($result['error']) => 'falló: '.(is_string($result['error']) ? $result['error'] : 'error'),
                in_array($step['mode'], ['simulated', 'predicted'], true) => 'se hará al aprobar',
                default => self::count($result),
            };
            $lines[] = $step['description'].' → '.$outcome;
        }

        if ($dry->status === RunResult::STOPPED && $dry->message !== null) {
            $lines[] = 'Terminaría aquí: '.$dry->message;
        }

        return $lines;
    }

    /**
     * A saved workflow Laya is sure does what the objective asks.
     */
    private function existing(string $objective): ?Workflow
    {
        // Workflows waiting for repair count too: asking for one again
        // should fix it, not build a duplicate.
        $workflows = Workflow::query()->whereIn('status', [Workflow::ACTIVE, Workflow::NEEDS_REPAIR, Workflow::BROKEN])
            ->orderByDesc('runs')->limit(6)->get();

        if ($workflows->isEmpty()) {
            return null;
        }

        $criteria = ['ninguno' => 'otra cosa distinta'];
        foreach ($workflows as $workflow) {
            $criteria[$workflow->toolName()] = mb_substr($workflow->description, 0, 120);
        }

        try {
            $answer = $this->decision->decide(['peticion' => $objective], ['flujo' => [
                'type' => 'choice',
                'instructions' => '¿Qué flujo guardado hace exactamente lo que pide `peticion`?',
                'criteria' => $criteria,
            ]])['flujo'] ?? [];
        } catch (DecisionEngineException) {
            return null;
        }

        $probabilities = array_values(array_filter((array) ($answer['probabilities'] ?? []), 'is_numeric'));
        rsort($probabilities);
        $sure = ($probabilities[0] ?? 0) >= (float) config('routing.thresholds.choice_min', 0.8)
            && ($probabilities[0] ?? 0) - ($probabilities[1] ?? 0) >= (float) config('routing.thresholds.choice_margin', 0.2);
        $choice = $answer['choice'] ?? null;

        return $sure && is_string($choice) && $choice !== 'ninguno'
            ? $workflows->first(fn (Workflow $w): bool => $w->toolName() === $choice)
            : null;
    }

    /**
     * The tools the brain may plan with: every routable tool, with the ones
     * Laya routes the objective to listed first. A plan often crosses
     * branches (the calendar, then travel times), which a route of the whole
     * objective misses, and this is a separate one-off call, so the full
     * catalog (~3k tokens) costs the chat context nothing. For a repair, the
     * tools the workflow already uses are included too.
     *
     * @param  array<string, mixed>|null  $repair
     * @return list<string>
     */
    private function tools(string $objective, ?array $repair): array
    {
        $route = $this->router->route($objective);
        $names = [...($route->tools ?? []), ...RoutingTree::fromConfig($this->registry)->routableTools()];

        if ($repair !== null) {
            $names = [...$names, ...array_column(WorkflowGraph::flatten($repair['workflow']->graph()), 'tool')];
        }

        return array_values(array_filter(array_unique($names), fn (string $name): bool => $this->registry->has($name)
            && ! in_array($name, [...WorkflowGraph::FORBIDDEN_TOOLS, ...self::PLANNING_TOOLS], true)
            && ! str_starts_with($name, 'flujo_')));
    }

    /**
     * @param  list<string>  $tools
     */
    private function instructions(array $tools): string
    {
        $now = CarbonImmutable::now((string) config('app.assistant_timezone'));
        $catalog = implode("\n", array_map(fn (string $name): string => $this->catalogEntry($name), $tools));

        return <<<TXT
        You turn a user's request into a workflow graph for a personal assistant. Answer ONLY the JSON object:
        {"nombre": "short_snake_case", "descripcion": "one Spanish sentence: what it does", "parametros": [{"name": "snake_case", "description": "in Spanish", "ejemplo": "the value in this request"}], "grafo": {"version": 2, "steps": [...]}}

        Steps:
        - tool: {"id": "buscar", "tool": "<name>", "args": {...}}
        - foreach: {"id": "cada", "foreach": "{{buscar.messages}}", "as": "m", "max": 5, "steps": [...]}
        - repeat: {"id": "otra", "repeat": {"max": 3, "until": <condition>}, "steps": [...]}
        - stop: {"id": "fin", "stop": "mensaje en español para el usuario"}
        Any step may have "when": <condition> to run only if it holds.
        Conditions: {"empty": "{{ref}}"}, {"not_empty": "{{ref}}"}, {"eq": ["{{ref}}", value]}, {"ne": [...]}, {"gt": ["{{ref}}", number]}, {"lt": [...]}, {"contains": ["{{ref}}", "texto"]}, {"all": [...]}, {"any": [...]}, {"not": {...}}.
        References: {{param.<name>}}; {{<step id>.<path>}} using only the fields listed under "returns" (numbers index lists: {{buscar.messages.0.id}}); {{m.<field>}} for the current foreach item; dates {{date:today}}, {{date:today+1}}, {{date:today+1 18:00}}, {{date:now+2h}}, {{date:viernes}}; add |<PHP date format> for another format, e.g. {{date:today+1 00:00:00|Y-m-d\\TH:i:sP}} for ISO 8601 with offset.

        Rules:
        - Use only the tools below and only their listed args, with the right types.
        - Values the user may want to change next time become parameters (with the value from this request as "ejemplo").
        - Every step has its own "id"; references use that id, never the tool name ({{buscar.title}}, not {{buscar_web.title}}).
        - "when" and "until" are condition objects, never plain text.
        - Never write an id by hand: reference the step that returns it.
        - Handle "nothing found" with a condition or a stop step; don't guess.
        - Use as few steps as possible. Loops need "max" (at most 20) and can't be nested.
        - Ids: lowercase letters, digits and _, unique.

        Today is {$now->format('l Y-m-d H:i')} ({$now->getTimezone()->getName()}).

        Tools:
        {$catalog}
        TXT;
    }

    /**
     * @param  array<string, mixed>|null  $repair
     */
    private function request(string $objective, ?array $repair): string
    {
        if ($repair === null) {
            return $objective;
        }

        $failure = (array) ($repair['failure'] ?? []);

        return "Repair this saved workflow. What it should do: {$objective}\n"
            .'Current graph: '.json_encode($repair['workflow']->graph(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n"
            .'Current parameters: '.json_encode($repair['workflow']->parameters, JSON_UNESCAPED_UNICODE)."\n"
            .'It failed at step ['.($failure['path'] ?? '?').']: '.($failure['error'] ?? '').' — '.mb_substr((string) ($failure['message'] ?? ''), 0, 300)."\n"
            .'Keep its name and parameters unless the fix needs a change. Return the whole corrected JSON.';
    }

    private function catalogEntry(string $name): string
    {
        $tool = $this->registry->get($name);
        $schema = $tool->schema();
        $required = (array) ($schema['required'] ?? []);
        $args = [];

        foreach (Schema::properties($schema) as $arg => $definition) {
            $type = implode('|', Schema::types($definition)) ?: 'any';
            $args[] = $arg.' ('.$type.(in_array($arg, $required, true) ? ', required' : '').')'
                .(isset($definition['description']) ? ': '.mb_substr((string) $definition['description'], 0, 100) : '');
        }

        $returns = $tool instanceof DescribesOutput ? self::outline($tool->outputSchema()) : '{…}';

        return "- {$name}: ".mb_substr($tool->description(), 0, 220)."\n"
            .'  args: '.($args === [] ? 'none' : implode('; ', $args))."\n"
            .'  returns: '.$returns;
    }

    /**
     * A compact outline of a schema: {messages[]: {id, subject}}.
     *
     * @param  array<string, mixed>  $schema
     */
    public static function outline(array $schema, int $depth = 0): string
    {
        $types = Schema::types($schema);

        if (in_array('array', $types, true)) {
            return '[]'.(is_array($schema['items'] ?? null) ? ' '.self::outline($schema['items'], $depth) : '');
        }

        $properties = Schema::properties($schema);

        if (! in_array('object', $types, true) || $properties === [] || $depth > 2) {
            return implode('|', $types) ?: 'any';
        }

        $fields = [];
        foreach ($properties as $key => $property) {
            $inner = self::outline($property, $depth + 1);
            $fields[] = $key.(str_starts_with($inner, '{') || str_starts_with($inner, '[]') ? ': '.$inner : '');
        }

        return '{'.implode(', ', $fields).'}';
    }

    /**
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<string, mixed>
     */
    private function ask(array $messages): array
    {
        if ($this->brain instanceof StructuredChatModel) {
            return $this->brain->chatJson($messages, self::answerSchema());
        }

        $content = $this->brain->chat($messages)['content'];
        $start = strpos($content, '{');
        $end = strrpos($content, '}');
        $decoded = $start !== false && $end !== false ? json_decode(substr($content, $start, $end - $start + 1), true) : null;

        if (! is_array($decoded)) {
            throw new \RuntimeException('The brain did not answer a JSON plan.');
        }

        return $decoded;
    }

    /** @return array<string, mixed> */
    private static function answerSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'nombre' => ['type' => 'string'],
                'descripcion' => ['type' => 'string'],
                'parametros' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['name' => ['type' => 'string'], 'description' => ['type' => 'string'], 'ejemplo' => ['type' => 'string']],
                    'required' => ['name', 'description', 'ejemplo'],
                ]],
                'grafo' => [
                    'type' => 'object',
                    'properties' => ['steps' => ['type' => 'array', 'items' => self::stepSchema(true)]],
                    'required' => ['steps'],
                ],
            ],
            'required' => ['nombre', 'descripcion', 'parametros', 'grafo'],
        ];
    }

    /**
     * The shape of one step, so a constrained backend can't drop an id or
     * write a condition as text. Loops get one level of inner steps (loops
     * don't nest); the validator checks the rest.
     *
     * @return array<string, mixed>
     */
    private static function stepSchema(bool $withLoops): array
    {
        $properties = [
            'id' => ['type' => 'string'],
            'tool' => ['type' => 'string'],
            'args' => ['type' => 'object'],
            'when' => ['type' => 'object'],
            'stop' => ['type' => 'string'],
        ];

        if ($withLoops) {
            $properties += [
                'foreach' => ['type' => 'string'],
                'as' => ['type' => 'string'],
                'max' => ['type' => 'integer'],
                'repeat' => ['type' => 'object', 'properties' => ['max' => ['type' => 'integer'], 'until' => ['type' => 'object']], 'required' => ['max', 'until']],
                'steps' => ['type' => 'array', 'items' => self::stepSchema(false)],
            ];
        }

        return ['type' => 'object', 'properties' => $properties, 'required' => ['id']];
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return array{nombre: string, descripcion: string, parametros: list<array{name: string, description: string, ejemplo: string}>, grafo: array<string, mixed>}
     */
    private static function normalise(array $answer): array
    {
        $graph = is_array($answer['grafo'] ?? null) ? $answer['grafo'] : [];
        $graph['version'] = WorkflowGraph::VERSION;
        $graph['steps'] = self::steps(is_array($graph['steps'] ?? null) ? $graph['steps'] : []);

        $params = [];
        foreach ((array) ($answer['parametros'] ?? []) as $param) {
            $name = is_array($param) ? Str::slug((string) ($param['name'] ?? ''), '_') : '';

            if ($name !== '') {
                $params[] = [
                    'name' => $name,
                    'description' => mb_substr((string) ($param['description'] ?? ''), 0, 200),
                    'ejemplo' => mb_substr(is_scalar($param['ejemplo'] ?? null) ? (string) $param['ejemplo'] : '', 0, 200),
                ];
            }
        }

        return [
            'nombre' => Str::limit(Str::slug((string) ($answer['nombre'] ?? 'flujo'), '_'), 30, '') ?: 'flujo',
            'descripcion' => mb_substr(trim((string) ($answer['descripcion'] ?? '')), 0, 500),
            'parametros' => $params,
            'grafo' => $graph,
        ];
    }

    /**
     * Fixes a slip small models make: a stop written as a tool call
     * ({"tool": "stop", "args": {"mensaje": …}}) becomes a stop step.
     *
     * @param  array<mixed>  $steps
     * @return array<mixed>
     */
    private static function steps(array $steps): array
    {
        foreach ($steps as $i => $step) {
            if (! is_array($step)) {
                continue;
            }

            if (($step['tool'] ?? null) === 'stop' && ! isset($step['stop'])) {
                $args = is_array($step['args'] ?? null) ? $step['args'] : [];
                $message = $args['mensaje'] ?? $args['message'] ?? $args['texto'] ?? reset($args);
                unset($step['tool'], $step['args']);
                $step['stop'] = is_string($message) && $message !== '' ? $message : 'Listo.';
            }

            if (is_array($step['steps'] ?? null)) {
                $step['steps'] = self::steps($step['steps']);
            }

            $steps[$i] = $step;
        }

        return $steps;
    }

    /**
     * For a repair, the values of the failed run replace the brain's
     * examples, so the fix is rehearsed with what actually failed.
     *
     * @param  list<array{name: string, description: string, ejemplo: string}>  $params
     * @param  array<string, mixed>  $values
     * @return list<array{name: string, description: string, ejemplo: string}>
     */
    private static function withValues(array $params, array $values): array
    {
        foreach ($params as $i => $param) {
            if (is_scalar($values[$param['name']] ?? null)) {
                $params[$i]['ejemplo'] = (string) $values[$param['name']];
            }
        }

        return $params;
    }

    /**
     * @param  list<array{name: string, description: string, ejemplo: string}>  $params
     * @return array<string, string>
     */
    private static function values(array $params): array
    {
        return array_column($params, 'ejemplo', 'name');
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private static function count(array $result): string
    {
        foreach ($result as $value) {
            if (is_array($value) && array_is_list($value)) {
                return count($value) === 0 ? 'sin resultados' : count($value).' resultado'.(count($value) === 1 ? '' : 's');
            }
        }

        return 'ok';
    }
}
