<?php

namespace App\Support\Rooms;

use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiMediaSource;
use App\Exceptions\MediaServerException;
use App\Exceptions\RoomRefusedException;
use App\Models\Event;
use App\Models\RoomSession;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;

/**
 * The cameras of a live room (#1933): at most ROOMS_MAX_CAMERAS in one session. A place gives no camera. A person asks for the right
 * when they turn theirs on, and our server tells the media server.
 *
 * No number is stored: the people who are there now are counted, each time and under one lock for the session. A camera counts
 *
 * - while it sends, and
 * - for SECONDS_TO_START after the right was given: a note in the cache, because the picture comes some moments later.
 *
 * So a camera that goes off, a person who leaves and a connection that ends are free for somebody else, also when the media server
 * did not answer in between. A right that nobody uses is taken back when somebody else needs it, so there are never more rights than
 * cameras. The media server renews the place of a connected person with the rights of that moment, so somebody can come back with a
 * camera that another person got meanwhile: trim() sees it when they come in.
 */
final class RoomCameras
{
    /**
     * How long a right counts before the camera sends. The first picture comes within some seconds, also on a slow phone
     */
    public const int SECONDS_TO_START = 30;

    /**
     * Longer than the calls of one change take at most
     */
    private const int LOCK_SECONDS = 15;

    private const int LOCK_WAIT_SECONDS = 3;

    /**
     * Give this person the right to send a camera, or take it back
     *
     * @throws ModelNotFoundException<Event> The person may not join, or is not in the room
     * @throws RoomRefusedException The most cameras are on
     * @throws MediaServerException|LockTimeoutException
     */
    public static function turn(User $user, Event $event, bool $isOn): void
    {
        $session = RoomSessions::openOf($event);
        if ($session === null) {
            // Nothing to turn off
            throw_if($isOn, RoomRights::notFound($event));

            return;
        }
        Cache::lock(self::key($session).':lock', self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, static function () use ($session, $user, $event, $isOn): void {
            $given = self::given($session);
            if (! $isOn) {
                // First the note: the right counts no longer, whatever the media server answers
                self::keep($session, array_diff_key($given, [$user->cuid => true]));
                self::allow($session, $user->cuid, false);

                return;
            }

            self::makeRoom($session, $user, $event, $given);
            self::keep($session, [...$given, $user->cuid => now()->getTimestamp()]);
            if (! self::allow($session, $user->cuid, true)) {
                // They left meanwhile
                throw RoomRights::notFound($event);
            }
        });
    }

    /**
     * This person left: a right of some seconds ago counts no longer, also when they come back at once
     */
    public static function left(RoomSession $session, string $cuid): void
    {
        if (! isset(self::given($session)[$cuid])) {
            return;
        }
        try {
            Cache::lock(self::key($session).':lock', self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, static fn () => self::keep($session, array_diff_key(self::given($session), [$cuid => true])));
        } catch (LockTimeoutException) {
            // They are out already, and the note ends by itself after SECONDS_TO_START
        }
    }

    /**
     * More people can send a camera than the most: the ones who do not send one lose the right first, then the ones who came last.
     * Called when somebody comes or goes, and each minute
     *
     * @param  list<MediaPerson>  $people  Who is there, as the caller just read it
     *
     * @throws MediaServerException|LockTimeoutException
     */
    public static function trim(RoomSession $session, array $people): void
    {
        if (count(self::withRight($people)) <= RoomsSettings::maxCameras()) {
            return;
        }
        Cache::lock(self::key($session).':lock', self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, static function () use ($session): void {
            $given = self::given($session);
            $people = self::withRight(app(MediaServer::class)->people($session->room_name));
            usort($people, static fn (MediaPerson $a, MediaPerson $b): int => [self::isOn($b, $given), $a->joinedAt] <=> [self::isOn($a, $given), $b->joinedAt]);
            foreach (array_slice($people, RoomsSettings::maxCameras()) as $person) {
                unset($given[$person->identity]);
                self::keep($session, $given);
                self::allow($session, $person->identity, false);
            }
        });
    }

    /**
     * @param  list<MediaPerson>  $people
     * @return list<MediaPerson>
     */
    private static function withRight(array $people): array
    {
        return array_values(array_filter($people, static fn (MediaPerson $person): bool => $person->maySend(KnowiiMediaSource::Camera)));
    }

    /**
     * Whether this camera counts: it sends, or it got the right some seconds ago
     *
     * @param  array<string, int>  $given
     */
    private static function isOn(MediaPerson $person, array $given): bool
    {
        return isset($given[$person->identity]) || $person->track(KnowiiMediaSource::Camera)?->isMuted === false;
    }

    /**
     * One camera is free for this person after it, or it throws
     *
     * @param  array<string, int>  $given
     *
     * @throws ModelNotFoundException<Event>|RoomRefusedException|MediaServerException
     */
    private static function makeRoom(RoomSession $session, User $user, Event $event, array $given): void
    {
        $people = app(MediaServer::class)->people($session->room_name);
        if (! in_array($user->cuid, MediaPerson::counted($people), true)) {
            throw RoomRights::notFound($event);
        }

        $on = 0;
        $unused = [];
        foreach ($people as $person) {
            if ($person->identity === $user->cuid) {
                continue;
            }
            if (self::isOn($person, $given)) {
                $on++;
            } elseif ($person->maySend(KnowiiMediaSource::Camera)) {
                $unused[] = $person->identity;
            }
        }
        $most = RoomsSettings::maxCameras();
        if ($on >= $most) {
            throw new RoomRefusedException(self::words($most));
        }
        foreach (array_slice($unused, 0, max(0, $on + count($unused) + 1 - $most)) as $identity) {
            self::allow($session, $identity, false);
        }
    }

    /**
     * @return bool False: the person is not there
     *
     * @throws MediaServerException
     */
    private static function allow(RoomSession $session, string $identity, bool $hasCamera): bool
    {
        return app(MediaServer::class)->allow(new MediaPlace($session->room_name, $identity, [
            ...RoomPlaces::SOURCES,
            ...($hasCamera ? [KnowiiMediaSource::Camera] : []),
        ]));
    }

    /**
     * Who got the right in the last seconds, and when
     *
     * @return array<string, int>
     */
    private static function given(RoomSession $session): array
    {
        $stored = Cache::get(self::key($session));
        $since = now()->getTimestamp() - self::SECONDS_TO_START;
        $given = [];
        foreach (is_array($stored) ? $stored : [] as $cuid => $at) {
            if (is_int($at) && $at > $since) {
                $given[(string) $cuid] = $at;
            }
        }

        return $given;
    }

    /**
     * @param  array<string, int>  $given
     */
    private static function keep(RoomSession $session, array $given): void
    {
        if ($given === []) {
            Cache::forget(self::key($session));
        } else {
            Cache::put(self::key($session), $given, self::SECONDS_TO_START);
        }
    }

    private static function key(RoomSession $session): string
    {
        return 'rooms:cameras:'.$session->cuid;
    }

    private static function words(int $most): string
    {
        return ($most === 1 ? '1 camera is on' : "{$most} cameras are on").', and that is the most. You can still speak and see the others.';
    }
}
