<?php

namespace App\Tools;

use App\Approvals\Effect;
use App\Services\MemoryService;
use App\Tools\Contracts\DeclaresEffect;
use App\Tools\Contracts\DescribesOutput;
use App\Tools\Contracts\HasExampleArguments;
use App\Tools\Contracts\Routable;
use App\Tools\Contracts\Tool;
use InvalidArgumentException;

/**
 * Long-term preference memory tool (Fase 6, spec {preferencia}): stores the
 * given preference with its locally-computed embedding via MemoryService and
 * returns a confirmation. The description is deliberately scoped to explicit
 * memory-recording intent ("recordá que...", "remember that...") so the model
 * does not over-trigger it on ordinary conversation.
 */
class RecordarPreferencia implements DeclaresEffect, DescribesOutput, HasExampleArguments, Routable, Tool
{
    public function __construct(private readonly MemoryService $memory) {}

    public function name(): string
    {
        return 'recordar_preferencia';
    }

    /** Routing tree position (config/routing.php, docs/tool-routing.md). */
    public function routes(): array
    {
        return ['memoria'];
    }

    public function outputSchema(): array
    {
        return Schema::object(['status' => Schema::string(), 'preferencia' => Schema::string()]);
    }

    public function description(): string
    {
        return 'Stores a user preference in long-term memory so it is recalled in future turns. '
            .'Use ONLY when the user explicitly asks you to remember or record a preference '
            .'(e.g. "recordá que prefiero...", "remember that I like..."). Do not use for normal conversation.';
    }

    public function effect(): Effect
    {
        return Effect::Internal;
    }

    public function describe(array $args): string
    {
        return 'Recordar: '.(is_string($args['preferencia'] ?? null) ? $args['preferencia'] : '');
    }

    public function exampleArguments(): array
    {
        return ['preferencia' => 'Prueba del laboratorio: prefiero respuestas cortas.'];
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'preferencia' => [
                    'type' => 'string',
                    'description' => 'The preference to remember, as a full natural-language statement',
                ],
            ],
            'required' => ['preferencia'],
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{status: string, preferencia: string}
     */
    public function execute(array $args): array
    {
        if (! isset($args['preferencia']) || ! is_string($args['preferencia']) || trim($args['preferencia']) === '') {
            throw new InvalidArgumentException('recordar_preferencia requires a non-empty string preferencia argument.');
        }

        $this->memory->remember(trim($args['preferencia']));

        return [
            'status' => 'saved',
            'preferencia' => trim($args['preferencia']),
        ];
    }
}
