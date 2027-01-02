<?php

namespace App\Support\Rooms;

use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiRecordingEnd;
use App\Exceptions\MediaServerException;
use App\Jobs\EndRooms;
use App\Models\RoomGroup;
use App\Models\RoomSession;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Random\Randomizer;

/**
 * The rooms of a live session, and who is in them (ADR 0106): its own room, and the one of each small group. Every rule of a session asks
 * here, so a person in a small group is in the session. Without a round there is one room, and one call for it.
 */
final class SessionRooms
{
    /** How long the room of a group stays after the end of its round: the pages are on their way back */
    public const int STAY_SECONDS = 15;

    /** `rooms:settle` has ended the room of a group by then, also when the job did not */
    private const int GONE_AFTER_SECONDS = self::STAY_SECONDS + 60;

    /** The name that the room of a small group has after this one */
    private const string NEXT_KEY = 'rooms:next:';

    /**
     * @param  bool  $alsoGone  The groups of every round of the session, also those whose room is gone
     * @return list<SessionRoom> The one of the session first
     */
    public static function of(RoomSession $session, bool $alsoGone = false): array
    {
        $groups = ($alsoGone ? RoomGroup::query() : self::groups())->whereRelation('round', 'room_session_id', $session->id)->with('people:id,cuid')->orderBy('id')->get();

        return [new SessionRoom($session), ...array_values($groups->map(static fn (RoomGroup $group): SessionRoom => new SessionRoom($session, $group))->all())];
    }

    /**
     * @param  list<SessionRoom>  $rooms
     * @return list<MediaPerson> Each connection of now, with its room. A person who changes the room has two for a moment
     */
    public static function connections(array $rooms): array
    {
        return array_merge(...array_map(static fn (SessionRoom $room): array => array_map(
            static fn (MediaPerson $person): MediaPerson => $person->in($room->name()), app(MediaServer::class)->people($room->name()),
        ), $rooms));
    }

    /** @return list<MediaPerson> Who is in the session, each person one time. In no order, as the media server gives them: it does not tell the room */
    public static function people(RoomSession $session): array
    {
        $people = self::connections($rooms = self::of($session));

        return count($rooms) === 1 ? $people : new Randomizer()->shuffleArray(self::once($people));
    }

    /**
     * @param  list<MediaPerson>  $connections
     * @return list<MediaPerson> Each person one time, where they came in last
     */
    public static function once(array $connections): array
    {
        usort($connections, static fn (MediaPerson $a, MediaPerson $b): int => $a->joinedAt <=> $b->joinedAt);

        return array_values(array_column($connections, null, 'identity'));
    }

    /** The room in which this person is. Without small groups there is one, and nobody is asked */
    public static function roomOf(RoomSession $session, string $cuid): SessionRoom
    {
        $rooms = self::of($session);
        $name = count($rooms) === 1 ? null : array_find(self::once(self::connections($rooms)), static fn (MediaPerson $person): bool => $person->identity === $cuid)?->room;

        return array_find($rooms, static fn (SessionRoom $room): bool => $room->name() === $name) ?? $rooms[0];
    }

    /**
     * This room, there on the media server. One that is gone is made again: many people can ask for it at once, and they get the same one
     *
     * @param  list<string>|null  $names  The rooms of the media server, when the caller has them
     *
     * @throws MediaServerException|LockTimeoutException
     */
    public static function withRoom(SessionRoom $room, ?array $names = null): SessionRoom
    {
        $isThere = static fn (SessionRoom $one, ?array $names = null): bool => in_array($one->name(), $names ?? array_column(app(MediaServer::class)->rooms(), 'name'), true);

        return $isThere($room, $names) ? $room : self::again($room, $isThere, false);
    }

    /**
     * Make a room of a session again, always under a new name: the media server forgets with the room which places are worthless, so an old
     * name could open for a person who was taken out. The people come back with a new place
     *
     * @param  bool  $endsOld  The old room is still there
     *
     * @throws MediaServerException|LockTimeoutException
     */
    public static function renew(SessionRoom $room, bool $endsOld = false): SessionRoom
    {
        // Another run was faster: its room is the one
        return self::again($room, static fn (SessionRoom $now): bool => $now->name() !== $room->name(), $endsOld);
    }

