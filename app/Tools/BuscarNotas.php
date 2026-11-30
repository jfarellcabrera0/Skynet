<?php

namespace App\Tools;

use App\Services\BuscarNotas as BuscarNotasService;
use App\Services\Notes\Vaults;
use App\Tools\Contracts\DescribesCall;
use App\Tools\Contracts\DescribesOutput;
use App\Tools\Contracts\HasExampleArguments;
use App\Tools\Contracts\Routable;
use App\Tools\Contracts\Tool;
use InvalidArgumentException;

/**
 * Read-only knowledge-base recall tool (REQ buscar_notas): embeds a {tema}
 * query and returns cosine top-k excerpts from the user's local Obsidian vault
 * index. The description is deliberately scoped to explicit knowledge-base
 * recall intent so the model does not over-trigger it on calendar/gmail/web/
 * memory conversation (D6).
 */
class BuscarNotas implements DescribesCall, DescribesOutput, HasExampleArguments, Routable, Tool
{
    public function __construct(private readonly BuscarNotasService $buscarNotas) {}

    public function name(): string
    {
        return 'buscar_notas';
    }

    /** Routing tree position (config/routing.php, docs/tool-routing.md). */
    public function routes(): array
    {
        return ['conocimiento.notas'];
    }

    public function outputSchema(): array
    {
        return Schema::object(['results' => Schema::list(Schema::object([
            'vault' => Schema::string(),
            'path' => Schema::string(),
            'snippet' => Schema::string(),
            'similarity' => Schema::number(),
        ]))]);
    }

    public function describe(array $args): string
    {
        return 'Buscar en tus notas: '.(is_string($args['tema'] ?? null) ? $args['tema'] : '');
    }

    public function description(): string
    {
        return 'Searches the user\'s local Obsidian knowledge base and returns the most relevant note excerpts. '
            .'Use ONLY when the user asks to find or recall something in their own notes / knowledge base '
            .'(e.g. "buscá en mis notas...", "look up my note about..."). '
            .'Do not use for calendar, email, web, or long-term preference memory recall.';
    }

    public function exampleArguments(): array
    {
        return ['tema' => 'Skynet'];
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'tema' => [
                    'type' => 'string',
                    'description' => 'The topic or subject to search for in the user\'s notes',
                ],
                'vault' => [
                    'type' => 'string',
                    'description' => 'Optional: only search one vault ("main" = the user\'s notes, "skynet" = Skynet\'s own memory and daily notes)',
                ],
            ],
            'required' => ['tema'],
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{results: list<array{vault: string, path: string, snippet: string, similarity: float}>}|array{error: string}
     */
    public function execute(array $args): array
    {
        if (! isset($args['tema']) || ! is_string($args['tema']) || trim($args['tema']) === '') {
            throw new InvalidArgumentException('buscar_notas requires a non-empty string tema argument.');
        }

        $vault = is_string($args['vault'] ?? null) && $args['vault'] !== '' ? $args['vault'] : null;

        if ($vault !== null && ! in_array($vault, Vaults::names(), true)) {
            return ['error' => 'unknown_vault'];
        }

        $results = $this->buscarNotas->search(
            trim($args['tema']),
            (int) config('notes.top_k'),
            (int) config('notes.char_cap'),
            $vault,
        );

        return ['results' => $results];
    }
}
