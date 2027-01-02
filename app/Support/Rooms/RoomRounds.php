<?php

namespace App\Support\Rooms;

use App\Constants;
use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiRecordingEnd;
use App\Events\Events\RoomGroupsChanged;
use App\Exceptions\BusinessException;
use App\Exceptions\MediaServerException;
use App\Exceptions\RoomChangedException;
use App\Exceptions\RoomRefusedException;
use App\Jobs\CheckRoomPlaces;
use App\Jobs\EndRooms;
use App\Models\Event;
use App\Models\RoomGroup;
use App\Models\RoomRound;
use App\Models\RoomSession;
use App\Models\User;
use App\Support\RightOfNow;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Visus\Cuid2\Cuid2;

/**
 * The rounds of small groups in a live session (#2048, ADR 0106): the one owner of `room_rounds`, `room_groups` and `room_group_people`. Every
 * write takes the community, the event and the row of the session, in this order: two hosts who open at the same moment get one round, and a
 * close is final. A round is over at its end, whatever our server or a page does: nobody gets a place in a group from then on, and the job or
 * `rooms:settle` writes it down and ends the rooms. Who is not in the session learns nothing: a refusal says the same with and without a round.
 */
final class RoomRounds
{
    public const string FEW_PEOPLE_MESSAGE = 'Small groups need '.Constants::ROOM_GROUPS['min_people'].' people.';

    public const string JOIN_FIRST_MESSAGE = 'Join the session first. The people who are in it and run it open small groups.';

    public const string NO_PLACE_MESSAGE = 'You cannot go to this small group now. Take a place in the session.';

    public const string TOO_LATE_MESSAGE = 'The session closes soon. There is no more time for small groups.';

    /** The groups close at least so long before the session does */
    private const int MINUTES_BEFORE_THE_SESSION = 5;

    public static function openOf(RoomSession $session): ?RoomRound
    {
        return RoomRound::query()->where('room_session_id', $session->id)->whereNull('closed_at')->where('closes_at', '>', now())->first();
    }

    /** The group of the open round with this room or this cuid, as the rows have it now */
    public static function groupWith(RoomSession $session, string $column, ?string $value): ?RoomGroup
    {
        return self::openOf($session)?->groups()->with('people:id,cuid')->where($column, $value)->first();
    }

    /** The group of the open round where the person was last. Its room can have a new name since: first the rows, then the names, as they change */
    private static function groupOfBefore(RoomSession $session, ?string $room): ?RoomGroup
    {
        if ($room === null) {
            return null;
        }
        $groups = self::openOf($session)?->groups()->with('people:id,cuid')->get()->all() ?? [];
        $names = $groups === [] ? [] : SessionRooms::namesOf($room);

        return array_find($groups, static fn (RoomGroup $group): bool => in_array($group->room_name, $names, true));
    }

    /** Whether this person goes to this group: it is their own one, or they moderate the session that they are in */
    public static function goesTo(User $user, Event $event, ?RoomGroup $group, bool $isIn = true): bool
    {
        return $group !== null && ($group->people->contains('cuid', $user->cuid) || ($isIn && Gate::forUser($user)->allows('moderateRoom', $event)));
    }

    /**
     * The group of a new place. A page that comes back by itself is never refused: it gets the room where the person was, or the group that it
     * names, while that one is open. Null: the room of the session
     *
     * @param  string|false|null  $group  The cuid that the person asks for. Null: the session. False: the request says nothing about it
     *
     * @throws RoomChangedException The same words for a group that is closed, for one of others and for one that never was
     */
    public static function groupFor(User $user, Event $event, RoomSession $session, string|false|null $group, bool $isAgain): ?RoomGroup
    {
        if ($group === null || ($group === false && ! $isAgain)) {
            return null;
        }
        $entry = RoomNote::read($session)[$user->cuid] ?? null;
        $wanted = $group === false ? self::groupOfBefore($session, array_key_last($entry['rooms'] ?? [])) : self::groupWith($session, 'cuid', $group);
        $mayGo = self::goesTo($user, $event, $wanted, isset($entry['given']));
        throw_if(! $mayGo && ! $isAgain, new RoomChangedException(self::NO_PLACE_MESSAGE));

        return $mayGo ? $wanted : null;
    }

