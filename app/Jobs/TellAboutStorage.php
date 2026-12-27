<?php

namespace App\Jobs;

use App\Constants;
use App\Models\Community;
use App\Models\StorageAlert;
use App\Support\StorageAlerts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Tells the people who manage a community that its storage is nearly full or full (#1909, ADR 0089). On the queue
 * `notifications`, after the commit of the file. It holds the ids only: a message that is gone, because there is room again,
 * tells nobody. A retry is harmless (StorageAlerts).
 */
class TellAboutStorage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public readonly int $alertId, public readonly int $communityId)
    {
        $this->onQueue(Constants::QUEUE_NOTIFICATIONS);
        $this->afterCommit();
    }

    final public function handle(): void
    {
        $alert = StorageAlert::query()->find($this->alertId);
        $community = Community::query()->find($this->communityId);
        if ($alert !== null && $community !== null) {
            StorageAlerts::tell($alert, $community);
        }
    }
}
