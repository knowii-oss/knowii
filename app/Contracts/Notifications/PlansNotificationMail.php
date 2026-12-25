<?php

namespace App\Contracts\Notifications;

/**
 * Queues the notification emails whose moment came (#1393, ADR 0084). The command `notifications:mail` calls it every minute.
 */
interface PlansNotificationMail
{
    /**
     * Look at each account whose row is due: queue its email, move its row to a later moment, or delete the row when nothing
     * waits any more
     *
     * @return array{queued: int, moved: int, ended: int, failed: int}
     */
    public function plan(): array;
}
