<?php

namespace App\Jobs;

use App\Constants;
use App\Support\Films\FilmMessages;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Somebody went out of a film that the people who run its event could download (#1941): they hear it, and a person whom one of them took out does too.
 * It is queued in the transaction of the act, so there is no act without its message, and a retry is harmless (FilmMessages::tellOut).
 */
class TellThatSomebodyIsOut implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private readonly CarbonImmutable $at;

    public function __construct(public readonly int $eventId, public readonly int $personId, public readonly ?int $byId, public readonly bool $isPersonTold, public readonly bool $isHeard)
    {
        // The lines have whole seconds
        $this->at = CarbonImmutable::now()->startOfSecond();
        $this->onQueue(Constants::QUEUE_NOTIFICATIONS);
        $this->beforeCommit();
    }

    final public function handle(): void
    {
        FilmMessages::tellOut($this->eventId, $this->personId, $this->byId, $this->isPersonTold, $this->isHeard, $this->at);
    }
}
