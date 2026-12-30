<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * The place of a file does not answer, or it is not the right one (#1943, ADR 0100): nothing was stored, or nobody knows whether the file
 * is there. The answer is 503, and `metadata.reason` tells a program which one. The person reads the message, and the operator reads the
 * problem in the log and in `app:health` (PlaceState), so it is reported there and not here.
 */
final class StorageUnavailableException extends BusinessException implements ShouldntReport
{
    /**
     * WARNING: aligned with STORAGE_UNAVAILABLE_REASON (constants.ts)
     */
    public const string REASON = 'storage_unavailable';

    public const string CANNOT_STORE = 'We cannot store files at the moment. Your text is safe. Try again in a few minutes.';

    public const string CANNOT_OPEN = 'We cannot open this file at the moment. Try again in a few minutes.';

    /**
     * @param  string  $problem  For the operator, never for the person
     */
    private function __construct(string $message, public readonly string $place, public readonly string $problem)
    {
        parent::__construct($message, metadata: ['reason' => self::REASON]);
    }

    public static function toStore(string $place, string $problem): self
    {
        return new self(self::CANNOT_STORE, $place, $problem);
    }

    public static function toOpen(string $place, string $problem): self
    {
        return new self(self::CANNOT_OPEN, $place, $problem);
    }
}
