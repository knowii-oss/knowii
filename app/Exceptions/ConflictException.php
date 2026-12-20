<?php

namespace App\Exceptions;

/**
 * Thrown when a request meets a state that another person changed first (e.g., a moderation case that another person of
 * the team decided). The answer is 409 with the message, which the reader may read.
 */
class ConflictException extends BusinessException
{
    //
}
