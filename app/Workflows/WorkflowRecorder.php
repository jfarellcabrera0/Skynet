<?php

namespace App\Workflows;

use App\Approvals\ApprovalGate;
use App\Approvals\Effect;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowOffer;
use App\Services\Notes\SkynetVault;
use App\Tools\ToolRegistry;
use App\Workflows\Graph\GraphDescriber;
use App\Workflows\Graph\GraphValidator;
use App\Workflows\Graph\WorkflowGraph;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Offers to save a successful multi-tool turn as a workflow, and saves it.
 *
 * The orchestrator, not the model, decides when to offer: two or more tool
 * calls, none failed or waiting for approval, and no saved workflow with the
 * same chain of tools. Saving turns the turn into a graph (RecordedTurn):
 * named values become parameters, values copied from an earlier result
 * become references to it, and nearby dates become relative.
 */
class WorkflowRecorder
{
    /** Tools that are never part of a recipe. */
    private const EXCLUDED = ['guardar_flujo', 'confirmar_accion', 'guardar_nota', 'planificar_flujo', 'aprobar_plan'];

    private const RESULT_BYTES_CAP = 20000;

    public const OFFER = '¿Quieres que lo guarde como flujo para tenerlo siempre listo?';

    public function __construct(private readonly SkynetVault $vault) {}

    /**
     * @param  list<array{name: string, arguments: array<string, mixed>, result: array<string, mixed>}>  $trace
     */
    public function maybeOffer(User $user, ?string $sessionId, array $trace, string $reply): string
    {
        $steps = self::steps($trace);

        if ($steps === null || count($steps) < 2) {
            return $reply;
        }

        $signature = self::signatureOf($steps);

        if (Workflow::query()->where('user_id', $user->id)->where('signature', $signature)->where('status', Workflow::ACTIVE)->exists()) {
            return $reply;
        }

        WorkflowOffer::create(['user_id' => $user->id, 'session_id' => $sessionId, 'steps' => $steps]);

        // One question, not two: fold it into the follow-up question if the
        // model already asked it.
        $followUp = '¿Quieres saber algo más?';

        if (str_contains($reply, $followUp)) {
            return str_replace($followUp, '¿Quieres saber algo más, o que guarde esto como flujo para tenerlo siempre listo?', $reply);
        }

        return rtrim($reply)."\n\n".self::OFFER;
    }

    /**
     * Save the latest offer of the session as a workflow.
     *
     * @param  array<string, mixed>  $parameters  name => the literal value it replaces
     * @return array<string, mixed>
     */
    public function save(User $user, ?string $sessionId, string $name, string $description, array $parameters): array
    {
        $offer = WorkflowOffer::query()
            ->where('user_id', $user->id)
            ->where('session_id', $sessionId)
            ->whereNull('accepted_at')
            ->where('created_at', '>=', CarbonImmutable::now()->subDay())
            ->orderByDesc('id')
            ->first();

        if ($offer === null) {
            return ['error' => 'nada_que_guardar', 'instrucciones' => 'No hay ningún turno reciente que guardar como flujo.'];
        }

        if (Str::slug($name, '_') === '') {
            throw new InvalidArgumentException('guardar_flujo requires a nombre.');
        }

        $values = [];

        foreach ($parameters as $param => $value) {
            $param = Str::slug((string) $param, '_');

            if ($param !== '' && is_scalar($value) && (string) $value !== '') {
                $values[$param] = (string) $value;
            }
        }

        $registry = app(ToolRegistry::class);

        foreach ($offer->steps as $step) {
            if (! $registry->has($step['tool'])) {
                return ['error' => 'herramienta_desconocida', 'herramienta' => $step['tool']];
            }
        }

        $recorded = RecordedTurn::toGraph(
            $offer->steps,
            $values,
            $offer->created_at ?? CarbonImmutable::now(),
            fn (string $tool): bool => $registry->has($tool) && ApprovalGate::effectOf($registry->get($tool)) === Effect::Read,
        );

        if ($recorded['missing'] !== []) {
            $param = $recorded['missing'][0];

            return ['error' => 'parametro_no_encontrado', 'parametro' => $param,
                'instrucciones' => "El valor «{$values[$param]}» no aparece en los argumentos de las herramientas usadas."];
        }

        $graph = $recorded['graph'];
        $check = app(GraphValidator::class)->validate($graph, array_keys($values));

        if ($check['problems'] !== []) {
            return ['error' => 'flujo_no_valido', 'problemas' => array_slice($check['problems'], 0, 5)];
        }

        $params = array_map(fn (string $name, string $value): array => ['name' => $name, 'description' => 'p. ej. '.mb_substr($value, 0, 80)], array_keys($values), $values);
        $result = $this->store($user, $name, $description, $params, $graph, $offer->id);

        if (($result['status'] ?? null) === 'saved') {
            $offer->update(['accepted_at' => CarbonImmutable::now()]);
        }

        return $result;
    }

