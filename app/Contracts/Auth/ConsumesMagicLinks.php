<?php

namespace App\Contracts\Auth;

use App\Models\User;

/**
 * A link is valid for the address that it was sent to (ADR 0058): when the account has another address now, the link gives
 * no account.
 */
interface ConsumesMagicLinks
{
    /**
     * The user of a valid link, without using it up (the confirmation page shows the address), or null.
     */
    public function peek(string $token): ?User;

    /**
     * The user of a valid link, which is used up at once, or null.
     */
    public function consume(string $token): ?User;

    /**
     * The landing that was kept beside the link, read and deleted at once, or null. Call it before consume(): using the
     * link up deletes its landing too.
     */
    public function pullLanding(string $token): ?string;

    /**
     * Whether the link confirms a sensitive action of a signed-in account (ADR 0078): it never signs a person in
     */
    public function isProof(string $token): bool;
}
