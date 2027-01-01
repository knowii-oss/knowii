<?php

namespace App\Support\Rooms;

use App\Contracts\Rooms\MediaServer;
use App\Exceptions\MediaServerException;
use App\Models\Event;
use App\Models\RoomSession;
use App\Models\User;
use Closure;
use Illuminate\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;

/**
 * The raised hands of a live room (#1935, ADR 0093). What everybody in the room sees is on the media server, with the person: since
 * when the hand is up. This note in the cache says who may have one, so that a hand
 *
 * - keeps its place in the line when its person loses the connection and comes back, or goes on with another device, and
 * - does not come back with a place that was signed before the hand went down: trim() makes the media server follow the note.
 *
 * The order is the one of our server: the moment when somebody asked, and not the moment when it was their turn to write. Two hands never
 * have the same one. A hand goes with its person: "Leave", a removal and the end of the access take it away, and the note goes with the
 * session, and with a change of the room: it asks the people of one room (ADR 0106). Of somebody who does not come back it goes with their
 * entry in RoomNote. No log line names a person.
 *
 * A session without a note is not one without a hand: a cache can be emptied. So the note of a session whose last hand went down is an
 * empty list, and where there is none, what the media server shows is true.
 */
final class RoomHands
{
    /**
     * Longer than the calls of one change take at most
     */
    private const int LOCK_SECONDS = 15;

    private const int LOCK_WAIT_SECONDS = 3;

    /**
     * Many people can ask at once, for example after "Who wants to speak?"
     */
    private const int LOOKS_EVERY_MS = 50;

    /**
     * Raise the hand of this person, who is in the room. A hand that is up keeps its time
     *
     * @throws ModelNotFoundException<Event> The person is not in the room
     * @throws MediaServerException|LockTimeoutException
     */
    public static function raise(User $user, Event $event): void
    {
        $askedAt = now()->getTimestampMs();
        $session = RoomSessions::openOf($event) ?? throw RoomRights::notFound($event);
        self::inOrder($session, static function () use ($session, $user, $event, $askedAt): void {
            $before = self::known($session);
            $raisedAt = $before[$user->cuid] ?? self::placeOf($askedAt, array_values($before));
            self::keep($session, [...$before, $user->cuid => $raisedAt]);
            $isShown = false;
            try {
                // Also when the note has it: the person can be here with a place of before. It says whether they are there
                $isShown = app(MediaServer::class)->showHand(SessionRooms::roomOf($session, $user->cuid)->name(), $user->cuid, $raisedAt);
            } finally {
                if (! $isShown) {
                    self::keep($session, $before);
                }
            }
            throw_if(! $isShown, RoomRights::notFound($event));
        });
    }

    /**
     * Lower the hand of this person, also when they are not there
     *
     * @throws MediaServerException|LockTimeoutException
     */
    public static function lower(RoomSession $session, string $cuid): void
    {
        self::take($session, static fn (string $one): bool => $one === $cuid);
    }

    /**
     * Lower the hands of everybody
     *
     * @param  int|null  $until  The newest hand that the caller saw, in milliseconds since 1970: one that came later stays up. Null: all of them
     *
     * @throws MediaServerException|LockTimeoutException
     */
    public static function lowerAll(RoomSession $session, ?int $until = null): void
    {
        self::take($session, static fn (string $one, int $raisedAt): bool => $until === null || $raisedAt <= $until);
    }

    /**
     * The hand that a person brings in with a new place. Somebody who comes in anew has none
     *
     * @param  bool  $isSameVisit  They come back by themselves after a lost connection, or are in the room now, on this device or another one
     * @param  int|null  $shown  The hand that everybody sees of them now
     * @return int|null Since when it is up
     *
     * @throws LockTimeoutException
     */
    public static function bring(RoomSession $session, string $cuid, bool $isSameVisit, ?int $shown = null): ?int
    {
        $note = self::read($session);
        $raisedAt = $note === null ? $shown : $note[$cuid] ?? null;
        if ($raisedAt === null || $isSameVisit) {
            return $raisedAt;
        }
        self::inOrder($session, static fn () => self::keep($session, array_diff_key(self::read($session) ?? [], [$cuid => true])));

        return null;
    }

    /**
     * These people are out: their places were taken away, so their hands go
     */
    public static function left(RoomSession $session, string ...$cuids): void
    {
        if (array_intersect_key(self::read($session) ?? [], array_flip($cuids)) === []) {
            return;
        }
        try {
            self::inOrder($session, static fn () => self::keep($session, array_diff_key(self::read($session) ?? [], array_flip($cuids))));
        } catch (LockTimeoutException) {
            // They are out already, and the note goes some minutes later
        }
    }

    /**
     * The session ended: nothing says any more whose hand was up
     */
    public static function forgetAll(RoomSession $session): void
    {
        Cache::forget(self::key($session));
    }

