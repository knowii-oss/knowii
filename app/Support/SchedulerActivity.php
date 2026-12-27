<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * The last sign of the scheduler (#1452, ADR 0088), kept in the cache: its start, or the end of a run of `access:settle`,
 * which comes each minute. `app:health` reads it: while the scheduler does not run, no access ends and no reminder goes.
 */
final class SchedulerActivity
{
    private const string CACHE_KEY = 'scheduler:last-run-ended-at';

    private const int KEPT_SECONDS = 86400;

    public static function record(): void
    {
        Cache::put(self::CACHE_KEY, CarbonImmutable::now()->getTimestamp(), self::KEPT_SECONDS);
    }

    public static function lastAt(): ?CarbonImmutable
    {
        $timestamp = Cache::get(self::CACHE_KEY);

        // A cache store can give a number back as text
        return is_numeric($timestamp) ? CarbonImmutable::createFromTimestampUTC((int) $timestamp) : null;
    }
}
