<?php

namespace App\Workflows\Graph;

use App\Approvals\ApprovalGate;
use App\Approvals\Effect;
use App\Tools\ToolRegistry;

/**
 * Helpers over the workflow graph format (docs/workflows.md):
 *
 *     {"version": 2, "steps": [node, ...]}
 *
 * A node is one of:
 *
 * - tool:    {"id", "tool", "args": {...}, "when"?: condition}
 * - foreach: {"id", "foreach": "{{step.list}}", "as": "m", "max": N, "steps": [...], "when"?}
 * - repeat:  {"id", "repeat": {"max": N, "until": condition}, "steps": [...], "when"?}
 * - stop:    {"id", "stop": "mensaje para el usuario", "when"?: condition}
 */
final class WorkflowGraph
{
    public const VERSION = 2;

    public const KINDS = ['tool', 'foreach', 'repeat', 'stop'];

    /** Tools a graph may never call: they act on approvals, workflows or the chat itself. */
    public const FORBIDDEN_TOOLS = ['confirmar_accion', 'guardar_flujo'];

    /**
     * @param  array<string, mixed>  $node
     */
    public static function kind(array $node): ?string
    {
        $kinds = array_values(array_filter(self::KINDS, fn (string $k): bool => array_key_exists($k, $node)));

        return count($kinds) === 1 ? $kinds[0] : null;
    }

    /**
     * Every tool node, loops included, in order.
     *
     * @param  array<string, mixed>  $graph
     * @return list<array<string, mixed>>
     */
    public static function toolNodes(array $graph): array
    {
        $out = [];
        $walk = function (array $nodes) use (&$walk, &$out): void {
            foreach ($nodes as $node) {
                if (! is_array($node)) {
                    continue;
                }

                if (self::kind($node) === 'tool') {
                    $out[] = $node;
                } elseif (is_array($node['steps'] ?? null)) {
                    $walk($node['steps']);
                }
            }
        };
        $walk((array) ($graph['steps'] ?? []));

        return $out;
    }

    /**
     * The graph as the legacy flat list (`workflows.steps`), kept for the
     * signature that stops the same chain being offered twice.
     *
     * @param  array<string, mixed>  $graph
     * @return list<array{tool: string, arguments: array<string, mixed>}>
     */
    public static function flatten(array $graph): array
    {
        return array_map(fn (array $node): array => [
            'tool' => (string) $node['tool'],
            'arguments' => is_array($node['args'] ?? null) ? $node['args'] : [],
        ], self::toolNodes($graph));
    }

    /**
     * The strongest effect of any step, so the approval gate can ask once
     * for a whole run. An external step that uses run-time results counts
     * as internal here: it is approved on its own when reached, with its
     * real values (StepPolicy), so the run isn't asked about twice.
     *
     * @param  array<string, mixed>  $graph
     */
    public static function effect(array $graph, ToolRegistry $registry): Effect
    {
        $effect = Effect::Read;

        foreach (self::toolNodes($graph) as $node) {
            if (! $registry->has((string) $node['tool'])) {
                continue;
            }

            $stepEffect = ApprovalGate::effectOf($registry->get((string) $node['tool']));

            if ($stepEffect === Effect::External && self::runtimeReferences($node['args'] ?? []) !== []) {
                $stepEffect = Effect::Internal;
            }

            if ($stepEffect === Effect::External) {
                return Effect::External;
            }

            if ($stepEffect === Effect::Internal) {
                $effect = Effect::Internal;
            }
        }

        return $effect;
    }

    /**
     * References in a value that only get a value at run time (earlier
     * results, loop items), as opposed to parameters and dates, which are
     * known when the run is approved.
     *
     * @return list<string>
     */
    public static function runtimeReferences(mixed $value): array
    {
        return array_values(array_filter(References::collect($value), function (string $reference): bool {
            $root = References::parse($reference)[0];

            return $root !== References::PARAM && $root !== References::DATE;
        }));
    }

    /**
     * Converts the legacy flat steps (`{{param}}` placeholders) into a graph.
     *
     * @param  list<array{tool: string, arguments: array<string, mixed>}>  $steps
     * @return array{version: int, steps: list<array<string, mixed>>}
     */
    public static function fromLegacy(array $steps): array
    {
        $nodes = [];

        foreach ($steps as $i => $step) {
            $nodes[] = [
                'id' => 'paso'.($i + 1),
                'tool' => $step['tool'],
                'args' => self::legacyArgs($step['arguments']),
            ];
        }

        return ['version' => self::VERSION, 'steps' => $nodes];
    }

    private static function legacyArgs(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $v): mixed => self::legacyArgs($v), $value);
        }

        if (! is_string($value)) {
            return $value;
        }

        // `{{ciudad}}` → `{{param.ciudad}}`; already-qualified refs stay.
        return (string) preg_replace_callback(References::PATTERN, function (array $m): string {
            $inner = $m[1];

            return str_contains($inner, '.') || str_contains($inner, ':') ? $m[0] : '{{'.References::PARAM.'.'.$inner.'}}';
        }, $value);
    }
}
