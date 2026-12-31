<?php

namespace App\Jobs;

use App\Constants;
use App\Support\OwnershipOffers;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Tells the owner of a community that a question about a new owner ended without an answer (#1910, ADR 0035). On the queue
 * `notifications`, after the commit of what ended it. A retry is harmless (OwnershipOffers::tell()).
 */
class TellAboutOwnershipOffer implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public readonly int $offerId)
    {
        $this->onQueue(Constants::QUEUE_NOTIFICATIONS);
        $this->afterCommit();
    }

    final public function handle(): void
    {
        OwnershipOffers::tell($this->offerId);
    }
}
