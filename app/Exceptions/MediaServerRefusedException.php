<?php

namespace App\Exceptions;

use App\Enums\KnowiiMediaServerRefusal;

/**
 * The media server does not accept the calls of the application: the key, the secret or the clock
 */
final class MediaServerRefusedException extends MediaServerException
{
    public function __construct(public readonly KnowiiMediaServerRefusal $reason)
    {
        parent::__construct('The media server refused the call: '.$reason->advice().'.');
    }
}
