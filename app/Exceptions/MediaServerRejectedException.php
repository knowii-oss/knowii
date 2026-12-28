<?php

namespace App\Exceptions;

/**
 * The media server knows the application and refuses this call for good (#1931): the same call gets the same answer the next time.
 * A caller does something else in place of a new try
 */
final class MediaServerRejectedException extends MediaServerException
{
    public function __construct()
    {
        parent::__construct('The media server refused the call for good: it answered with the status 400.');
    }
}