    /**
     * Open a round: who is in the session now is in a group, but not the person who opens it, unless they want to
     *
     * @param  list<string>  $together  Two people who stay together
     * @return bool Whether it is new: two people who open at the same moment get one
     *
     * @throws BusinessException|ValidationException|AuthorizationException|MediaServerException|LockTimeoutException
     */
    public static function open(User $user, Event $event, ?int $size, ?int $groups, int $minutes, bool $includesMe, array $together): bool
    {
        [$session, $people] = self::sessionFor($user, $event);
        if (self::openOf($session) !== null) {
            return false;
        }
        $closesAt = RoomSlots::closing($session, $event)->at->subMinutes(self::MINUTES_BEFORE_THE_SESSION)->min(CarbonImmutable::now()->addMinutes($minutes));
        throw_if($closesAt->lt(now()->addSeconds(50)), new RoomRefusedException(self::TOO_LATE_MESSAGE));

        $accounts = RoomPlaces::accounts(array_values(array_diff($people, $includesMe ? [] : [$user->cuid])))
            ->filter(static fn (User $one): bool => Gate::forUser($one)->allows('joinRoom', $event));
        $idsOf = static fn (array $cuids): array => array_values($accounts->whereIn('cuid', $cuids)->map(static fn (User $one): int => $one->id)->all());
        [$ids, $pair] = [$idsOf($people), $idsOf($together)];
        throw_if($together !== [] && count($pair) !== 2, ValidationException::withMessages(['together' => 'Choose two people who go to the groups.']));
        throw_if(count($ids) < Constants::ROOM_GROUPS['min_people'], new RoomRefusedException(self::FEW_PEOPLE_MESSAGE));
        $split = self::split($session, $ids, count($pair) === 2 ? [$pair[0], $pair[1]] : null)->into(RoundSplit::countFor(count($ids), $size, $groups, Constants::ROOM_GROUPS['max_groups']));

        // First the rooms, then the rows: nobody is sent to a room that is not there. What stops in between, `rooms:settle` ends
        $names = array_map(static fn (): string => RoomSessions::newName(), $split);
        $isNew = false;
        try {
            foreach ($names as $name) {
                app(MediaServer::class)->makeRoom($name, RoomsSettings::MEDIA_ROOM_PLACES);
            }
            $isNew = self::inOrder($user, $event, $session, static fn (RoomSession $now, Event $event): bool => self::write($now, $event, $closesAt, $split, $names), $ids);
        } finally {
            // An error after the commit ends no room of the round: it is open
            $unused = $isNew ? [] : array_values(array_diff($names, RoomGroup::query()->whereIn('room_name', $names)->get(['room_name'])->map(static fn (RoomGroup $group): string => $group->room_name)->all()));
            if ($unused !== []) {
                EndRooms::dispatch($unused);
            }
        }
        if ($isNew) {
            self::tell($event, $people);
            Recordings::stop($session, KnowiiRecordingEnd::Groups);
        }

        return $isNew;
    }

    /**
     * @param  list<list<int>>  $split  The accounts of each group
     * @param  list<string>  $names  The rooms of the groups
     */
    private static function write(RoomSession $session, Event $event, CarbonImmutable $closesAt, array $split, array $names): bool
    {
        if (self::openOf($session) !== null) {
            return false;
        }
        // The right of now: somebody can be out since the split
        $mayJoin = User::query()->with(['communities', 'accessGroups'])->whereKey(array_merge(...$split))->get()->every(static fn (User $one): bool => Gate::forUser($one)->allows('joinRoom', $event));
        throw_if(! $mayJoin, new RoomChangedException(RoomPlaces::ROOM_CHANGED_MESSAGE));
        self::closeOverdue($session);
        Recordings::stopForGroups($session);
        $round = RoomRound::query()->create(['community_id' => $session->community_id, 'room_session_id' => $session->id, 'closes_at' => $closesAt]);
        foreach ($split as $at => $members) {
            $group = $round->groups()->create(['community_id' => $session->community_id, 'position' => $at + 1, 'room_name' => $names[$at]]);
            DB::table('room_group_people')->insert(array_map(static fn (int $member): array => [
                'cuid' => (string) new Cuid2, 'community_id' => $session->community_id, 'room_round_id' => $round->id, 'room_group_id' => $group->id, 'user_id' => $member, 'created_at' => now(), 'updated_at' => now(),
            ], $members));
        }
        DB::afterCommit(static fn () => CheckRoomPlaces::dispatch($session->cuid, false, 'end'.$closesAt->getTimestamp())->delay($closesAt));
        Log::info('Small groups opened', ['session' => $session->cuid, 'groups' => count($names)]);

        return true;
    }

    public static function close(User $user, Event $event): void
    {
        [$session, $people] = self::sessionFor($user, $event);
        self::inOrder($user, $event, $session, static function (RoomSession $now) use ($event, $people): bool {
            $round = self::openOf($now);
            if ($round !== null) {
                self::end($now, $round, CarbonImmutable::now());
                // Also the ones who belong to a group and lost the connection
                $expected = $round->groups()->with('people:id,cuid')->get()->flatMap(static fn (RoomGroup $group): array => $group->people->map(static fn (User $person): string => $person->cuid)->all());
                self::tell($event, array_values($expected->concat($people)->all()));
            }

            return $round !== null;
        });
    }

