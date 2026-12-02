<?php

namespace App\Workflows;

use App\Workflows\Graph\DateExpression;
use App\Workflows\Graph\References;
use App\Workflows\Graph\WorkflowGraph;
use Carbon\CarbonImmutable;

/**
 * Turns the tool calls of a successful turn into a workflow graph that
 * generalises instead of replaying literals:
 *
 * 1. values the user named become parameters (`{{param.ciudad}}`);
 * 2. a value an earlier step returned becomes a reference to it, e.g. the
 *    message id leer_correo got from buscar_correos becomes
 *    `{{paso1.messages.0.id}}` (needs the recorded results). Into a step
 *    with an effect only ids are bound: free text from a result (an email
 *    subject) stays the fixed value the user saw, never run-time data;
 * 3. a date near the day of the turn becomes a relative date, so a saved
 *    "mañana" stays tomorrow (`{{date:today+1}}`).
 */
final class RecordedTurn
{
    /**
     * @param  list<array{tool: string, arguments: array<string, mixed>, result?: array<string, mixed>}>  $steps
     * @param  array<string, string>  $parameters  name => the literal value it replaces
     * @param  (callable(string): bool)|null  $readOnly  whether a tool only reads (default: none do)
     * @return array{graph: array{version: int, steps: list<array<string, mixed>>}, missing: list<string>}
     *                                                                                                     missing: parameters whose value no argument contains
     */
    public static function toGraph(array $steps, array $parameters, CarbonImmutable $recordedAt, ?callable $readOnly = null): array
    {
        $nodes = [];
        $found = array_fill_keys(array_keys($parameters), false);

        foreach ($steps as $i => $step) {
            $args = $step['arguments'];

            foreach ($parameters as $name => $value) {
                [$args, $hit] = self::replaceLiteral($args, $value, '{{'.References::PARAM.'.'.$name.'}}');
                $found[$name] = $found[$name] || $hit;
            }

            $args = self::bind($args, array_slice($steps, 0, $i), $nodes, $readOnly !== null && $readOnly($step['tool']));
            $args = self::relativeDates($args, $recordedAt);

            $nodes[] = ['id' => 'paso'.($i + 1), 'tool' => $step['tool'], 'args' => $args];
        }

        return [
            'graph' => ['version' => WorkflowGraph::VERSION, 'steps' => $nodes],
            'missing' => array_keys(array_filter($found, fn (bool $hit): bool => ! $hit)),
        ];
    }

    /**
     * @return array{0: mixed, 1: bool}
     */
    private static function replaceLiteral(mixed $node, string $value, string $placeholder): array
    {
        if (is_array($node)) {
            $hit = false;
            foreach ($node as $key => $item) {
                [$node[$key], $itemHit] = self::replaceLiteral($item, $value, $placeholder);
                $hit = $hit || $itemHit;
            }

            return [$node, $hit];
        }

        if (is_string($node) && $value !== '' && str_contains($node, $value)) {
            return [str_replace($value, $placeholder, $node), true];
        }

        return [$node, false];
    }

    /**
     * Replaces each literal argument that an earlier step returned with a
     * reference to that step's result. Strings must be distinctive (6+
     * characters) or sit in an id argument; numbers only bind in id
     * arguments, so a max_results of 3 doesn't latch onto some count.
     *
     * @param  array<string, mixed>  $args
     * @param  list<array{tool: string, arguments: array<string, mixed>, result?: array<string, mixed>}>  $earlier
     * @param  list<array<string, mixed>>  $nodes
     * @return array<string, mixed>
     */
    private static function bind(array $args, array $earlier, array $nodes, bool $readOnly): array
    {
        foreach ($args as $key => $value) {
            $isId = preg_match('/(^|_)id$/', (string) $key) === 1;
            $bindable = (is_string($value) && ! str_contains($value, '{{') && (($readOnly && mb_strlen($value) >= 6) || ($isId && $value !== '')))
                || (is_int($value) && $isId);

            if (! $bindable) {
                continue;
            }

            foreach ($earlier as $j => $step) {
                $path = self::find($step['result'] ?? null, $value);

                if ($path !== null) {
                    $args[$key] = '{{'.$nodes[$j]['id'].($path === [] ? '' : '.'.implode('.', $path)).'}}';

                    break;
                }
            }
        }

        return $args;
    }

    /**
     * The path of the first leaf equal to $value, depth first.
     *
     * @return list<string>|null
     */
    private static function find(mixed $haystack, string|int $value): ?array
    {
        if ($haystack === $value) {
            return [];
        }

        if (! is_array($haystack)) {
            return null;
        }

        foreach ($haystack as $key => $item) {
            $path = self::find($item, $value);

            if ($path !== null) {
                return [(string) $key, ...$path];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private static function relativeDates(array $args, CarbonImmutable $recordedAt): array
    {
        $window = (int) config('workflows.relative_date_window_days', 31);
        $tz = (string) config('app.assistant_timezone');

        foreach ($args as $key => $value) {
            if (is_string($value) && ! str_contains($value, '{{')) {
                $expression = DateExpression::fromLiteral($value, $recordedAt->setTimezone($tz), $window);

                if ($expression !== null) {
                    $args[$key] = '{{'.References::DATE.':'.$expression.'}}';
                }
            }
        }

        return $args;
    }
}
