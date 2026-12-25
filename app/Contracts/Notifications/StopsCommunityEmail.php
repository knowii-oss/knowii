<?php

namespace App\Contracts\Notifications;

use App\Models\Community;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * "Stop all email from this community" (#1393, ADR 0084): no notification email about the community goes to the account.
 * Account mail still goes. Only a member of the community stops it and turns it on again, for their own account.
 */
interface StopsCommunityEmail
{
    /**
     * Stop the notification email of the community. A community that is stopped already does not change
     *
     * @throws AuthorizationException
     */
    public function stop(User $user, Community $community): void;

    /**
     * "Turn on again": the other choices of the member count for the community again. Without a stop, nothing changes
     *
     * @throws AuthorizationException
     */
    public function turnOn(User $user, Community $community): void;
}
