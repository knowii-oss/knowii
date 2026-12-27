<?php

namespace App\Support;

/**
 * Sizes in words, as the pages write them (WARNING: aligned with bytesInWords and limitInWords, byte-sizes.ts). 1 GB is 1024 MB.
 */
final class ByteSizes
{
    public const int KB = 1024;

    public const int MB = 1024 * self::KB;

    public const int GB = 1024 * self::MB;

    /**
     * "3.0 GB", "48.2 MB", "640 KB": one digit after the point below 100
     */
    public static function inWords(int $bytes): string
    {
        return match (true) {
            $bytes >= self::GB => self::short($bytes / self::GB).' GB',
            $bytes >= self::MB => self::short($bytes / self::MB).' MB',
            default => max($bytes > 0 ? 1 : 0, (int) round($bytes / self::KB)).' KB',
        };
    }

    /**
     * A limit: "10 GB" when it is a whole number, as the operator wrote it
     */
    public static function limitInWords(int $bytes): string
    {
        return $bytes % self::GB === 0 ? intdiv($bytes, self::GB).' GB' : self::inWords($bytes);
    }

    private static function short(float $value): string
    {
        return number_format($value, $value >= 100 ? 0 : 1, '.', '');
    }
}
