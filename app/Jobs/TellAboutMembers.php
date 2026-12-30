<?php

namespace App\Jobs;

use App\Constants;
use App\Models\MemberAlert;
use App\Support\MemberAlerts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Tells the people who manage a community that it is nearly full or full (#1910, ADR 0090). On the queue `notifications`, after the
 * commit of the join. It holds the id only: a message that is gone, because the plan has another number, tells nobody. A retry is
 * harmless (MemberAlerts).
 */
class TellAboutMembers implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public readonly int $alertId)
    {
        $this->onQueue(Constants::QUEUE_NOTIFICATIONS);
        $this->afterCommit();
    }

    final public function handle(): void
    {
        $alert = MemberAlert::query()->with('community')->find($this->alertId);
        if ($alert !== null) {
            MemberAlerts::tell($alert);
        }
    }
}
