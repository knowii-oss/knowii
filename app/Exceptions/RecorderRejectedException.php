<?php

namespace App\Exceptions;

use App\Enums\KnowiiRecorderRefusal;

/**
 * The recorder knows the application, and says why it does not do this
 */
final class RecorderRejectedException extends RecorderException
{
    public function __construct(public readonly KnowiiRecorderRefusal $reason)
    {
        parent::__construct('The recorder did not do it: '.$reason->value.'.');
    }
}
