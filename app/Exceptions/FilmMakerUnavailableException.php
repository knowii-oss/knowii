<?php

namespace App\Exceptions;

/**
 * No answer from the film maker, or one that is not an answer to the question. Another secret counts here too: the film waits until the
 * operator has repaired it
 */
final class FilmMakerUnavailableException extends FilmMakerException
{
    public function __construct(string $reason)
    {
        parent::__construct('The film maker did not answer: '.$reason.'.');
    }
}
