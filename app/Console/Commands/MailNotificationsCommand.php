<?php

namespace App\Console\Commands;

use App\Contracts\Notifications\PlansNotificationMail;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The planner of the notification emails (#1393, ADR 0084), every minute: it queues the email of each member with replies or
 * mentions that the member did not see, at the moment that the member chose. It prints one line with numbers only.
 */
#[Signature('notifications:mail')]
#[Description('Queue the notification emails whose moment came')]
class MailNotificationsCommand extends Command
{
    public function handle(PlansNotificationMail $planner): int
    {
        $result = $planner->plan();

        $this->line("Notification emails queued: {$result['queued']}, later: {$result['moved']}, nothing waits: {$result['ended']}, failed: {$result['failed']}");

        return self::SUCCESS;
    }
}
