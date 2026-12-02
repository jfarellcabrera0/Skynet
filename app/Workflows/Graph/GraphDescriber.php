<?php

namespace App\Workflows\Graph;

use App\Tools\ToolDryRun;
use App\Tools\ToolRegistry;
use Carbon\CarbonImmutable;

/**
 * The graph in plain Spanish, one line per step, for the plan a user
 * approves and for approval questions: each tool step uses the tool's own
 * describe() with what's already known filled in (parameters, dates);
 * values that only exist at run time read as «el resultado de buscar».
 * Loops, conditions and stops read as sentences around their steps.
 */
final class GraphDescriber
{
    /**
     * @param  array<string, mixed>  $graph
     * @param  array<string, mixed>  $parameters
     * @return list<string>
     */
    public static function lines(array $graph, array $parameters, ToolRegistry $registry): array
    {
        $now = CarbonImmutable::now((string) config('app.assistant_timezone'));

        return self::nodes((array) ($graph['steps'] ?? []), $parameters, $registry, $now, '');
    }

    /**
     * Words for a reference that has no value yet.
     */
    public static function name(string $reference): string
    {
        [$root, $path] = References::parse($reference);

        if ($root === References::PARAM) {
            return '«'.($path[0] ?? '').'»';
        }

        $field = array_values(array_filter($path, fn (string $s): bool => ! ctype_digit($s)));

        return '«'.($field !== [] ? implode(' ', $field).' de ' : 'el resultado de ').$root.'»';
    }

    /**
     * @param  array<mixed>  $nodes
     * @param  array<string, mixed>  $parameters
     * @return list<string>
     */
    private static function nodes(array $nodes, array $parameters, ToolRegistry $registry, CarbonImmutable $now, string $indent): array
    {
        $lines = [];

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $when = isset($node['when']) && is_array($node['when'])
                ? 'Si '.Conditions::describe($node['when'], self::name(...)).': '
                : '';

            switch (WorkflowGraph::kind($node)) {
                case 'tool':
                    $name = (string) $node['tool'];
                    $args = self::known(is_array($node['args'] ?? null) ? $node['args'] : [], $parameters, $now);
                    $text = $registry->has($name) ? ToolDryRun::describe($registry->get($name), $args) : "{$name} (ya no existe)";
                    $lines[] = $indent.$when.self::lower($text, $when);
                    break;

                case 'foreach':
                    $source = References::whole((string) $node['foreach']);
                    $lines[] = $indent.$when.self::lower('Para cada uno de '.($source !== null ? self::name($source) : '…').' (como mucho '.(int) ($node['max'] ?? 0).'):', $when);
                    $lines = [...$lines, ...self::nodes((array) ($node['steps'] ?? []), $parameters, $registry, $now, $indent.'  ')];
                    break;

                case 'repeat':
                    $until = is_array($node['repeat']['until'] ?? null) ? Conditions::describe($node['repeat']['until'], self::name(...)) : '…';
                    $lines[] = $indent.$when.self::lower('Repetir hasta que '.$until.' (como mucho '.(int) ($node['repeat']['max'] ?? 0).' veces):', $when);
                    $lines = [...$lines, ...self::nodes((array) ($node['steps'] ?? []), $parameters, $registry, $now, $indent.'  ')];
                    break;

                case 'stop':
                    $lines[] = $indent.$when.self::lower('Terminar y decir: «'.$node['stop'].'»', $when);
                    break;
            }
        }

        return $lines;
    }

    /**
     * Fills what's known now; leaves run-time references as words.
     *
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private static function known(array $args, array $parameters, CarbonImmutable $now): array
    {
        $walk = function (mixed $value) use (&$walk, $parameters, $now): mixed {
            if (is_array($value)) {
                return array_map($walk, $value);
            }

            if (! is_string($value) || ! str_contains($value, '{{')) {
                return $value;
            }

            return (string) preg_replace_callback(References::PATTERN, function (array $m) use ($parameters, $now): string {
                [$root, $path] = References::parse($m[1]);

                if ($root === References::DATE) {
                    return DateExpression::isValid($path[0] ?? '') ? DateExpression::evaluate($path[0] ?? '', $now) : $m[0];
                }

                if ($root === References::PARAM && is_scalar($parameters[$path[0] ?? ''] ?? null) && (string) $parameters[$path[0]] !== '') {
                    return (string) $parameters[$path[0]];
                }

                return self::name($m[1]);
            }, $value);
        };

        /** @var array<string, mixed> */
        return $walk($args);
    }

    private static function lower(string $text, string $prefix): string
    {
        return $prefix === '' ? $text : mb_strtolower(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }
}
