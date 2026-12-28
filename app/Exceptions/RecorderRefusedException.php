<?php

namespace App\Exceptions;

/**
 * The recorder does not accept the calls of the application: the secret is another one
 */
final class RecorderRefusedException extends RecorderException
{
    public function __construct()
    {
        parent::__construct('The recorder refused the call: MEDIA_SECRET must be the same in the .env of the application and in the .env of the media project.');
    }
}
