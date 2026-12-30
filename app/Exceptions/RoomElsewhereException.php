<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * A device came back to the live room by itself, and the person went on with another one meanwhile (#1934). `metadata.elsewhere` tells
 * it from a 409 that gets better with the next try. It goes to no log, as RoomRefusedException
 */
final class RoomElsewhereException extends ConflictException implements ShouldntReport
{
    public const string MESSAGE = 'You went on with another device.';

    public static function make(): self
    {
        return new self(self::MESSAGE, metadata: ['elsewhere' => true]);
    }
}
