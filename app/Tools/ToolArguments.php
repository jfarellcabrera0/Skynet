<?php

namespace App\Tools;

/**
 * Structural JSON-Schema subset check for tool arguments (required keys and
 * top-level types). Shared by the chat orchestrator and the lab's direct tool
 * runs, so both reject the same arguments.
 */
final class ToolArguments
{
    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $args
     * @return list<string> human-readable errors; empty when valid
     */
    public static function validate(array $schema, array $args): array
    {
        $errors = [];
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];

        foreach ((array) ($schema['required'] ?? []) as $required) {
            if (! array_key_exists($required, $args) || $args[$required] === null || $args[$required] === '') {
                $errors[] = "Missing required argument [$required].";
            }
        }

        $typeCheck = [
            'string' => 'is_string',
            'number' => fn (mixed $v): bool => is_int($v) || is_float($v),
            'integer' => 'is_int',
            'boolean' => 'is_bool',
            'array' => 'is_array',
        ];

        foreach ($properties as $prop => $definition) {
            if (! array_key_exists($prop, $args)) {
                continue;
            }

            $type = $definition['type'] ?? null;
            $check = $typeCheck[$type] ?? null;

            if ($check !== null && ! $check($args[$prop])) {
                $errors[] = "Argument [$prop] must be of type {$type}.";
            }
        }

        return $errors;
    }
}
