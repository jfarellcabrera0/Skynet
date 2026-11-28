<?php

namespace App\Workflows;

use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowOffer;
use App\Services\Notes\SkynetVault;
use App\Tools\ToolRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Offers to save a successful multi-tool turn as a workflow, and saves it.
 *
 * The orchestrator, not the model, decides when to offer: two or more tool
 * calls, none failed or waiting for approval, and no saved workflow with the
 * same chain of tools. Saving replays the turn's literal calls, with the
 * values the model names turned into parameters.
 */
class WorkflowRecorder
{
    /** Tools that are never part of a recipe. */
    private const EXCLUDED = ['guardar_flujo', 'confirmar_accion', 'guardar_nota'];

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

        $signature = self::signature($steps);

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

        $slug = Str::limit(Str::slug($name, '_'), 30, '');

        if ($slug === '') {
            throw new InvalidArgumentException('guardar_flujo requires a nombre.');
        }

        if (Workflow::query()->where('name', $slug)->exists()) {
            return ['error' => 'nombre_en_uso', 'nombre' => $slug];
        }

        $steps = $offer->steps;
        $params = [];

        foreach ($parameters as $param => $value) {
            $param = Str::slug((string) $param, '_');

            if ($param === '' || ! is_scalar($value) || (string) $value === '') {
                continue;
            }

            [$steps, $found] = self::parameterise($steps, (string) $value, '{{'.$param.'}}');

            if (! $found) {
                return ['error' => 'parametro_no_encontrado', 'parametro' => $param,
                    'instrucciones' => "El valor «{$value}» no aparece en los argumentos de las herramientas usadas."];
            }

            $params[] = ['name' => $param, 'description' => 'p. ej. '.mb_substr((string) $value, 0, 80)];
        }

        $registry = app(ToolRegistry::class);

        foreach ($steps as $step) {
            if (! $registry->has($step['tool'])) {
                return ['error' => 'herramienta_desconocida', 'herramienta' => $step['tool']];
            }
        }

        $workflow = Workflow::create([
            'user_id' => $user->id,
            'workflow_offer_id' => $offer->id,
            'name' => $slug,
            'description' => mb_substr(trim($description) !== '' ? trim($description) : $name, 0, 500),
            'parameters' => $params,
            'steps' => $steps,
            'signature' => self::signature($steps),
            'status' => Workflow::ACTIVE,
        ]);

        $offer->update(['accepted_at' => CarbonImmutable::now()]);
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

        foreach ($workflow->steps as $i => $step) {
            $lines[] = ($i + 1).'. `'.$step['tool'].'` '.json_encode($step['arguments'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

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
     * @return list<array{tool: string, arguments: array<string, mixed>}>|null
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

            $steps[] = ['tool' => $call['name'], 'arguments' => $call['arguments']];
        }

        return $steps;
    }

    /**
     * @param  list<array{tool: string, arguments: array<string, mixed>}>  $steps
     */
    private static function signature(array $steps): string
    {
        return hash('sha256', implode('>', array_column($steps, 'tool')));
    }

    /**
     * Replace a literal value with a placeholder in every string argument.
     *
     * @param  list<array{tool: string, arguments: array<string, mixed>}>  $steps
     * @return array{0: list<array{tool: string, arguments: array<string, mixed>}>, 1: bool}
     */
    private static function parameterise(array $steps, string $value, string $placeholder): array
    {
        $found = false;

        $walk = function (mixed $node) use (&$walk, &$found, $value, $placeholder): mixed {
            if (is_array($node)) {
                return array_map($walk, $node);
            }

            if (is_string($node) && str_contains($node, $value)) {
                $found = true;

                return str_replace($value, $placeholder, $node);
            }

            return $node;
        };

        foreach ($steps as $i => $step) {
            $steps[$i]['arguments'] = $walk($step['arguments']);
        }

        return [$steps, $found];
    }
}
