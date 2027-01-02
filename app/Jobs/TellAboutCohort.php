<?php

namespace App\Jobs;

use App\Constants;
use App\Enums\KnowiiFeature;
use App\Support\CohortMessages;
use App\Support\Features;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Sends what the lines about a cohort say (#2064, ADR 0108): to the open pages, and by email. On the queue `notifications`, after the commit of
 * what they tell. It holds the ids of the lines only: a line that is gone tells nobody. A retry is harmless (CohortMessages).
 */
class TellAboutCohort implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * @param  list<int>  $lineIds
     * @param  bool  $isNews  Not for a line that was there before: the open pages read it again, and say nothing
     */
    public function __construct(public readonly array $lineIds, public readonly bool $isNews = true)
    {
        $this->onQueue(Constants::QUEUE_NOTIFICATIONS);
        $this->afterCommit();
    }

    final public function handle(): void
    {
        // A feature that is off tells nobody
        if (Features::exists(KnowiiFeature::Cohorts)) {
            CohortMessages::tell($this->lineIds, $this->isNews);
        }
    }
}
