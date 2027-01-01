<?php

namespace App\Actions\Rooms;

use App\Constants;
use App\Contracts\Rooms\RunsRooms;
use App\Enums\KnowiiRoomEndReason;
use App\Models\Event;
use App\Models\User;
use App\Support\Rooms\RoomRights;
use App\Support\Rooms\RoomRounds;
use App\Support\Rooms\RoomSessions;
use Illuminate\Support\Facades\Validator;

/**
 * Open the live room of an event and end it for everyone (#1931, ADR 0092), and its small groups (#2048): EventPolicy::runRoom. The rows and
 * the media server are in RoomSessions and RoomRounds.
 */
class RunRoom implements RunsRooms
{
    final public function open(User $user, Event $event): array
    {
        RoomRights::assertRuns($user, $event);

        return RoomSessions::open($user, $event);
    }

    final public function end(User $user, Event $event): void
    {
        RoomRights::assertRuns($user, $event);
        RoomSessions::endOf($event, $event->host_id === $user->id ? KnowiiRoomEndReason::Host : KnowiiRoomEndReason::Team);
    }

    final public function openGroups(User $user, Event $event, array $input): bool
    {
        RoomRights::assertRuns($user, $event);
        /** @var array{size?: int|string, groups?: int|string, minutes: int|string, includes_me?: bool|int|string, together?: list<string>|null} $validated */
        $validated = Validator::make($input, [
            'size' => ['required_without:groups', 'prohibits:groups', 'integer', 'min:'.Constants::ROOM_GROUPS['min_size'], 'max:'.Constants::ROOM_GROUPS['max_size']],
            'groups' => ['required_without:size', 'integer', 'min:2', 'max:'.Constants::ROOM_GROUPS['max_groups']],
            'minutes' => ['required', 'integer', 'min:1', 'max:'.Constants::ROOM_GROUPS['max_minutes']],
            'includes_me' => ['boolean'],
            'together' => ['nullable', 'list', 'size:2'],
            'together.*' => ['string', 'max:64', 'distinct'],
        ])->validate();
        [$size, $groups] = array_map(static fn (string $key): ?int => isset($validated[$key]) ? (int) $validated[$key] : null, ['size', 'groups']);

        return RoomRounds::open($user, $event, $size, $groups, (int) $validated['minutes'], filter_var($validated['includes_me'] ?? false, FILTER_VALIDATE_BOOLEAN), $validated['together'] ?? []);
    }

    final public function closeGroups(User $user, Event $event): void
    {
        RoomRights::assertRuns($user, $event);
        RoomRounds::close($user, $event);
    }
}
