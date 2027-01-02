<?php

namespace App\Support\Rooms;

use App\Exceptions\RoomElsewhereException;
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
 * - `given`: the start of the request that got the last place, or the moment when the person was first seen there. The place counts
 *   as a person for MediaPlace::OPENS_SECONDS after it. Null: no place of now, because it was taken away or the account never had
 *   one;
 * - `seen`: the last moment that the person was there or got a place. The entry goes some minutes after it;
 * - `out`: when a sign-in of the account ended. A place of before is worthless;
 * - `tokens`: the ids of the API tokens that asked for a place since the last removal. Each place ends with its own token;
 * - `device`: the word of the device that got the last place, "" when it gave none. It stays when the place ends, so that a device of
 *   before does not come back by itself. Null: not known;
 * - `rooms`: every room of the session that a place of this account can still open, or that they are in, with the word of the device. The
 *   last place is for the last one. A removal takes the person out of each of them (ADR 0106).
 *
 * @phpstan-type Entry array{given: ?float, seen: float, out: ?float, tokens: list<int>, device: ?string, rooms: array<string, ?string>}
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
                'tokens' => array_values(array_filter(is_array($entry['tokens'] ?? null) ? $entry['tokens'] : [], is_int(...))),
                'device' => is_string($entry['device'] ?? null) ? $entry['device'] : null,
                'rooms' => array_filter(is_array($entry['rooms'] ?? null) ? $entry['rooms'] : [], static fn ($device, $room): bool => is_string($room) && ($device === null || is_string($device)), ARRAY_FILTER_USE_BOTH),
            ];
        }

        return $entries;
    }

    /**
     * This account gets a place: before it is signed
     *
     * @param  float  $askedAt  The start of the request
     * @param  Closure(string...): void  $assertFree  Gets the accounts that hold a place that opens the room now, and throws
     *                                                when none is left. Asked under the lock, so two people never get one place
     * @param  string  $room  The room that the place opens
     * @param  string  $device  The word of the device that asks. "" when it gives none
     * @param  bool  $isAgain  It comes back by itself, so it never takes the place of another device
     * @return bool False: a place of before the end of a sign-in still waits to be taken away. A new one now would hide it
     *
     * @throws RoomElsewhereException Another device of the person got a place since
     * @throws LockTimeoutException
     */
    public static function give(RoomSession $session, string $cuid, float $askedAt, ?int $token, Closure $assertFree, string $room, string $device = '', bool $isAgain = false): bool
    {
        $isGiven = true;
        $isElsewhere = false;
        self::change($session, static function (array $entries) use ($cuid, $askedAt, $token, $assertFree, $room, $device, $isAgain, &$isGiven, &$isElsewhere): array {
            $isElsewhere = $isAgain && self::isOfAnother($entries[$cuid] ?? null, $device);
            if ($isElsewhere) {
                return $entries;
            }
            $since = self::now() - MediaPlace::OPENS_SECONDS;
            $holders = array_filter($entries, static fn (array $entry): bool => $entry['given'] !== null && $entry['given'] > $since && ($entry['out'] === null || $entry['given'] > $entry['out']));
            $assertFree(...array_map(strval(...), array_keys($holders)));

            $before = $entries[$cuid] ?? ['given' => null, 'seen' => 0.0, 'out' => null, 'tokens' => [], 'device' => null, 'rooms' => []];
            if ($before['given'] !== null && $before['out'] !== null && $before['given'] <= $before['out']) {
                $isGiven = false;

                return $entries;
            }
            $tokens = array_values(array_unique([...$before['tokens'], ...($token === null ? [] : [$token])]));

            return [...$entries, $cuid => ['given' => $askedAt, 'seen' => self::now(), 'out' => $before['out'], 'tokens' => $tokens, 'device' => $device, 'rooms' => [...array_diff_key($before['rooms'], [$room => true]), $room => $device]]];
        });
        throw_if($isElsewhere, RoomElsewhereException::make());

        return $isGiven;
    }

    /**
     * The last place of this account was never used: nobody knows any more which device the person is on
     *
     * @throws LockTimeoutException
     */
    public static function unused(RoomSession $session, string $cuid, float $given): void
    {
        self::change($session, static function (array $entries) use ($cuid, $given): array {
            if (isset($entries[$cuid]) && $entries[$cuid]['given'] === $given) {
                $entries[$cuid] = [...$entries[$cuid], 'device' => null];
            }

            return $entries;
        });
    }

    /**
     * Whether the last place of this account went to another device than this one
     */
    public static function wentElsewhere(RoomSession $session, string $cuid, string $device): bool
    {
        return self::isOfAnother(self::read($session)[$cuid] ?? null, $device);
    }

    /**
     * @param  Entry|null  $entry
     */
    private static function isOfAnother(?array $entry, string $device): bool
    {
        return $entry !== null && $entry['device'] !== null && $entry['device'] !== $device;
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
                $entry = $entries[$person->identity] ?? ['given' => (float) $person->joinedAt->getTimestamp(), 'seen' => 0.0, 'out' => null, 'tokens' => [], 'device' => null, 'rooms' => []];
                // A cache that was emptied: the room in front, because the last place can be for another one
                $rooms = array_key_exists($person->room, $entry['rooms']) ? $entry['rooms'] : [$person->room => null, ...$entry['rooms']];
                $entries[$person->identity] = [...$entry, 'seen' => self::now(), 'rooms' => $rooms];
            }

            return $entries;
        });
    }

    /**
     * A sign-in of this account ended: its places of before are worthless. This is written also when the lock stays busy (a process
     * that stopped can hold it): nothing else says later that the sign-in ended
     */
    public static function signedOut(RoomSession $session, string $cuid, float $at): void
    {
        self::change($session, static fn (array $entries): array => [
            ...$entries,
            $cuid => [
                'given' => $entries[$cuid]['given'] ?? null,
                'seen' => self::now(),
                'out' => $at,
                'tokens' => $entries[$cuid]['tokens'] ?? [],
                'device' => $entries[$cuid]['device'] ?? null,
                'rooms' => $entries[$cuid]['rooms'] ?? [],
            ],
        ], isWrittenAnyway: true);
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
                    $entries[$cuid] = [...$entries[$cuid], 'given' => null, 'tokens' => [], 'rooms' => []];
                }
            }

            return $entries;
        });
    }

    /**
     * Nobody can open this room any more, or this account cannot. Who took their last place for it, or has no other room, holds none. A place
     * for another room, from before, can still open that one: it ends with its token all the same
     */
    public static function roomEnded(RoomSession $session, string $room, ?string $account = null): void
    {
        self::change($session, static function (array $entries) use ($room, $account): array {
            foreach ($entries as $cuid => $entry) {
                if ($account === null || $account === $cuid) {
                    $others = array_diff_key($entry['rooms'], [$room => true]);
                    $rooms = $account === null && array_key_last($entry['rooms']) === $room ? [] : $others;
                    $entries[$cuid] = $rooms === [] ? [...$entry, 'given' => null, 'tokens' => $others === [] ? [] : $entry['tokens'], 'rooms' => []] : [...$entry, 'device' => end($rooms) ?? $entry['device'], 'rooms' => $rooms];
                }
            }

            return $entries;
        });
    }

    /** The room of a small group was made again: everybody who was there comes back to it */
    public static function roomRenamed(RoomSession $session, string $before, string $room): void
    {
        $name = static fn (string $one): string => $one === $before ? $room : $one;
        self::change($session, static fn (array $entries): array => array_map(static fn (array $entry): array => [...$entry, 'rooms' => array_combine(array_map($name, array_keys($entry['rooms'])), $entry['rooms'])], $entries));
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
    private static function change(RoomSession $session, Closure $change, bool $isWrittenAnyway = false): array
    {
        try {
            /** @var array<string, Entry> $changed */
            $changed = Cache::lock(self::key($session).':lock', self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, static fn (): array => self::write($session, $change));

            return $changed;
        } catch (LockTimeoutException $exception) {
            return $isWrittenAnyway ? self::write($session, $change) : throw $exception;
        }
    }

    /**
     * @param  Closure(array<string, Entry>): array<string, Entry>  $change
     * @return array<string, Entry>
     */
    private static function write(RoomSession $session, Closure $change): array
    {
        $entries = $change(self::read($session));
        if ($entries === []) {
            self::forget($session);
        } else {
            Cache::put(self::key($session), $entries, self::MINUTES * 60);
        }

        return $entries;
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
