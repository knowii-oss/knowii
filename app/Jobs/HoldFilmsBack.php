<?php

namespace App\Jobs;

use App\Constants;
use App\Support\Films\FilmMaking;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Stops a film that must not go on now (#1939): a session opened, or a replay, a recording or an account went. Nobody waits for it, and
 * `rooms:settle` does the same each minute.
 */
class HoldFilmsBack implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $uniqueFor = 60;

    public function __construct()
    {
        $this->onQueue(Constants::QUEUE_BROADCASTS);
        $this->afterCommit();
    }

    final public function handle(): void
    {
        FilmMaking::holdBack();
    }
}