    /** @param  Closure(SessionRoom): bool  $isGood  Whether the room of now needs no new one */
    private static function again(SessionRoom $room, Closure $isGood, bool $endsOld): SessionRoom
    {
        $now = $room;
        Cache::lock("rooms:renew:{$room->key()}", 15)->block(5, static function () use ($room, $isGood, $endsOld, &$now): void {
            $now = self::ofNow($room);
            $now = $isGood($now) ? $now : self::makeAgain($now, $endsOld);
        });

        return $now;
    }

    private static function makeAgain(SessionRoom $room, bool $endsOld): SessionRoom
    {
        if ($room->group === null) {
            // First the recorder, by both ways: it never stays behind in a room that nobody looks at (#1939)
            Recordings::stop($room->session, KnowiiRecordingEnd::Connection);
        }
        $row = $room->group === null ? RoomSession::query()->open()->whereKey($room->session->id) : RoomGroup::query()->whereKey($room->group->id);
        $name = RoomSessions::newName();
        if ($room->group !== null) {
            // First of all: after a restart of the media server everybody comes back in one moment, with the name of before in the note
            Cache::put(self::NEXT_KEY.$room->name(), $name, RoomNote::MINUTES * 60);
        }
        $isMine = $row->where('room_name', $room->name())->update(['room_name' => $name]) === 1;
        $now = self::ofNow($room);
        if (! $isMine) {
            return $now;
        }
        // No place of before opens the new room
        $room->group === null ? RoomNote::roomEnded($room->session, $room->name()) : RoomNote::roomRenamed($room->session, $room->name(), $now->name());
        if ($endsOld) {
            EndRooms::dispatch([$room->name()]);
        }
        app(MediaServer::class)->makeRoom($now->name(), RoomsSettings::MEDIA_ROOM_PLACES);
        Log::info($room->group === null ? 'The room of a session was made again' : 'The room of a small group was made again', ['session' => $room->session->cuid]);

        return $now;
    }

    /** The same room, as the rows have it now. One whose session or round is over stays as it was */
    private static function ofNow(SessionRoom $room): SessionRoom
    {
        $group = $room->group === null ? null : RoomGroup::query()->whereKey($room->group->id)->first() ?? $room->group;

        return new SessionRoom(RoomSession::query()->open()->whereKey($room->session->id)->first() ?? $room->session, $group);
    }

    /** The open session that has this room */
    public static function sessionWith(string $name): ?RoomSession
    {
        return RoomSession::query()->open()->where(static fn (Builder $query): Builder => $query->where('room_name', $name)
            ->orWhereIn('id', RoomGroup::query()->where('room_name', $name)->join('room_rounds', 'room_rounds.id', '=', 'room_groups.room_round_id')->select('room_rounds.room_session_id')))->first();
    }

    /** @return list<string> This name, and each one that the room got after it */
    public static function namesOf(string $name): array
    {
        $names = [];
        while (is_string($name) && ! in_array($name, $names, true)) {
            $names[] = $name;
            $name = Cache::get(self::NEXT_KEY.$name);
        }

        return $names;
    }

    /** @return list<string> Each room with a reason to be there: of the open sessions, and of their groups until some seconds after the end */
    public static function names(): array
    {
        $rooms = [...RoomSession::query()->open()->get(['id', 'room_name']), ...self::groups(self::STAY_SECONDS)->get(['id', 'room_name'])];

        return array_map(static fn (RoomSession|RoomGroup $room): string => $room->room_name, $rooms);
    }

    /** @return Builder<RoomGroup> */
    private static function groups(int $afterTheEnd = self::GONE_AFTER_SECONDS): Builder
    {
        return RoomGroup::query()->whereHas('round', static fn (Builder $round): Builder => $round->where(static fn (Builder $query): Builder => $query
            ->whereNull('closed_at')->orWhere('closed_at', '>', now()->subSeconds($afterTheEnd))));
    }
}
