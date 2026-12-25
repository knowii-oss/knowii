<?php

namespace App\Contracts\Notifications;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * "Pause all email" (#1393, ADR 0084): no notification email goes to the account until the end of the pause. Account mail
 * still goes. Only the member pauses, for their own account.
 */
interface PausesNotificationEmail
{
    /**
     * Start a pause now. `duration`: KnowiiNotificationEmailPause. A pause that runs gets the new end
     *
     * @param  array<mixed>  $input
     *
     * @throws ValidationException
     */
    public function pause(User $user, array $input): void;

    /**
     * "End the pause". Without a pause, nothing changes
     */
    public function end(User $user): void;
}
