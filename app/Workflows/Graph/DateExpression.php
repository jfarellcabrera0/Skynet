<?php

namespace App\Workflows\Graph;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A date computed when a workflow runs, so a saved "mañana" stays tomorrow:
 *
 *     <base>[ HH:MM[:SS]][|<PHP date format>]
 *
 * - base: `today`, `today+N`, `today-N` (days), `now`, `now+N(m|h|d)`, or a
 *   weekday (`lunes`…`domingo`, `monday`…`sunday`: the next one, today
 *   included);
 * - a time sets the clock on that day (not with `now`);
 * - the format defaults to `Y-m-d`, or `Y-m-d\TH:i` with a time or `now`.
 *
 * Evaluated in app.assistant_timezone.
 */
final class DateExpression
{
    private const WEEKDAYS = [
        'lunes' => 1, 'martes' => 2, 'miercoles' => 3, 'miércoles' => 3, 'jueves' => 4, 'viernes' => 5, 'sabado' => 6, 'sábado' => 6, 'domingo' => 7,
        'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7,
    ];

    public static function evaluate(string $expression, ?CarbonImmutable $now = null): string
    {
        $now ??= CarbonImmutable::now((string) config('app.assistant_timezone'));
        [$body, $format] = array_pad(explode('|', $expression, 2), 2, null);

        if (preg_match('/^\s*(today|now|[a-záéíóú]+)\s*(?:([+-])\s*(\d+)\s*([mhd])?)?\s*(?:(\d{1,2}):(\d{2})(?::(\d{2}))?)?\s*$/iu', (string) $body, $m) !== 1) {
            throw new InvalidArgumentException("Invalid date expression [{$expression}].");
        }

        $base = mb_strtolower($m[1]);
        $sign = $m[2] ?? '';
        $amount = (int) ($m[3] ?? 0);
        $unit = mb_strtolower($m[4] ?? '');
        $hasTime = ($m[5] ?? '') !== '';

        if ($base === 'now') {
            if ($hasTime) {
                throw new InvalidArgumentException("[{$expression}]: `now` takes no time; use `today HH:MM`.");
            }

            $date = $now;
            if ($sign !== '') {
                $minutes = $amount * match ($unit) {
                    'm' => 1,
                    'h' => 60,
                    default => 1440,
                };
                $date = $sign === '+' ? $date->addMinutes($minutes) : $date->subMinutes($minutes);
            }
            $format ??= 'Y-m-d\TH:i';
        } else {
            if ($unit !== '' && $unit !== 'd') {
                throw new InvalidArgumentException("[{$expression}]: only days (+N) can be added to a day.");
            }

            if ($base === 'today') {
                $date = $now->startOfDay();
            } elseif (isset(self::WEEKDAYS[$base])) {
                $date = $now->startOfDay();
                while ($date->dayOfWeekIso !== self::WEEKDAYS[$base]) {
                    $date = $date->addDay();
                }
            } else {
                throw new InvalidArgumentException("Invalid date expression [{$expression}].");
            }

            if ($sign !== '') {
                $date = $sign === '+' ? $date->addDays($amount) : $date->subDays($amount);
            }

            if ($hasTime) {
                $hour = (int) $m[5];
                $minute = (int) ($m[6] ?? 0);
                if ($hour > 23 || $minute > 59) {
                    throw new InvalidArgumentException("[{$expression}]: invalid time.");
                }
                $date = $date->setTime($hour, $minute, (int) ($m[7] ?? 0));
            }

            $format ??= $hasTime ? 'Y-m-d\TH:i' : 'Y-m-d';
        }

        return $date->format($format);
    }

    public static function isValid(string $expression): bool
    {
        try {
            self::evaluate($expression);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * The expression for a literal date or datetime recorded on $now, when it
     * is within $maxDays days and in one of the formats tools use; else null.
     * Keeps the literal's format and clock time.
     */
    public static function fromLiteral(string $value, CarbonImmutable $now, int $maxDays = 31): ?string
    {
        $formats = [
            '/^\d{4}-\d{2}-\d{2}$/' => 'Y-m-d',
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/' => 'Y-m-d\TH:i',
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/' => 'Y-m-d\TH:i:s',
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/' => 'Y-m-d\TH:i:sP',
        ];

        foreach ($formats as $pattern => $format) {
            if (preg_match($pattern, $value) !== 1) {
                continue;
            }

            $date = CarbonImmutable::createFromFormat($format, $value, $now->getTimezone());

            if ($date === null || $date->format($format) !== $value) {
                return null;
            }

            $days = (int) $now->startOfDay()->diffInDays($date->setTimezone($now->getTimezone())->startOfDay(), false);

            if (abs($days) > $maxDays) {
                return null;
            }

            $base = 'today'.($days > 0 ? '+'.$days : ($days < 0 ? (string) $days : ''));
            $time = $format === 'Y-m-d' ? '' : ' '.$date->setTimezone($now->getTimezone())->format(str_contains($format, ':s') ? 'H:i:s' : 'H:i');
            $default = $format === 'Y-m-d' || $format === 'Y-m-d\TH:i';

            return $base.$time.($default ? '' : '|'.$format);
        }

        return null;
    }
}
