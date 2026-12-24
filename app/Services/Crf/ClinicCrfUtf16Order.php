<?php

namespace App\Services\Crf;

final class ClinicCrfUtf16Order
{
    /** Match JavaScript's string comparison and Array.sort order (UTF-16 code units). */
    public static function compare(string $left, string $right): int
    {
        return strcmp(
            mb_convert_encoding($left, 'UTF-16BE', 'UTF-8'),
            mb_convert_encoding($right, 'UTF-16BE', 'UTF-8'),
        );
    }
}
