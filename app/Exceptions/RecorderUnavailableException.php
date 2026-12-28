<?php

namespace App\Exceptions;

/**
 * No answer from the recorder, or one that is not an answer to the question
 */
final class RecorderUnavailableException extends RecorderException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('The recorder did not answer: '.$reason.'.');
    }
}
