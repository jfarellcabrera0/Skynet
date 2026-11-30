<?php

namespace App\Workflows\Graph;

/**
 * The `{{…}}` references a workflow graph uses in step arguments and
 * conditions (docs/workflows.md):
 *
 * - `{{param.destino}}`: a workflow parameter;
 * - `{{buscar.messages.0.id}}`: a field of an earlier step's result (step
 *   id, then a dotted path; numbers index lists);
 * - `{{m.id}}`: the current item inside a foreach that names it `m`;
 * - `{{date:today+1}}`, `{{date:today 18:00}}`, `{{date:now+2h|Y-m-d\TH:i:sP}}`:
 *   a date computed when the workflow runs (DateExpression).
 *
 * A string that is exactly one reference takes the referenced value as is
 * (a number stays a number, a list stays a list); a reference inside
 * longer text is inserted as text.
 */
final class References
{
    public const PATTERN = '/\{\{\s*([^{}]+?)\s*\}\}/u';

    /** Roots that are not step ids. */
    public const PARAM = 'param';

    public const DATE = 'date';

    /**
     * Every reference inside a string, as its inner text.
     *
     * @return list<string>
     */
    public static function in(string $text): array
    {
        preg_match_all(self::PATTERN, $text, $matches);

        return $matches[1];
    }

    /**
     * The inner text when the whole string is one reference, else null.
     */
    public static function whole(string $text): ?string
    {
        return preg_match('/^\{\{\s*([^{}]+?)\s*\}\}$/u', trim($text), $m) === 1 ? $m[1] : null;
    }

    /**
     * Splits a reference into its root and path: "buscar.messages.0.id" →
     * ['buscar', ['messages', '0', 'id']]; "date:today+1" → ['date', ['today+1']].
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function parse(string $reference): array
    {
        if (str_starts_with($reference, self::DATE.':')) {
            return [self::DATE, [substr($reference, strlen(self::DATE) + 1)]];
        }

        $parts = explode('.', $reference);
        $root = array_shift($parts);

        return [$root, array_values(array_filter($parts, fn (string $p): bool => $p !== ''))];
    }

    /**
     * Every reference anywhere in a value (nested arrays included).
     *
     * @return list<string>
     */
    public static function collect(mixed $value): array
    {
        if (is_string($value)) {
            return self::in($value);
        }

        if (! is_array($value)) {
            return [];
        }

        $found = [];
        foreach ($value as $item) {
            $found = [...$found, ...self::collect($item)];
        }

        return $found;
    }
}