    /**
     * Saves a validated graph as an active workflow (from a recorded turn or
     * an approved plan) and mirrors it in the vault.
     *
     * @param  list<array{name: string, description: string}>  $params
     * @param  array<string, mixed>  $graph
     * @return array<string, mixed>
     */
    public function store(User $user, string $name, string $description, array $params, array $graph, ?int $offerId = null): array
    {
        $slug = Str::limit(Str::slug($name, '_'), 30, '');

        if ($slug === '') {
            return ['error' => 'nombre_vacio'];
        }

        if (Workflow::query()->where('name', $slug)->exists()) {
            return ['error' => 'nombre_en_uso', 'nombre' => $slug];
        }

        $steps = WorkflowGraph::flatten($graph);

        $workflow = Workflow::create([
            'user_id' => $user->id,
            'workflow_offer_id' => $offerId,
            'name' => $slug,
            'description' => mb_substr(trim($description) !== '' ? trim($description) : $name, 0, 500),
            'parameters' => array_map(fn (array $p): array => ['name' => $p['name'], 'description' => $p['description']], $params),
            'steps' => $steps,
            'graph' => $graph,
            'signature' => self::signatureOf($steps),
            'status' => Workflow::ACTIVE,
        ]);

        $this->mirror($workflow);

        return [
            'status' => 'saved',
            'herramienta' => $workflow->toolName(),
            'parametros' => array_column($params, 'name'),
            'pasos' => array_column($steps, 'tool'),
        ];
    }

    /**
     * A Markdown copy in Skynet's vault, so it can be read in Obsidian.
     */
    public function mirror(Workflow $workflow): void
    {
        $lines = [
            '---',
            'type: workflow',
            'workflow_id: '.$workflow->id,
            'tool: '.$workflow->toolName(),
            'status: '.$workflow->status,
            '---',
            '',
            '# '.$workflow->name,
            '',
            $workflow->description,
            '',
            '## Parámetros',
            '',
        ];

        foreach ($workflow->parameters as $param) {
            $lines[] = "- `{$param['name']}` ({$param['description']})";
        }

        if ($workflow->parameters === []) {
            $lines[] = '- (ninguno)';
        }

        $lines[] = '';
        $lines[] = '## Pasos';
        $lines[] = '';

        foreach (GraphDescriber::lines($workflow->graph(), [], app(ToolRegistry::class)) as $i => $line) {
            $lines[] = ($i + 1).'. '.trim($line);
        }

        $lines[] = '';
        $lines[] = '## Grafo';
        $lines[] = '';
        $lines[] = '```json';
        $lines[] = (string) json_encode($workflow->graph(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $lines[] = '```';

        try {
            $this->vault->put('Flujos/'.$workflow->name.'.md', implode("\n", $lines)."\n");
            $this->vault->commit('Workflow '.$workflow->name);
        } catch (\Throwable) {
            // The workflow works without its Markdown copy.
        }
    }

    /**
     * The successful calls of a turn, or null when any call failed or is
     * waiting for approval (not a turn worth repeating as-is).
     *
     * @param  list<array{name: string, arguments: array<string, mixed>, result: array<string, mixed>}>  $trace
     * @return list<array{tool: string, arguments: array<string, mixed>, result?: array<string, mixed>}>|null
     */
    private static function steps(array $trace): ?array
    {
        $steps = [];

        foreach ($trace as $call) {
            if (isset($call['result']['error']) || ($call['result']['status'] ?? null) === 'pending_approval') {
                return null;
            }

            if (in_array($call['name'], self::EXCLUDED, true) || str_starts_with($call['name'], 'flujo_')) {
                continue;
            }

            // The result lets the graph reference it instead of replaying a
            // literal (RecordedTurn); oversized results are left out.
            $result = strlen((string) json_encode($call['result'])) <= self::RESULT_BYTES_CAP ? $call['result'] : null;
            $steps[] = array_filter(['tool' => $call['name'], 'arguments' => $call['arguments'], 'result' => $result], fn (mixed $v): bool => $v !== null);
        }

        return $steps;
    }

    /**
     * @param  list<array{tool: string, arguments: array<string, mixed>}>  $steps
     */
    public static function signatureOf(array $steps): string
    {
        return hash('sha256', implode('>', array_column($steps, 'tool')));
    }
}
