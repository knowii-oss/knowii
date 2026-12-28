<?php

namespace App\Support\Rooms;

use Illuminate\Support\Facades\Cache;

/**
 * After a call without an answer, the jobs of the live rooms leave the media server alone for some seconds (#1931): their worker
 * sends the live updates of the whole instance too, and a call that waits holds it. `rooms:settle` and the requests of a person still
 * ask, so nothing depends on this pause.
 */
final class MediaServerPause
{
    public const int SECONDS = 5;

    private const string KEY = 'rooms:no-answer';

    public static function start(): void
    {
        Cache::put(self::KEY, true, self::SECONDS);
    }

    public static function isOn(): bool
    {
        return Cache::has(self::KEY);
    }
}
