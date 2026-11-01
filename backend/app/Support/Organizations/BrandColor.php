<?php

namespace App\Support\Organizations;

/**
 * El color principal lleva texto blanco encima (menú, botones): si con ese color el texto
 * no se lee bien, se oscurece lo justo para llegar al contraste mínimo (WCAG AA, 4.5:1).
 */
final class BrandColor
{
    public const MIN_CONTRAST = 4.5;

    public static function isHex(string $color): bool
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', $color) === 1;
    }

    public static function contrastWithWhite(string $color): float
    {
        return 1.05 / (self::luminance($color) + 0.05);
    }

    public static function readable(string $color): string
    {
        if (! self::isHex($color)) {
            return Appearance::DEFAULTS['primary'];
        }

        $rgb = self::rgb($color);
        for ($i = 0; $i < 40 && self::contrastWithWhite(self::hex($rgb)) < self::MIN_CONTRAST; $i++) {
            $rgb = array_map(fn (int $c): int => (int) floor($c * 0.95), $rgb);
        }

        return strtoupper(self::hex($rgb));
    }

    private static function luminance(string $color): float
    {
        [$r, $g, $b] = array_map(function (int $c): float {
            $c /= 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, self::rgb($color));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function rgb(string $color): array
    {
        return [hexdec(substr($color, 1, 2)), hexdec(substr($color, 3, 2)), hexdec(substr($color, 5, 2))];
    }

    /** @param  array{0: int, 1: int, 2: int}  $rgb */
    private static function hex(array $rgb): string
    {
        return sprintf('#%02x%02x%02x', ...$rgb);
    }
}
