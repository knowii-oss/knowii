<?php

namespace App\Contracts\Notifications;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * The settings of the notification email of an account (#1393, ADR 0084). Only the member changes them, for their own
 * account and for every community: no input names another account.
 */
interface UpdatesNotificationEmailSettings
{
    /**
     * Each key is optional, and what is not given does not change. `rhythm`: KnowiiNotificationEmailRhythm. `quiet_hours`:
     * `from`, `until` or both, "22:00" and "08:00", wall times of the account: a time that is not given does not change, and the
     * same value twice means no quiet hours.
     * `groups`: true (the group is on, and its emails follow the rhythm) or false (off), by the name of the group
     *
     * @param  array<mixed>  $input
     *
     * @throws ValidationException
     */
    public function update(User $user, array $input): void;
}
