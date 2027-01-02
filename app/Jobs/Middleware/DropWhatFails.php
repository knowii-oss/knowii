<?php

namespace App\Jobs\Middleware;

use Closure;

/**
 * A live message that cannot be sent is over: the log says it, and no failed job keeps for days to whom it went (#2048). For a message that
 * only says "read it again", and whose pages do that by themselves too
 */
final class DropWhatFails
{
    public function handle(object $job, Closure $next): void
    {
        rescue(static fn () => $next($job));
    }
}
