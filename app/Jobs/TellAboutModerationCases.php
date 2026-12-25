<?php

namespace App\Jobs;

use App\Constants;
use App\Contracts\Notifications\Notifies;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Tells the people of closed moderation cases (#1480, ADR 0081): the author about the decision, each reporter about the
 * result. On the queue `notifications`, after the commit of the caller. It holds the ids only and reads the cases again. A
 * retry is harmless: a person who has the line gets nothing twice (ModerationNotices).
 */
class TellAboutModerationCases implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * The cases of one job: a clean-up closes hundreds of them, and each person of a case is told in a transaction of its own
     */
    public const int CASES_PER_JOB = 50;

    /**
     * @param  list<int>  $caseIds
     */
    public static function dispatchInGroups(array $caseIds): void
    {
        foreach (array_chunk($caseIds, self::CASES_PER_JOB) as $group) {
            self::dispatch($group);
        }
    }

    /**
     * @param  list<int>  $caseIds
     */
    public function __construct(public readonly array $caseIds)
    {
        $this->onQueue(Constants::QUEUE_NOTIFICATIONS);
        $this->afterCommit();
    }

    final public function handle(Notifies $notifies): void
    {
        $notifies->deliverModeration($this->caseIds);
    }
}
