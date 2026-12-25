<?php

namespace App\Jobs;

use App\Constants;
use App\Contracts\Notifications\Notifies;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Tells the people who may decide on the case of a new report (#1480, ADR 0081). On the queue `notifications`, after the
 * commit of the report. It holds the id only and reads the report again: a report that was withdrawn, or whose case is closed,
 * tells nobody. A retry is harmless: a line that says it already stays as it is (ModerationNotices).
 */
class TellAboutNewReport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public readonly int $reportId)
    {
        $this->onQueue(Constants::QUEUE_NOTIFICATIONS);
        $this->afterCommit();
    }

    final public function handle(Notifies $notifies): void
    {
        $notifies->deliverReport($this->reportId);
    }
}
