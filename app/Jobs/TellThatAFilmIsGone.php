<?php

namespace App\Jobs;

use App\Constants;
use App\Support\Films\FilmMessages;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Tells the people who went out of a replay that could not be made again (#1941) that its film is deleted. It is queued in the transaction
 * that lets the film go (ReplayChange), so there is no end without its message, and a retry is harmless.
 */
class TellThatAFilmIsGone implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * @param  list<int>  $userIds
     * @param  string  $film  Which film of the event it was: nobody hears it twice about one
     */
    public function __construct(public readonly int $eventId, public readonly array $userIds, public readonly string $film)
    {
        $this->onQueue(Constants::QUEUE_NOTIFICATIONS);
        $this->beforeCommit();
    }

    final public function handle(): void
    {
        foreach ($this->userIds as $userId) {
            FilmMessages::tellGone($this->eventId, $userId, $this->film);
        }
    }
}
