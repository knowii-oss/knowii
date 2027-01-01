<?php

namespace App\Support;

use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\Storage;

/**
 * Who runs a command on the server
 */
final class ServerUser
{
    /**
     * A command of root would leave files that the application can neither change nor delete
     *
     * @param  ?int  $user  The user of this process. A test names another one
     *
     * @throws BusinessException
     */
    public static function refuseRoot(?int $user = null): void
    {
        $owner = (int) @fileowner(Storage::disk('local')->path(''));
        if (($user ?? posix_geteuid()) === 0 && $owner !== 0) {
            throw new BusinessException("Run this command as the user of the application, not as root: the application can neither delete nor back up the files of root. Put this before it: sudo -u '#{$owner}'");
        }
    }
}
