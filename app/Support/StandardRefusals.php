<?php

namespace App\Support;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Laravel\Sanctum\Exceptions\MissingAbilityException;

/**
 * The texts that a refusal has when nobody wrote words for the person: the framework gives them. `ApiResponses` asks, so that the
 * category of an answer says for whom its words are (ADR 0011).
 */
final class StandardRefusals
{
    public static function holds(string $message): bool
    {
        // Read from the framework: the texts follow it when it changes them
        return in_array($message, [
            '',
            new AuthenticationException()->getMessage(),
            new AuthorizationException()->getMessage(),
            new MissingAbilityException()->getMessage(),
        ], true);
    }
}
