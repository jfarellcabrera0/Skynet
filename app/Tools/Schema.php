<?php

namespace App\Tools;

/**
 * Small builders and checks for the JSON-Schema subset tools use: type
 * (one or a list, "null" included), properties, required, items, enum.
 *
 * Output schemas (Contracts\DescribesOutput) are written with the builders;
 * the workflow validator uses at() and accepts() to check, without running
 * anything, that a step's reference to an earlier step's output exists and
 * fits the argument it fills.
 */
final class Schema
{
    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @param  list<string>|null  $required  null = every property
     * @return array<string, mixed>
     */
    public static function object(array $properties, ?array $required = null, string $description = ''): array
    {
        return array_filter([
            'type' => 'object',
            'properties' => $properties === [] ? new \stdClass : $properties,
            'required' => $required ?? array_keys($properties),
            'description' => $description,
        ], fn (mixed $v): bool => $v !== '' && $v !== []);
    }

    /**
     * @param  array<string, mixed>  $items
     * @return array<string, mixed>
     */
    public static function list(array $items, string $description = ''): array
    {
        return array_filter(['type' => 'array', 'items' => $items, 'description' => $description], fn (mixed $v): bool => $v !== '');
    }

    /** @return array<string, mixed> */
    public static function string(string $description = '', bool $nullable = false): array
    {
        return self::scalar('string', $description, $nullable);
    }

    /** @return array<string, mixed> */
    public static function integer(string $description = '', bool $nullable = false): array
    {
        return self::scalar('integer', $description, $nullable);
    }

    /** @return array<string, mixed> */
    public static function number(string $description = '', bool $nullable = false): array
    {
        return self::scalar('number', $description, $nullable);
    }

    /** @return array<string, mixed> */
    public static function boolean(string $description = ''): array
    {
        return self::scalar('boolean', $description, false);
    }

    /**
     * An object whose keys aren't fixed (e.g. a tool that passes another
     * tool's result through).
     *
     * @return array<string, mixed>
     */
    public static function any(string $description = ''): array
    {
        return array_filter(['type' => 'object', 'description' => $description], fn (mixed $v): bool => $v !== '');
    }

    /**
     * Errors of $value against $schema; empty when it fits.
     *
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    public static function validate(mixed $value, array $schema, string $path = '$'): array
    {
        $types = self::types($schema);

        if ($types !== [] && ! self::matchesAny($value, $types)) {
            return ["{$path} must be ".implode('|', $types).', got '.self::typeOf($value).'.'];
        }

        if (isset($schema['enum']) && is_array($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            return ["{$path} must be one of ".implode(', ', array_map('strval', $schema['enum'])).'.'];
        }

        $errors = [];

        if (is_array($value) && self::isAssoc($value, $types)) {
            foreach ((array) ($schema['required'] ?? []) as $key) {
                if (! array_key_exists($key, $value)) {
                    $errors[] = "{$path}.{$key} is required.";
                }
            }

            foreach (self::properties($schema) as $key => $propertySchema) {
                if (array_key_exists($key, $value)) {
                    $errors = [...$errors, ...self::validate($value[$key], $propertySchema, "{$path}.{$key}")];
                }
            }
        } elseif (is_array($value) && is_array($schema['items'] ?? null)) {
            foreach (array_values($value) as $i => $item) {
                $errors = [...$errors, ...self::validate($item, $schema['items'], "{$path}[{$i}]")];
            }
        }

        return $errors;
    }

    /**
     * The schema at a dotted path: a property name for objects, a number or
     * "*" for array items. Null when the path leaves the schema; an object
     * without declared properties (any()) answers any() for deeper paths.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $path
     * @return array<string, mixed>|null
     */
    public static function at(array $schema, array $path): ?array
    {
        foreach ($path as $segment) {
            $types = self::types($schema);

            if (in_array('array', $types, true) && (ctype_digit($segment) || $segment === '*')) {
                $schema = is_array($schema['items'] ?? null) ? $schema['items'] : [];

                continue;
            }

            if (in_array('object', $types, true)) {
                $properties = self::properties($schema);

                if ($properties === []) {
                    return self::any();
                }

                if (! isset($properties[$segment])) {
                    return null;
                }

                $schema = $properties[$segment];

                continue;
            }

            return null;
        }

        return $schema;
    }

    /**
     * Can a value of $source fill a slot of $target? Untyped sides accept
     * anything; integer fills number; a non-null source is required when the
     * target doesn't allow null.
     *
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $source
     */
    public static function accepts(array $target, array $source): bool
    {
        $want = self::types($target);
        $have = array_values(array_diff(self::types($source), ['null']));

        if ($want === [] || $have === []) {
            return true;
        }

        foreach ($have as $type) {
            if (! in_array($type, $want, true) && ! ($type === 'integer' && in_array('number', $want, true))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    public static function types(array $schema): array
    {
        $type = $schema['type'] ?? [];

        return array_values(array_filter(is_array($type) ? $type : [$type], 'is_string'));
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, array<string, mixed>>
     */
    public static function properties(array $schema): array
    {
        $properties = $schema['properties'] ?? [];

        /** @var array<string, array<string, mixed>> */
        return is_array($properties) ? $properties : (array) $properties;
    }

    public static function typeOf(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) => array_is_list($value) ? 'array' : 'object',
            default => 'object',
        };
    }

    /** @return array<string, mixed> */
    private static function scalar(string $type, string $description, bool $nullable): array
    {
        return array_filter(['type' => $nullable ? [$type, 'null'] : $type, 'description' => $description], fn (mixed $v): bool => $v !== '');
    }

    /**
     * @param  list<string>  $types
     */
    private static function matchesAny(mixed $value, array $types): bool
    {
        foreach ($types as $type) {
            $ok = match ($type) {
                'null' => $value === null,
                'boolean' => is_bool($value),
                'integer' => is_int($value),
                'number' => is_int($value) || is_float($value),
                'string' => is_string($value),
                // An empty PHP array is both an empty list and an empty object.
                'array' => is_array($value) && array_is_list($value),
                'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
                default => true,
            };

            if ($ok) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>  $value
     * @param  list<string>  $types
     */
    private static function isAssoc(array $value, array $types): bool
    {
        return in_array('object', $types, true) && ($value === [] || ! array_is_list($value));
    }
}
