<?php

namespace App\Reminders;

use Illuminate\Support\Str;

/**
 * Keyword rules over the event title (Spanish, Catalan and English). Always
 * available and instant; anything it doesn't recognise is routine.
 */
class RuleBasedEventClassifier implements EventClassifier
{
    /**
     * Checked in order, so "cena de cumpleaños" is a birthday, not a celebration.
     * Words are matched on ASCII-folded, lower-cased titles.
     *
     * @var array<string, list<string>>
     */
    private const KEYWORDS = [
        'cumpleanos' => ['cumpleanos', 'cumple', 'aniversari', 'birthday', 'bday'],
        'celebracion' => ['boda', 'casament', 'wedding', 'bautizo', 'comunion', 'despedida', 'graduacion', 'fiesta', 'festa', 'celebracion'],
        'viaje' => ['vuelo', 'flight', 'viaje', 'viatge', 'trip', 'aeropuerto', 'aeroport', 'airport', 'hotel', 'ave ', 'renfe', 'check-in', 'vacaciones', 'vacances'],
        'medico' => ['medico', 'metge', 'doctor', 'dentista', 'hospital', 'clinica', 'cap ', 'analisis', 'analitica', 'revision medica', 'fisio', 'psicolog', 'oculista', 'dermat'],
        'importante' => ['examen', 'exam', 'entrevista', 'interview', 'defensa', 'presentacion', 'notaria', 'notario', 'juicio', 'firma', 'deadline', 'entrega'],
    ];

    public function classify(array $event): Classification
    {
        return new Classification(self::categoryFor((string) ($event['title'] ?? '')), 'rules');
    }

    public static function categoryFor(string $title): EventCategory
    {
        // Pad with spaces so short keywords ("cap ", "ave ") only match whole words.
        $folded = ' '.self::fold($title).' ';

        foreach (self::KEYWORDS as $category => $words) {
            foreach ($words as $word) {
                if (str_contains($folded, $word)) {
                    return EventCategory::from($category);
                }
            }
        }

        return EventCategory::Routine;
    }

    public static function fold(string $text): string
    {
        return mb_strtolower(Str::ascii(trim($text)));
    }
}
