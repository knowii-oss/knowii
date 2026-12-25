<?php

namespace App\Contracts\Notifications;

use App\Enums\KnowiiNotificationEmailGroup;
use App\Models\User;

/**
 * "Stop emails like this" (#1478, ADR 0054, design 5.6 point 8): the stop link of a notification email and its one-click
 * header stop the notification email groups of that email, for the account and in every community. The undo of the page
 * takes back that stop only (#1393, ADR 0084).
 */
interface StopsEmailGroups
{
    /**
     * The groups send no email to the account any more. A group that is off already does not change
     *
     * @param  list<KnowiiNotificationEmailGroup>  $groups
     */
    public function stop(User $user, array $groups): void;

    /**
     * "Undo": each group that a link stopped less than Constants::MAIL_STOP_UNDO_HOURS ago gets back the state of before. A
     * group that the member turned off in the settings, or that a link stopped earlier, does not change
     *
     * @param  list<KnowiiNotificationEmailGroup>  $groups
     */
    public function undo(User $user, array $groups): void;
}
