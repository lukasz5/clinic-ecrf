<?php

namespace App\Services\Crf;

use JsonException;
use stdClass;

/**
 * Cross-runtime canonical integrity payload used by the public clinic-crf transport.
 *
 * Values are type-tagged, objects become UTF-16-sorted key/value pairs and
 * numbers use their big-endian IEEE-754 bits. The result is identical in PHP
 * and JavaScript without relying on runtime-specific decimal formatting. This
 * deliberately differs from the internal audit canonicalizer.
 */
final class ClinicCrfCanonicalJson
{
    /** @throws JsonException */
    public static function encode(mixed $value): string
    {
        return json_encode(
            self::node($value),
            JSON_THROW_ON_ERROR
                | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_LINE_TERMINATORS,
        );
    }

    /** @throws JsonException */
    private static function node(mixed $value): array
    {
        if ($value === null) {
            return ['null'];
        }
        if (is_bool($value)) {
            return ['boolean', $value];
        }
        if (is_string($value)) {
            return ['string', $value];
        }
        if (is_int($value) || is_float($value)) {
            if (abs($value) > 9007199254740991) {
                throw new JsonException('Canonical clinic-crf integrity number exceeds the interoperable safe range.');
            }
            $number = (float) $value;
            if (! is_finite($number)) {
                throw new JsonException('Canonical clinic-crf integrity payload requires finite numbers.');
            }
            if ($number == 0.0) {
                $number = 0.0;
            }

            return ['number', bin2hex(pack('E', $number))];
        }
        if (is_array($value) && array_is_list($value)) {
            return ['array', array_map(self::node(...), $value)];
        }
        if ($value instanceof stdClass || is_array($value)) {
            $pairs = [];
            foreach ($value as $key => $item) {
                $pairs[] = [(string) $key, self::node($item)];
            }
            usort($pairs, fn (array $left, array $right): int => ClinicCrfUtf16Order::compare($left[0], $right[0]));

            return ['object', $pairs];
        }

        throw new JsonException('Unsupported value in canonical clinic-crf integrity payload.');
    }
}
