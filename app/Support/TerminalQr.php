<?php

namespace App\Support;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/**
 * Draws a QR code with Unicode half blocks, two modules per character row.
 *
 * Scanners need dark modules on a light background. A terminal draws
 * characters in its foreground colour, so on a dark terminal (light text) the
 * blocks must mark the *light* modules and the quiet zone, or the code comes
 * out inverted and many scanners refuse it.
 */
final class TerminalQr
{
    /** The spec's 4-module margin; a dark terminal has no light border of its own. */
    private const QUIET_ZONE = 4;

    public static function render(string $text, bool $darkTerminal = true): string
    {
        // The UTF-8 ECI prefix confuses some scanners; the payload is ASCII.
        $matrix = Encoder::encode($text, ErrorCorrectionLevel::L(), Encoder::DEFAULT_BYTE_MODE_ENCODING, null, false)->getMatrix();
        $size = $matrix->getWidth();
        $span = $size + 2 * self::QUIET_ZONE;

        // true = draw a block here (the terminal's foreground colour).
        $ink = function (int $x, int $y) use ($matrix, $size, $darkTerminal): bool {
            $mx = $x - self::QUIET_ZONE;
            $my = $y - self::QUIET_ZONE;
            $dark = $mx >= 0 && $my >= 0 && $mx < $size && $my < $size && $matrix->get($mx, $my) === 1;

            return $darkTerminal ? ! $dark : $dark;
        };

        $lines = [];
        for ($y = 0; $y < $span; $y += 2) {
            $line = '';
            for ($x = 0; $x < $span; $x++) {
                $top = $ink($x, $y);
                $bottom = $y + 1 < $span ? $ink($x, $y + 1) : ! $darkTerminal;
                $line .= match (true) {
                    $top && $bottom => '█',
                    $top => '▀',
                    $bottom => '▄',
                    default => ' ',
                };
            }
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }
}
