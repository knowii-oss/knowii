<?php

namespace App\Actions\Rooms;

use App\Contracts\Rooms\JoinsRooms;
use App\Models\Event;
use App\Models\User;
use App\Support\Rooms\RoomCameras;
use App\Support\Rooms\RoomPlace;
use App\Support\Rooms\RoomPlaces;
use App\Support\Rooms\RoomRights;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;

/**
 * A member goes in the live room of an event, and out of it (#1931, ADR 0093): EventPolicy::joinRoom, which RoomPlaces asks before
 * and after the signature. No log line says who came or went.
 */
class JoinRoom implements JoinsRooms
{
    final public function join(User $user, Event $event): RoomPlace
    {
        return RoomPlaces::give($user, $event);
    }

    final public function change(User $user, Event $event, array $input): void
    {
        RoomRights::assertJoins($user, $event);
        /** @var array{camera: bool|int|string} $validated */
        $validated = Validator::make($input, ['camera' => ['required', 'boolean']])->validate();

        RoomCameras::turn($user, $event, filter_var($validated['camera'], FILTER_VALIDATE_BOOLEAN));
    }

    final public function leave(User $user, Event $event): void
    {
        RoomPlaces::leave($user, $event);
    }

    final public function giveBack(User $user, Event $event, array $input): void
    {
        RoomRights::assertJoins($user, $event);
        /** @var array{expires_at: string} $validated */
        $validated = Validator::make($input, ['expires_at' => ['required', 'string', 'date']])->validate();

        RoomPlaces::giveBack($user, $event, CarbonImmutable::parse($validated['expires_at']));
    }
}
