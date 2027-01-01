<?php

namespace App\Support\Rooms;

use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiRecordingEnd;
use App\Enums\KnowiiRoomEndReason;
use App\Events\Events\RoomEnded;
use App\Exceptions\BusinessException;
use App\Exceptions\MediaServerException;
use App\Jobs\EndRooms;
use App\Models\Event;
use App\Models\RoomSession;
use App\Models\User;
use App\Support\Features;
use App\Support\Films\FilmMaking;
use App\Support\PlanGate;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The sessions of the live rooms (#1931, ADR 0092): the rows of `room_sessions`, which follow what the media server says. Every
 * write is conditional (the session is open, and its room is still the one that was read), so two runs at the same moment give the
 * result of one.
 *
 * Nothing here waits for the media server while somebody saves or deletes: the rows change in the transaction, and the room ends in
 * a job after the commit.
 */
final class RoomSessions
{
    /**
     * The room opens this long before the start of the event, and until this long after its end
     */
    public const int OPENS_MINUTES_BEFORE = 60;

    public const int CLOSES_HOURS_AFTER = 2;

    /**
     * How long an empty session stays open, and one without a person who can run it
     */
    public const int EMPTY_MINUTES = 5;

    public const int WITHOUT_HOST_MINUTES = 10;

    public const string OUTSIDE_THE_TIME_MESSAGE = 'The room opens from 60 minutes before the start until 2 hours after the end of the event.';

    private const string ALONE_KEY = 'rooms:left-alone:';

    /**
     * Whether the event takes place in a live room of this instance: the field of the event, and never without the feature
     */
    public static function isInRoom(Event $event): bool
    {
        return $event->has_room && Features::exists(KnowiiFeature::Rooms);
    }

    public static function openOf(Event $event): ?RoomSession
    {
        return RoomSession::query()->open()->where('event_id', $event->id)->first();
    }

    /**
     * The last session of the event that ended, or null when there was none
     */
    public static function lastEndedOf(Event $event): ?RoomSession
    {
        return RoomSession::query()->where('event_id', $event->id)->whereNotNull('ended_at')->orderByDesc('ended_at')->orderByDesc('id')->first();
    }

    /**
     * What the live room says about "Happening now" to this member of the community. True: the room is open, for a person who may know it
     * (design 4). False: a session ended after the start, and nothing more is planned. Null: the planned time says it. An open room
     * changes nothing for a member who may not join it
     */
    public static function happening(User $reader, Event $event): ?bool
    {
        if ($event->state !== KnowiiEventState::Published || ! self::isInRoom($event)) {
            return null;
        }
        $sessions = $event->roomSessions;
        if ($sessions->contains(static fn (RoomSession $session): bool => $session->ended_at === null) && Gate::forUser($reader)->any(['joinRoom', 'runRoom'], $event)) {
            return true;
        }

        return $sessions->contains(static fn (RoomSession $session): bool => $session->ended_at !== null && $session->ended_at >= $event->starts_at) ? false : null;
    }

    /**
     * The sessions of the events of a list, and what was recorded of them (Event::isWithoutRecording), with one query for each
     *
     * @param  Collection<int, Event>  $events
     */
    public static function preload(Collection $events): void
    {
        $events->filter(self::isInRoom(...))->loadMissing(['roomSessions', ...Recordings::exist() ? ['recordingsWithSomething'] : []]);
    }

    /**
     * The name of a room on the media server: nobody guesses it, and it says nothing
     */
    public static function newName(): string
    {
        return Str::lower(Str::random(32));
    }

    /**
     * Open the room of an event: one session, also when two people do it at the same moment
     *
     * @return array{RoomSession, bool} The session, and whether it is new
     *
     * @throws BusinessException|AuthorizationException|ModelNotFoundException<Event>
     * @throws MediaServerException|LockTimeoutException
     */
    public static function open(User $user, Event $event): array
    {
        [$session, $isNew] = DB::transaction(static function () use ($user, $event): array {
            // The community first, as its deletion and the end of its plan do
            $gate = PlanGate::lockForPlan($event->community);
            // A cancel, another address and a second "Open" wait for this lock, or come before it
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->first() ?? throw (new ModelNotFoundException)->setModel(Event::class, [$event->cuid]);
            RoomRights::assertRuns(User::query()->whereKey($user->id)->firstOrFail(), $locked);
            $open = self::openOf($locked);
            if ($open !== null) {
                return [$open, false];
            }
            // No plan opens this room any more
            if (self::isTooLate($locked)) {
                throw new BusinessException(self::OUTSIDE_THE_TIME_MESSAGE);
            }
            // A new session only: the one that is open goes on without a question (#1910)
            $gate->opening($user, $locked->isPast());
            if (now()->lt(self::opensAt($locked))) {
                throw new BusinessException(self::OUTSIDE_THE_TIME_MESSAGE);
            }

            // The row of the session holds this one: taken now, because after the next lock we wait for rows of sessions only
            User::query()->whereKey($user->id)->lock('for key share')->first(['id']);
            // Another opening and a booking wait for this lock, or come before it (#1932)
            RoomSlots::lock();
            // Read once: every question below is about the same sessions
            $sessions = RoomSlots::openSessions();
            foreach ($sessions as $other) {
                // A late session of another event had to close for this slot: nobody waits for the next minute
                if (self::endIfOver($other, $sessions)) {
                    $sessions = $sessions->except([$other->id]);
                }
            }
            RoomSlots::assertOpens($user, $locked, $sessions);

            return [$locked->roomSessions()->create([
                'community_id' => $locked->community_id,
                'room_name' => self::newName(),
                'opened_by_id' => $user->id,
                'opened_at' => now(),
                // Nobody is there yet
                'empty_since' => now(),
                'without_host_since' => now(),
            ]), true];
        });
        if (! $isNew) {
            return [self::withRoom($session), false];
        }
        // The live room comes first (#1939)
        FilmMaking::holdBackNow();

        try {
            app(MediaServer::class)->makeRoom($session->room_name, RoomsSettings::MEDIA_ROOM_PLACES);
        } catch (MediaServerException $exception) {
            // Without a room there is no session. Unless somebody else made it meanwhile, under another name
            RoomSession::query()->open()->whereKey($session->id)->where('room_name', $session->room_name)->delete();
            throw $exception;
        }
        Log::info('Room session opened', ['event' => $event->cuid, 'session' => $session->cuid]);

        return [$session, true];
    }

    /**
     * From when on the room of this event opens
     */
    public static function opensAt(Event $event): CarbonInterface
    {
        return $event->starts_at->copy()->subMinutes(self::OPENS_MINUTES_BEFORE);
    }

    /**
     * Whether the room of this event does not open any more
     */
    public static function isTooLate(Event $event): bool
    {
        return now()->gt($event->ends_at->copy()->addHours(self::CLOSES_HOURS_AFTER));
    }

    /**
     * The session with a room on the media server. A room that is gone (the media server started again, or closed it when everybody
     * had left) is made again
     *
     * @param  list<string>|null  $names  The rooms of the media server, when the caller has them
     *
     * @throws MediaServerException|LockTimeoutException
     */
    public static function withRoom(RoomSession $session, ?array $names = null): RoomSession
    {
        $names ??= array_column(app(MediaServer::class)->rooms(), 'name');

        return in_array($session->room_name, $names, true) ? $session : self::renew($session);
    }

    /**
     * Make the room of a session again, always under a new name: the media server forgets with the room which places are worthless,
     * so an old name could open for a person who was taken out. The people come back with a new place
     *
     * @param  bool  $endsOld  The old room is still there
     *
     * @throws MediaServerException|LockTimeoutException
     */
    public static function renew(RoomSession $session, bool $endsOld = false): RoomSession
    {
        // First the recorder, by both ways: it never stays behind in a room that nobody looks at (#1939)
        Recordings::stop($session, KnowiiRecordingEnd::Connection);
        $given = array_map(static fn (array $entry): ?float => $entry['given'], RoomNote::read($session));
        $name = self::newName();
        $isMine = RoomSession::query()->open()->whereKey($session->id)->where('room_name', $session->room_name)->update(['room_name' => $name]) === 1;
        if ($isMine) {
            // No place of before opens the new room
            RoomNote::taken($session, $given);
            if ($endsOld) {
                EndRooms::dispatch([$session->room_name]);
            }
            Log::info('The room of a session was made again', ['session' => $session->cuid]);
        }

        // Another run was faster: its room is the one
        $now = RoomSession::query()->whereKey($session->id)->first();
        if ($now !== null && $now->ended_at === null) {
            app(MediaServer::class)->makeRoom($now->room_name, RoomsSettings::MEDIA_ROOM_PLACES);
        }

        return $now ?? $session;
    }

    /**
     * End the session when it is over whatever the media server says: the feature is off, the event has no room any more, the rooms
     * are booked for another event, or it lasted as long as it can
     *
     * @param  Collection<int, RoomSession>|null  $open  The open sessions of now, when the caller has them (RoomSlots::openSessions)
     */
    public static function endIfOver(RoomSession $session, ?Collection $open = null): bool
    {
        $event = Event::query()->whereKey($session->event_id)->first();
        $reason = match (true) {
            ! Features::exists(KnowiiFeature::Rooms) => KnowiiRoomEndReason::Off,
            $event === null || ! $event->has_room || $event->state !== KnowiiEventState::Published => KnowiiRoomEndReason::Event,
            default => null,
        };
        if ($reason === null) {
            $closing = RoomSlots::closing($session, $event, $open);
            $reason = $closing->isNow() ? $closing->reason : null;
        }
        if ($reason !== null) {
            self::end($session, $reason);
        }

        return $reason !== null;
    }

    /**
     * Look at an open session: take out who may not be there, and end it when nobody is there, or nobody who can run it, for too
     * long. The rows follow the answer of the media server, so a second run, or a late one, changes nothing more
     *
     * @param  list<string>|null  $names  The rooms of the media server, when the caller has them
     * @param  bool  $looksAgain  One more look comes when somebody was taken out
     *
     * @throws MediaServerException|LockTimeoutException
     */
    public static function settle(RoomSession $session, ?array $names = null, bool $looksAgain = true): void
    {
        if (self::endIfOver($session)) {
            return;
        }
        $people = RoomPlaces::check($session, $looksAgain);
        $event = Event::query()->whereKey($session->event_id)->first();
        // Only what this run read: another one can have ended the session, or made its room again
        $row = RoomSession::query()->open()->whereKey($session->id)->where('room_name', $session->room_name);
        if ($event === null || ! $row->clone()->exists()) {
            return;
        }

        $emptySince = $people === [] ? $session->empty_since ?? now() : null;
        $withoutHostSince = RoomPlaces::holdSomebodyWhoRuns(array_column($people, 'identity'), $event) ? null : $session->without_host_since ?? now();
        $wasThere = $session->empty_since === null;
        $session->empty_since = $emptySince;
        $session->without_host_since = $withoutHostSince;
        if ($session->isDirty()) {
            $row->update($session->getDirty());
            $session->syncOriginal();
        }
        Recordings::settle($session, $people, $withoutHostSince);

        if ($emptySince?->lte(now()->subMinutes(self::EMPTY_MINUTES)) === true) {
            self::end($session, KnowiiRoomEndReason::Empty);
        } elseif ($withoutHostSince?->lte(now()->subMinutes(self::WITHOUT_HOST_MINUTES)) === true) {
            self::end($session, KnowiiRoomEndReason::NoHost);
        } elseif ($wasThere && $people === []) {
            // Everybody is gone at once: the media server can have started again. They find a room when they come back
            self::withRoom($session, $names);
        }
    }

    /**
     * The media server refuses for good to end this room: one line for the operator, and no new try for a day
     */
    public static function leaveAlone(string $room): void
    {
        if (Cache::add(self::ALONE_KEY.$room, true, now()->addDay())) {
            Log::error('The media server refuses to end a room that has no open session. It is left alone for a day.');
        }
    }

    public static function isLeftAlone(string $room): bool
    {
        return Cache::has(self::ALONE_KEY.$room);
    }

    /**
     * End a session: nobody gets a place any more, and its room ends for everybody
     */
    public static function end(RoomSession $session, KnowiiRoomEndReason $reason): void
    {
        DB::transaction(static function () use ($session, $reason): void {
            if (RoomSession::query()->open()->whereKey($session->id)->update(['ended_at' => now(), 'end_reason' => $reason]) === 0) {
                return;
            }
            $session->removals()->delete();
            Recordings::endWith($session);
            // The room can have another name than the one that this run read
            self::endLater([RoomSession::query()->whereKey($session->id)->firstOrFail()]);
            // The pages of the people who are not in the room hear it too, after the commit
            event(RoomEnded::of($session->loadMissing('event.community')->event));
            Log::info('Room session ended', ['session' => $session->cuid, 'reason' => $reason->value]);
        });
    }

    /**
     * End the open session of an event, for the action that takes the room of the event away: it holds the lock of the event
     */
    public static function endOf(Event $event, KnowiiRoomEndReason $reason): void
    {
        $session = self::openOf($event);
        if ($session !== null) {
            self::end($session, $reason);
        }
    }

    /**
     * These events are deleted now: their sessions go with them, and their rooms end after the commit. Called in the transaction,
     * before the delete
     *
     * @param  Builder<Event>  $events
     */
    public static function endWith(Builder $events): void
    {
        RecordingParts::deleteWith($events->clone());
        if (Features::isConfigured(KnowiiFeature::Rooms)) {
            self::endLater(RoomSession::query()->open()->whereIn('event_id', $events->clone()->select('id'))->get()->all());
        }
    }

    /**
     * After the commit: the rooms end, and nothing says any more who was there
     *
     * @param  array<RoomSession>  $sessions
     */
    private static function endLater(array $sessions): void
    {
        if ($sessions !== []) {
            DB::afterCommit(static function () use ($sessions): void {
                foreach ($sessions as $session) {
                    RoomAnswers::forget($session, array_map(strval(...), array_keys(RoomNote::read($session))));
                    RoomNote::forget($session);
                    RoomSources::forgetAll($session);
                    RoomHands::forgetAll($session);
                }
            });
            // Read now: the rows of the recordings can go with their event
            $recordings = Recordings::roomsOf(array_values(array_map(static fn (RoomSession $session): int => $session->id, $sessions)));
            EndRooms::dispatch(array_values(array_map(static fn (RoomSession $session): string => $session->room_name, $sessions)), $recordings);
        }
    }
}
