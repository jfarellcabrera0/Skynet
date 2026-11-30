<?php

namespace App\Workflows\Graph;

use Carbon\CarbonImmutable;

/**
 * Deterministic conditions over run data, for `when` (run a step only if),
 * repeat `until` and conditional stops. No model decides an edge at run
 * time: Laya's yes/no answers measured unreliable, and data checks are
 * repeatable.
 *
 *     {"empty": "{{buscar.messages}}"}          null, "" or an empty list
 *     {"not_empty": "{{buscar.messages}}"}
 *     {"eq": ["{{x.status}}", "delivered"]}     also ne, gt, lt
 *     {"contains": ["{{x.body}}", "entregado"]} case-insensitive text
 *     {"all": [...]}, {"any": [...]}, {"not": {...}}
 *
 * The first operand is always a reference. `empty` treats a missing field
 * as empty; the other operators fail the step when a reference is missing.
 */
final class Conditions
{
    public const UNARY = ['empty', 'not_empty'];

    public const BINARY = ['eq', 'ne', 'gt', 'lt', 'contains'];

    public const GROUP = ['all', 'any'];

    /**
     * Shape errors (operators, operands); references are checked by the
     * validator, which knows the types in scope.
     *
     * @return list<string>
     */
    public static function shapeErrors(mixed $condition, string $where): array
    {
        if (! is_array($condition) || count($condition) !== 1) {
            return ["{$where}: a condition is an object with exactly one operator."];
        }

        $op = (string) array_key_first($condition);
        $operand = $condition[$op];

        if (in_array($op, self::UNARY, true)) {
            return is_string($operand) && References::whole($operand) !== null ? [] : ["{$where}: `{$op}` takes one reference, like \"{{step.field}}\"."];
        }

        if (in_array($op, self::BINARY, true)) {
            if (! is_array($operand) || ! array_is_list($operand) || count($operand) !== 2 || ! is_string($operand[0]) || References::whole($operand[0]) === null) {
                return ["{$where}: `{$op}` takes [\"{{reference}}\", value]."];
            }

            if (in_array($op, ['gt', 'lt'], true) && ! is_int($operand[1]) && ! is_float($operand[1]) && ! (is_string($operand[1]) && References::whole($operand[1]) !== null)) {
                return ["{$where}: `{$op}` compares with a number."];
            }

            return [];
        }

        if (in_array($op, self::GROUP, true)) {
            if (! is_array($operand) || ! array_is_list($operand) || $operand === []) {
                return ["{$where}: `{$op}` takes a non-empty list of conditions."];
            }

            $errors = [];
            foreach ($operand as $i => $inner) {
                $errors = [...$errors, ...self::shapeErrors($inner, "{$where}.{$op}[{$i}]")];
            }

            return $errors;
        }

        if ($op === 'not') {
            return self::shapeErrors($operand, "{$where}.not");
        }

        return ["{$where}: unknown operator `{$op}`; use ".implode(', ', [...self::UNARY, ...self::BINARY, ...self::GROUP, 'not']).'.'];
    }

    /**
     * @param  array<string, mixed>  $condition
     * @param  array<string, mixed>  $scope
     *
     * @throws UnresolvedReference
     */
    public static function holds(array $condition, array $scope, ?CarbonImmutable $now = null): bool
    {
        $op = (string) array_key_first($condition);
        $operand = $condition[$op];

        if (in_array($op, self::UNARY, true)) {
            try {
                $value = RefResolver::fill($operand, $scope, $now);
            } catch (UnresolvedReference) {
                $value = null;
            }
            $empty = $value === null || $value === '' || $value === [];

            return $op === 'empty' ? $empty : ! $empty;
        }

        if (in_array($op, self::BINARY, true)) {
            $left = RefResolver::fill($operand[0], $scope, $now);
            $right = RefResolver::fill($operand[1], $scope, $now);

            return match ($op) {
                'eq' => self::same($left, $right),
                'ne' => ! self::same($left, $right),
                'gt' => is_numeric($left) && is_numeric($right) && (float) $left > (float) $right,
                'lt' => is_numeric($left) && is_numeric($right) && (float) $left < (float) $right,
                'contains' => is_scalar($left) && is_scalar($right) && mb_stripos((string) $left, (string) $right) !== false,
            };
        }

        if ($op === 'all') {
            foreach ($operand as $inner) {
                if (! self::holds($inner, $scope, $now)) {
                    return false;
                }
            }

            return true;
        }

        if ($op === 'any') {
            foreach ($operand as $inner) {
                if (self::holds($inner, $scope, $now)) {
                    return true;
                }
            }

            return false;
        }

        return ! self::holds($operand, $scope, $now);
    }

    /**
     * Every reference a condition reads.
     *
     * @return list<string>
     */
    public static function references(mixed $condition): array
    {
        return References::collect($condition);
    }

    /**
     * In Spanish, for the plan the user approves. $name turns a reference
     * into words.
     *
     * @param  array<string, mixed>  $condition
     * @param  callable(string): string  $name
     */
    public static function describe(array $condition, callable $name): string
    {
        $op = (string) array_key_first($condition);
        $operand = $condition[$op];
        $value = fn (mixed $v): string => is_string($v) && References::whole($v) !== null
            ? $name((string) References::whole($v))
            : '«'.(is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE)).'»';

        return match ($op) {
            'empty' => $value($operand).' está vacío',
            'not_empty' => 'hay '.$value($operand),
            'eq' => $value($operand[0]).' es '.$value($operand[1]),
            'ne' => $value($operand[0]).' no es '.$value($operand[1]),
            'gt' => $value($operand[0]).' es mayor que '.$value($operand[1]),
            'lt' => $value($operand[0]).' es menor que '.$value($operand[1]),
            'contains' => $value($operand[0]).' contiene '.$value($operand[1]),
            'all' => implode(' y ', array_map(fn (array $c): string => self::describe($c, $name), $operand)),
            'any' => implode(' o ', array_map(fn (array $c): string => self::describe($c, $name), $operand)),
            'not' => 'no ('.self::describe($operand, $name).')',
            default => $op,
        };
    }

    private static function same(mixed $left, mixed $right): bool
    {
        if (is_scalar($left) && is_scalar($right)) {
            return is_numeric($left) && is_numeric($right) ? (float) $left === (float) $right : mb_strtolower((string) $left) === mb_strtolower((string) $right);
        }

        return $left === $right;
    }
}
