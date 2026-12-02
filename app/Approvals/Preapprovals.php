<?php

namespace App\Approvals;

/**
 * Settings pre-approvals: "crear_evento" allows every call to that tool;
 * "crear_evento:calendario=primary" only calls whose arguments match.
 */
final class Preapprovals
{
    /**
     * @param  array<string, mixed>  $args
     */
    public static function allows(string $tool, array $args): bool
    {
        foreach (explode(';', (string) config('approvals.preapproved', '')) as $entry) {
            [$name, $conditions] = array_pad(explode(':', trim($entry), 2), 2, '');

            if (trim($name) !== $tool) {
                continue;
            }

            if (self::matches(trim($conditions), $args)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private static function matches(string $conditions, array $args): bool
    {
        if ($conditions === '') {
            return true;
        }

        foreach (explode(',', $conditions) as $condition) {
            [$key, $value] = array_pad(explode('=', $condition, 2), 2, '');
            $actual = $args[trim($key)] ?? null;

            if (! is_scalar($actual) || mb_strtolower((string) $actual) !== mb_strtolower(trim($value))) {
                return false;
            }
        }

        return true;
    }
}
