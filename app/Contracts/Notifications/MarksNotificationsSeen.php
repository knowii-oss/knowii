<?php

namespace App\Contracts\Notifications;

use App\Models\User;

interface MarksNotificationsSeen
{
    /**
     * The lines, or what they are about, were on screen in a visible tab: the client says so. Set `seen_at` on the rows of the member. Rows that do not exist, or that belong to
     * another member, are ignored.
     *
     * @param  array<mixed>  $input  notification_cuids: 1 to 100 cuids; as_of (optional): by cuid, the `updated_at`
     *                               of the line that was on screen: a line that changed after it stays new
     */
    public function seen(User $user, array $input): void;
}
