<?php

namespace App\Workflows\Graph;

use Carbon\CarbonImmutable;

/**
 * Fills the references in a value from the run's scope: `param` => the
 * workflow parameters, each step id => its result, each foreach item name
 * => the current item. Dates are computed now.
 */
final class RefResolver
{
    /**
     * @param  array<string, mixed>  $scope
     *
     * @throws UnresolvedReference
     */
    public static function fill(mixed $value, array $scope, ?CarbonImmutable $now = null): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => self::fill($item, $scope, $now), $value);
        }

        if (! is_string($value) || ! str_contains($value, '{{')) {
            return $value;
        }

        $whole = References::whole($value);
        if ($whole !== null) {
            return self::lookup($whole, $scope, $now);
        }

        return (string) preg_replace_callback(References::PATTERN, function (array $m) use ($scope, $now): string {
            $resolved = self::lookup($m[1], $scope, $now);

            return match (true) {
                is_string($resolved) => $resolved,
                is_bool($resolved) => $resolved ? 'true' : 'false',
                is_scalar($resolved) => (string) $resolved,
                $resolved === null => '',
                default => (string) json_encode($resolved, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            };
        }, $value);
    }

    /**
     * @param  array<string, mixed>  $scope
     *
     * @throws UnresolvedReference
     */
    public static function lookup(string $reference, array $scope, ?CarbonImmutable $now = null): mixed
    {
        [$root, $path] = References::parse($reference);

        if ($root === References::DATE) {
            try {
                return DateExpression::evaluate($path[0] ?? '', $now);
            } catch (\InvalidArgumentException $e) {
                throw new UnresolvedReference($e->getMessage(), 0, $e);
            }
        }

        if (! array_key_exists($root, $scope)) {
            throw new UnresolvedReference("[{$reference}]: nothing called [{$root}] has run yet.");
        }

        $value = $scope[$root];

        foreach ($path as $segment) {
            if (is_array($value) && array_key_exists($segment, $value)) {
                $value = $value[$segment];

                continue;
            }

            if (is_array($value) && ctype_digit($segment) && array_key_exists((int) $segment, $value)) {
                $value = $value[(int) $segment];

                continue;
            }

            throw new UnresolvedReference("[{$reference}]: [{$segment}] is not in the result.");
        }

        return $value;
    }
}
