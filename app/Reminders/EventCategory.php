<?php

namespace App\Reminders;

/**
 * Calendar event categories and their default reminder schedule. These
 * defaults are the shipped behaviour; the model classifier and the owner's
 * reminder rules only refine them.
 *
 * "Time to leave" alerts are not here: the existing one-hour notice covers
 * them until the trip planner exists.
 */
enum EventCategory: string
{
    case Celebration = 'celebracion';
    case Trip = 'viaje';
    case Important = 'importante';
    case Medical = 'medico';
    case Birthday = 'cumpleanos';
    case Routine = 'rutina';

    /** 1 (routine) to 3 (prepare well ahead). */
    public function importance(): int
    {
        return match ($this) {
            self::Celebration, self::Trip, self::Important => 3,
            self::Medical, self::Birthday => 2,
            self::Routine => 1,
        };
    }

    /**
     * Default reminders, as days before the event.
     *
     * @return list<int>
     */
    public function defaultDaysBefore(): array
    {
        return match ($this) {
            self::Celebration => [30, 7, 1],
            self::Trip => [14, 2],
            self::Important, self::Medical => [1],
            self::Birthday => [7, 0],
            self::Routine => [],
        };
    }

    /**
     * What to prepare at a given lead time, appended to the reminder body.
     */
    public function task(int $daysBefore): ?string
    {
        return match ([$this, $daysBefore]) {
            [self::Celebration, 30] => 'Piensa en el regalo, la ropa y confirmar asistencia.',
            [self::Trip, 14] => 'Revisa documentos y reservas.',
            [self::Trip, 2] => 'Prepara la maleta.',
            [self::Important, 1] => 'Prepáralo hoy.',
            [self::Birthday, 7] => 'Piensa en el regalo.',
            default => null,
        };
    }
}