    /**
     * What everybody sees is what the note says: a hand that went down stays down, and one that is up comes back. Called when somebody
     * comes or goes, and each minute
     *
     * @param  list<MediaPerson>  $people  Who is there, as the caller just read it
     *
     * @throws MediaServerException|LockTimeoutException
     */
    public static function trim(RoomSession $session, array $people): void
    {
        if ((self::read($session) ?? []) === [] && ! array_any($people, static fn (MediaPerson $person): bool => $person->hand !== null)) {
            return;
        }
        self::inOrder($session, static function () use ($session): void {
            $there = self::there($session);
            // Who can still come back has an entry in the other note. The check of the next minute is still inside the time that the privacy
            // policy says
            $since = now()->subMinutes(RoomNote::MINUTES - 1)->getTimestamp();
            $canReturn = array_filter(RoomNote::read($session), static fn (array $entry): bool => $entry['seen'] > $since);
            $hands = array_intersect_key(self::read($session) ?? self::shownBy($there), [...$there, ...$canReturn]);
            self::keep($session, $hands);
            foreach ($there as $cuid => $person) {
                if ($person->hand !== ($hands[$cuid] ?? null)) {
                    app(MediaServer::class)->showHand($person->room, $cuid, $hands[$cuid] ?? null);
                }
            }
        });
    }

    /**
     * First the note: these hands are down, whatever the media server answers
     *
     * @param  Closure(string, int): bool  $isMeant
     *
     * @throws MediaServerException|LockTimeoutException
     */
    private static function take(RoomSession $session, Closure $isMeant): void
    {
        self::inOrder($session, static function () use ($session, $isMeant): void {
            self::keep($session, array_filter(self::known($session), static fn (int $at, string $cuid): bool => ! $isMeant($cuid, $at), ARRAY_FILTER_USE_BOTH));
            foreach (self::there($session) as $cuid => $person) {
                if ($person->hand !== null && $isMeant($cuid, $person->hand)) {
                    app(MediaServer::class)->showHand($person->room, $cuid, null);
                }
            }
        });
    }

    /**
     * The hands of now, under the lock
     *
     * @return array<string, int>
     *
     * @throws MediaServerException
     */
    private static function known(RoomSession $session): array
    {
        return self::read($session) ?? self::shownBy(self::there($session));
    }

    /**
     * @param  array<string, MediaPerson>  $there
     * @return array<string, int>
     */
    private static function shownBy(array $there): array
    {
        return array_filter(array_map(static fn (MediaPerson $person): ?int => $person->hand, $there), is_int(...));
    }

    /**
     * The first moment from this one on that no other hand has. Nobody waits longer than the lock lets them: an earlier moment comes from
     * another clock, and goes behind the others
     *
     * @param  list<int>  $others
     */
    private static function placeOf(int $askedAt, array $others): int
    {
        $newest = max([0, ...$others]);
        $at = $askedAt < $newest - self::LOCK_WAIT_SECONDS * 1000 ? $newest + 1 : $askedAt;
        while (in_array($at, $others, true)) {
            $at++;
        }

        return $at;
    }

    /**
     * The people who are in the session now, each in their room, by their account
     *
     * @return array<string, MediaPerson>
     *
     * @throws MediaServerException
     */
    private static function there(RoomSession $session): array
    {
        return array_column(array_filter(SessionRooms::once(SessionRooms::connections(SessionRooms::of($session))), static fn (MediaPerson $person): bool => ! $person->isHidden), null, 'identity');
    }

    /**
     * @param  Closure(): void  $change
     *
     * @param-immediately-invoked-callable $change
     *
     * @throws LockTimeoutException
     */
    private static function inOrder(RoomSession $session, Closure $change): void
    {
        $lock = Cache::lock(self::key($session).':lock', self::LOCK_SECONDS);
        // Each lock of Laravel has it, and their contract does not name it
        if ($lock instanceof Lock) {
            $lock->betweenBlockedAttemptsSleepFor(self::LOOKS_EVERY_MS);
        }
        $lock->block(self::LOCK_WAIT_SECONDS, $change);
    }

    /**
     * Since when each hand is up, by account. Null: there is no note
     *
     * @return array<string, int>|null
     */
    private static function read(RoomSession $session): ?array
    {
        $stored = Cache::get(self::key($session));

        return is_array($stored) ? array_filter($stored, static fn ($at, $cuid): bool => is_int($at) && is_string($cuid), ARRAY_FILTER_USE_BOTH) : null;
    }

    /**
     * @param  array<string, int>  $hands
     */
    private static function keep(RoomSession $session, array $hands): void
    {
        // The check of each minute writes it again. An empty one stays longer than a place of before opens the room with its hand
        Cache::put(self::key($session), $hands, RoomNote::MINUTES * 60);
        // The end of the session forgets the note after its commit. One that is written later finds the end here
        if (! RoomSession::query()->open()->whereKey($session->id)->exists()) {
            self::forgetAll($session);
        }
    }

    private static function key(RoomSession $session): string
    {
        return 'rooms:hands:'.$session->cuid;
    }
}
