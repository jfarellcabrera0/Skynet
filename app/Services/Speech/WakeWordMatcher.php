<?php

namespace App\Services\Speech;

use Illuminate\Support\Str;

/**
 * Finds the wake word in a transcript and splits off what was said after it,
 * so "Oye Skynet, ¿qué tengo mañana?" runs as a turn without a second clip.
 */
final class WakeWordMatcher
{
    /** @var list<string> */
    private array $words;

    /**
     * @param  list<string>|null  $words  null = config('voice.wake.words')
     */
    public function __construct(?array $words = null)
    {
        $configured = $words ?? explode(',', (string) config('voice.wake.words'));
        $this->words = array_values(array_filter(array_map(fn (string $word): string => self::normalize($word), $configured)));
    }

    /**
     * @return array{matched: bool, command: string}
     */
    public function match(string $transcript): array
    {
        $normalized = self::normalize($transcript);

        foreach ($this->words as $word) {
            if (preg_match('/\b'.preg_quote($word, '/').'\b/u', $normalized, $found, PREG_OFFSET_CAPTURE) === 1) {
                $after = substr($normalized, $found[0][1] + strlen($found[0][0]));

                return ['matched' => true, 'command' => self::command($transcript, $after)];
            }
        }

        return ['matched' => false, 'command' => ''];
    }

    /**
     * The words after the wake word, taken from the original transcript so
     * accents and capitals survive. Normalising keeps the word count, so the
     * tail of the original with as many words as $after is the command.
     */
    private static function command(string $transcript, string $after): string
    {
        $wanted = preg_split('/\s+/u', trim($after), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // Tokens with no letter or digit ("," "—") vanish when normalised.
        $original = array_values(array_filter(
            preg_split('/\s+/u', trim($transcript), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            fn (string $token): bool => preg_match('/[\p{L}\p{N}]/u', $token) === 1,
        ));
        $tail = $wanted === [] ? [] : array_slice($original, -count($wanted));

        return (string) preg_replace('/^[\p{P}\s]+|[\p{P}\s]+$/u', '', implode(' ', $tail));
    }

    private static function normalize(string $text): string
    {
        $ascii = Str::lower(Str::ascii($text));

        // Punctuation becomes a space so word boundaries still line up.
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/', ' ', $ascii)));
    }
}
