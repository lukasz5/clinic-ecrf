<?php

namespace App\Support;

/**
 * Shades derived from one brand colour. Buttons use the exact colour with dark
 * or light text, whichever reads better; links and small text use a shade dark
 * enough for WCAG AA (4.5:1) on white and on the tinted panels.
 */
final class BrandPalette
{
    private const LIGHT_TEXT = '#ffffff';

    /** The interface ink first; black covers the mid tones that neither white nor ink reads on. */
    private const DARK_TEXTS = ['#17211f', '#000000'];

    private const MINIMUM_CONTRAST = 4.5;

    /** @return array<string, string> CSS custom properties */
    public static function from(string $primary): array
    {
        $onPrimary = self::LIGHT_TEXT;
        foreach ([self::LIGHT_TEXT, ...self::DARK_TEXTS] as $candidate) {
            if (self::contrast($primary, $onPrimary = $candidate) >= self::MINIMUM_CONTRAST) {
                break;
            }
        }
        // Hovering moves the surface away from its text colour, never towards it.
        $hover = self::mix($primary, $onPrimary === self::LIGHT_TEXT ? '#000000' : '#ffffff', 0.18);
        $panel = self::mix($primary, '#ffffff', 0.94);
        $text = $primary;
        while (self::contrast($text, $panel) < self::MINIMUM_CONTRAST) {
            $text = self::mix($text, '#000000', 0.06);
        }

        return [
            '--brand-primary' => $primary,
            '--brand-primary-hover' => $hover,
            '--brand-on-primary' => $onPrimary,
            '--color-clinic-50' => $panel,
            '--color-clinic-100' => self::mix($primary, '#ffffff', 0.84),
            '--color-clinic-500' => $text,
            '--color-clinic-600' => $text,
            '--color-clinic-700' => self::mix($text, '#000000', 0.18),
            '--brand-panel-start' => self::mix($text, '#000000', 0.12),
            '--brand-panel-middle' => self::mix($text, '#000000', 0.5),
            '--brand-panel-end' => self::mix($text, '#000000', 0.76),
        ];
    }

    public static function contrast(string $first, string $second): float
    {
        [$a, $b] = [self::luminance($first), self::luminance($second)];

        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }

    private static function luminance(string $colour): float
    {
        [$red, $green, $blue] = array_map(static function (int $channel): float {
            $value = $channel / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, self::channels($colour));

        return 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;
    }

    private static function mix(string $colour, string $with, float $share): string
    {
        $target = self::channels($with);

        return '#'.implode('', array_map(
            static fn (int $channel, int $index): string => sprintf('%02x', (int) round($channel + ($target[$index] - $channel) * $share)),
            self::channels($colour),
            [0, 1, 2],
        ));
    }

    /** @return array{int, int, int} */
    private static function channels(string $colour): array
    {
        return array_map(hexdec(...), str_split(substr($colour, 1), 2));
    }
}
