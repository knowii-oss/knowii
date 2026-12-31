<?php

namespace App\Support\Sessions;

use Closure;
use Illuminate\Session\DatabaseSessionHandler;

/**
 * The sessions of the database, where the requests of one session write one after the other. The row is locked for the write only,
 * never while a request runs: a slow request keeps no other one waiting.
 */
class SharedSessionHandler extends DatabaseSessionHandler
{
    /**
     * @param  Closure(): void  $write  Reads the session of now and writes it
     */
    public function alone(string $sessionId, Closure $write): void
    {
        $this->connection->transaction(function () use ($sessionId, $write): void {
            if (! $this->exists) {
                // Two first requests with one id: one of them makes the row, and both find it
                $this->getQuery()->insertOrIgnore(['id' => $sessionId, 'payload' => '', 'last_activity' => $this->currentTime()]);
                $this->exists = true;
            }
            $this->getQuery()->where('id', $sessionId)->lockForUpdate()->value('id');
            $write();
        });
    }
}
