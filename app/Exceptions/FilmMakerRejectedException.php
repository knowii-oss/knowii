<?php

namespace App\Exceptions;

use App\Enums\KnowiiFilmRefusal;

/**
 * The film maker knows the application, and says why it does not make this film
 */
final class FilmMakerRejectedException extends FilmMakerException
{
    /**
     * @param  ?string  $film  With Busy: the film that it makes
     */
    public function __construct(public readonly KnowiiFilmRefusal $reason, public readonly ?string $film = null)
    {
        parent::__construct('The film maker did not do it: '.$reason->value.'.');
    }
}
