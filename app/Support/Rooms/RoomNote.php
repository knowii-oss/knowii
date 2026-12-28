<?php

namespace App\Support\Rooms;

use App\Models\RoomSession;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Who got a place in a session, or was there, in the last minutes (#1931, ADR 0093): a note in the cache, so that a place that was
 * given and not used yet also ends with the access. It is no list of who came: an entry goes some minutes after the person, and
 * the whole note goes when the session ends.
 *
 * One value of the cache for each session, changed under a lock. Never call it inside a transaction: the lock is a row when the
 * cache is the database.
 *
 * An entry, by the cuid of the account:
 *
 * - `given`: the start of the request that got the last place, or the moment when the person was first seen there. Null: no place
 *   of now, because it was taken away or the account never had one;
 * - `seen`: the last moment that the person was there or got a place. The entry goes some minutes after it;
 * - `out`: when a sign-in of the account ended. A place of before is worthless;
 * - `token`: the id of the API token that asked for the place, or null for a browser.
 *
 * @phpstan-type Entry array{given: ?float, seen: float, out: ?float, token: ?int}
 */
final class RoomNote
{
    /**
     * How long an entry stays after the person. The media server renews the place of a connected person for ten minutes, so an
     * older one opens nothing. WARNING: the privacy policy shows this number
     */
    public const int MINUTES = 12;

    private const int LOCK_SECONDS = 10;

    private const int LOCK_WAIT_SECONDS = 3;

    /**
     * @return array<string, Entry>
     */
    public static function read(RoomSession $session): array
    {
        $stored = Cache::get(self::key($session));
        $since = self::now() - self::MINUTES * 60;
        $entries = [];
        foreach (is_array($stored) ? $stored : [] as $cuid => $entry) {
            if (! is_array($entry) || ! is_float($entry['seen'] ?? null) || $entry['seen'] < $since) {
                continue;
            }
            $entries[(string) $cuid] = [
                'given' => is_float($entry['given'] ?? null) ? $entry['given'] : null,
                'seen' => $entry['seen'],
                'out' => is_float($entry['out'] ?? null) ? $entry['out'] : null,
                'token' => is_int($entry['token'] ?? null) ? $entry['token'] : null,
            ];
        }

        return $entries;
    }

    /**
     * This account gets a place: before it is signed
     *
     * @param  float  $askedAt  The start of the request
     *
     * @throws LockTimeoutException
     */
    public static function give(RoomSession $session, string $cuid, float $askedAt, ?int $token): void
    {
        self::change($session, static fn (array $entries): array => [
            ...$entries,
            $cuid => ['given' => $askedAt, 'seen' => self::now(), 'out' => $entries[$cuid]['out'] ?? null, 'token' => $token],
        ]);
    }

    /**
     * These accounts are there now
     *
     * @param  list<MediaPerson>  $people
     * @return array<string, Entry>
     *
     * @throws LockTimeoutException
     */
    public static function seen(RoomSession $session, array $people): array
    {
        return self::change($session, static function (array $entries) use ($people): array {
            foreach ($people as $person) {
                $entry = $entries[$person->identity] ?? ['given' => (float) $person->joinedAt->getTimestamp(), 'seen' => 0.0, 'out' => null, 'token' => null];
                $entries[$person->identity] = [...$entry, 'seen' => self::now()];
            }

            return $entries;
        });
    }

    /**
     * A sign-in of this account ended: its places of before are worthless
     *
     * @throws LockTimeoutException
     */
    public static function signedOut(RoomSession $session, string $cuid, float $at): void
    {
        self::change($session, static fn (array $entries): array => [
            ...$entries,
            $cuid => ['given' => $entries[$cuid]['given'] ?? null, 'seen' => self::now(), 'out' => $at, 'token' => $entries[$cuid]['token'] ?? null],
        ]);
    }

    /**
     * The media server took these places away. An account that got a new one since then keeps it
     *
     * @param  array<string, ?float>  $given  What `given` was when the place was taken away, by account
     *
     * @throws LockTimeoutException
     */
    public static function taken(RoomSession $session, array $given): void
    {
        if ($given === []) {
            return;
        }
        self::change($session, static function (array $entries) use ($given): array {
            foreach ($given as $cuid => $before) {
                if (isset($entries[$cuid]) && $entries[$cuid]['given'] === $before) {
                    $entries[$cuid] = [...$entries[$cuid], 'given' => null];
                }
            }

            return $entries;
        });
    }

    /**
     * The media server does not answer: nobody is forgotten until it does
     *
     * @throws LockTimeoutException
     */
    public static function keep(RoomSession $session): void
    {
        self::change($session, static fn (array $entries): array => array_map(static fn (array $entry): array => [...$entry, 'seen' => self::now()], $entries));
    }

    public static function forget(RoomSession $session): void
    {
        Cache::forget(self::key($session));
    }

    /**
     * @param  Closure(array<string, Entry>): array<string, Entry>  $change
     * @return array<string, Entry>
     *
     * @throws LockTimeoutException
     */
    private static function change(RoomSession $session, Closure $change): array
    {
        $key = self::key($session);

        /** @var array<string, Entry> $changed */
        $changed = Cache::lock($key.':lock', self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, static function () use ($session, $change, $key): array {
            $entries = $change(self::read($session));
            if ($entries === []) {
                Cache::forget($key);
            } else {
                Cache::put($key, $entries, self::MINUTES * 60);
            }

            return $entries;
        });

        return $changed;
    }

    private static function key(RoomSession $session): string
    {
        return 'rooms:note:'.$session->cuid;
    }

    private static function now(): float
    {
        return now()->getPreciseTimestamp(6) / 1_000_000;
    }
}
