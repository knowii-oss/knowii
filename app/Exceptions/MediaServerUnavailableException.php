<?php

namespace App\Exceptions;

/**
 * No answer from the media server, or one that is not an answer to the question
 */
final class MediaServerUnavailableException extends MediaServerException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('The media server did not answer: '.$reason.'.');
    }
}
