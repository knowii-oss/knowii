<?php

namespace App\Jobs;

use App\Constants;
use App\Support\Films\FilmMessages;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Tells the people who run an event that its film is ready, or that there is none (#1940). It is queued in the transaction that says so in
 * the row, so there is no film without its message. It holds the id only: a film that is gone, published or made again tells nobody, and a
 * retry is harmless (FilmMessages).
 */
class TellAboutFilms implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public readonly int $replayId)
    {
        $this->onQueue(Constants::QUEUE_NOTIFICATIONS);
        $this->beforeCommit();
    }

    final public function handle(): void
    {
        FilmMessages::tell($this->replayId);
    }
}
