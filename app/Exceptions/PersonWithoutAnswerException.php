<?php

namespace App\Exceptions;

/**
 * The media server answers, and gives no answer about somebody in a room (#1976). The next check asks again
 */
final class PersonWithoutAnswerException extends MediaServerException
{
    public function __construct()
    {
        parent::__construct('The media server gave no answer about a person in a room.');
    }
}
