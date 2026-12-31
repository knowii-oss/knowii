<?php

namespace App\Support\Sessions;

/**
 * What a session of the database (WritesOnlyItsChanges) knows of the other requests of its browser
 */
interface SharedSession
{
    /**
     * Whether the browser got another session since this request read its own: a sign-in, a sign-out or a new password came meanwhile, or
     * the session ended. This request then writes nothing, and its answer sends no cookie of a session
     */
    public function wasReplaced(): bool;

    /**
     * The session as it is stored now, or null when it was replaced
     *
     * @return array<array-key, mixed>|null
     */
    public function storedNow(): ?array;

    /**
     * Writes the changes before the end of the request, in the transaction that is open, and the request goes on
     */
    public function saveNow(): void;
}