    /** @param  list<string>  $cuids  The pages of these people, when they may still be in the session, read it again. The order says nothing */
    private static function tell(Event $event, array $cuids): void
    {
        $people = RoomPlaces::accounts($cuids)->filter(static fn (User $one): bool => Gate::forUser($one)->any(['joinRoom', 'runRoom'], $event))->sortKeys();
        event(RoomGroupsChanged::of($event, array_values($people->map(static fn (User $one): string => $one->cuid)->all())));
    }

    /** Write down the end of a round whose time is over */
    public static function closeOverdue(RoomSession $session): void
    {
        RoomRound::query()->where('room_session_id', $session->id)->whereNull('closed_at')->where('closes_at', '<=', now())->get()
            ->each(static fn (RoomRound $round) => self::end($session, $round, $round->closes_at->toImmutable()));
    }

    private static function end(RoomSession $session, RoomRound $round, CarbonImmutable $at): void
    {
        if (RoomRound::query()->whereKey($round->id)->whereNull('closed_at')->update(['closed_at' => $at]) === 1) {
            EndRooms::dispatch(array_values($round->groups->map(static fn (RoomGroup $group): string => $group->room_name)->all()))->delay($at->addSeconds(SessionRooms::STAY_SECONDS));
            Log::info('Small groups closed', ['session' => $session->cuid]);
        }
    }

    /**
     * @param  list<int>  $ids
     * @param  array{int, int}|null  $together
     */
    private static function split(RoomSession $session, array $ids, ?array $together): RoundSplit
    {
        $met = $apart = [];
        foreach (RoomGroup::query()->whereRelation('round', 'room_session_id', $session->id)->with('people:id')->get() as $group) {
            $there = array_values($group->people->map(static fn (User $person): int => $person->id)->all());
            foreach ($there as $a) {
                foreach (array_diff($there, [$a]) as $b) {
                    $met[$a][$b] = ($met[$a][$b] ?? 0) + 1;
                }
            }
        }
        /** @var object{blocker_id: int, blocked_id: int} $block */
        foreach (DB::table('user_blocks')->whereIn('blocker_id', $ids)->whereIn('blocked_id', $ids)->get(['blocker_id', 'blocked_id']) as $block) {
            $apart[$block->blocker_id][$block->blocked_id] = $apart[$block->blocked_id][$block->blocker_id] = 1;
        }

        return new RoundSplit($ids, $met, $apart, $together, hash_hmac('sha256', $session->cuid, config()->string('app.key')));
    }

    /** @return array{RoomSession, list<string>} The open session, for somebody who is in it or on the way, and the accounts of the people in it */
    private static function sessionFor(User $user, Event $event): array
    {
        $session = RoomSessions::openOf($event) ?? throw new RoomRefusedException(RoomPlaces::NOT_OPEN_MESSAGE);
        $people = MediaPerson::counted(SessionRooms::people($session));
        $entry = RoomNote::read($session)[$user->cuid] ?? null;
        // On the way in, or a connection that broke off a moment ago. Somebody else who once had a place learns nothing here
        $isComing = $entry !== null && $entry['given'] !== null && RoomPlaces::canOpen($entry['seen']);
        throw_if(! in_array($user->cuid, $people, true) && ! $isComing, new RoomRefusedException(self::JOIN_FIRST_MESSAGE));

        return [$session, $people];
    }

    /**
     * @param  Closure(RoomSession, Event): bool  $change  With the rows of now. Its answer comes back
     * @param  list<int>  $ids  The accounts that it is about: locked first, as the deletion of an account does. One that is gone stops it
     */
    private static function inOrder(User $user, Event $event, RoomSession $session, Closure $change, array $ids = []): bool
    {
        return DB::transaction(static function () use ($user, $event, $session, $change, $ids): bool {
            $there = $ids === [] ? [] : User::query()->whereKey($ids)->orderBy('id')->lock('for key share')->pluck('id')->all();
            throw_if(count($there) !== count($ids), new RoomChangedException(RoomPlaces::ROOM_CHANGED_MESSAGE));
            $now = RightOfNow::lockEvent($user, $event, 'runRoom');

            return $change(RoomSession::query()->open()->whereKey($session->id)->lockForUpdate()->first() ?? throw new RoomRefusedException(RoomPlaces::NOT_OPEN_MESSAGE), $now);
        });
    }
}
