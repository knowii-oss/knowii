<?php

namespace App\Support\Sessions;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\Auth;
use stdClass;

/**
 * The sessions of the database, where the requests of one session write one after the other. The row is locked for the write only,
 * never while a request runs: a slow request keeps no other one waiting.
 *
 * An id that a new one replaced (a sign-in, a sign-out, a new password) stays known for a minute, with nothing of the person: a request
 * that the browser sent before then learns that the browser has another session now.
 */
class SharedSessionHandler extends DatabaseSessionHandler
{
    /**
     * The payload of an id that was replaced
     */
    private const string REPLACED = 'replaced';

    /**
     * How long a replaced id stays known: longer than a request waits
     */
    private const int REPLACED_SECONDS = 60;

    private bool $isReplaced = false;

    /**
     * Whether the time of the session was not over yet when the request that writes now read it
     */
    private bool $wasOpen = false;

    /**
     * Whether a request writes now: what it reads then stays locked until its write
     */
    private bool $isWriting = false;

    /**
     * @param  bool  $wasOpen  Whether this request found an open session at its start: it goes on, also when its time ended meanwhile
     * @param  bool  $isFirst  Whether this request found no session with this id: it makes the row
     * @param  Closure(): void  $write  Reads the session of now and writes it
     */
    public function alone(string $sessionId, bool $wasOpen, bool $isFirst, Closure $write): void
    {
        $this->wasOpen = $wasOpen;
        $this->isWriting = true;
        try {
            $this->connection->transaction(function () use ($sessionId, $isFirst, $write): void {
                if ($isFirst && ! $this->exists) {
                    // Two first requests with one id: one of them makes the row, and both find it
                    $this->getQuery()->insertOrIgnore(['id' => $sessionId, 'payload' => '', 'last_activity' => $this->currentTime()]);
                    $this->exists = true;
                }
                $write();
            });
        } finally {
            $this->wasOpen = false;
            $this->isWriting = false;
        }
    }

    public function read($sessionId): string|false
    {
        $this->setExists(false);
        $data = parent::read($sessionId);
        $this->isReplaced = $data === self::REPLACED;

        return $this->isReplaced ? '' : $data;
    }

    /**
     * Whether the last read found the row of the session, also one whose time is over
     */
    public function found(): bool
    {
        return $this->exists;
    }

    /**
     * Whether the last read found an id that was replaced
     */
    public function foundReplaced(): bool
    {
        return $this->isReplaced;
    }

    public function destroy($sessionId): bool
    {
        $values = [
            'payload' => base64_encode(self::REPLACED),
            'user_id' => null,
            'ip_address' => null,
            'user_agent' => null,
            // Its time is over in a minute, as the one of a session that nobody used: then the id is free, and the clean-up takes the row
            'last_activity' => $this->currentTime() - $this->minutes * 60 + self::REPLACED_SECONDS,
        ];
        $this->getQuery()->upsert(['id' => $sessionId, ...$values], ['id'], array_keys($values));

        return true;
    }

    /**
     * @param  stdClass  $session
     */
    protected function expired($session): bool
    {
        return ! $this->wasOpen && parent::expired($session);
    }

    protected function getQuery(): Builder
    {
        return $this->isWriting ? parent::getQuery()->lockForUpdate() : parent::getQuery();
    }

    /**
     * The account of the row: the one that this session signs in. The default guard of a request can be another one, which still knows the
     * account after its sign-out
     */
    protected function userId(): int|string|null
    {
        return Auth::guard('web')->id();
    }
}
