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
     * The same, asked while the request runs
     */
    public function isReplacedNow(): bool;

    /**
     * The version of the sessions of the account (EndOutdatedSessions) that the session has now in the database
     */
    public function versionNow(): int;

    /**
     * Writes the changes before the end of the request, in the transaction that is open, and the request goes on
     */
    public function saveNow(): void;

    /**
     * Whether a person is signed in with this session, or is at a step of a sign-in: its cookie then has the name of
     * SharedSessions::accountCookie()
     */
    public function signsIn(): bool;
}
