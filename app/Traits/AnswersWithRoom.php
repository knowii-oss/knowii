<?php

namespace App\Traits;

use App\Contracts\Rooms\MediaServer;
use App\Exceptions\MediaServerException;
use App\Http\Resources\EventRoomResource;
use App\Models\Event;
use App\Models\RoomSession;
use App\Models\User;
use App\Support\PlanGate;
use App\Support\Rooms\RoomSessions;
use Illuminate\Support\Facades\Gate;

/**
 * The room of this moment, for the controllers that answer with it (#1931, #1939)
 */
trait AnswersWithRoom
{
    /**
     * For a person who may know it. A media server that does not answer is no reason to refuse the page
     */
    private static function room(User $user, Event $event, ?RoomSession $session): EventRoomResource
    {
        // A room that is open goes on, and one whose time is over needs no word (#1910)
        $cannotOpen = $session !== null || RoomSessions::isTooLate($event) ? null
            : PlanGate::cannotOpen($event->community, $user, Gate::forUser($user)->allows('runRoom', $event), $event->isPast());
        try {
            $people = $session === null ? [] : app(MediaServer::class)->people($session->room_name);
        } catch (MediaServerException) {
            $people = null;
        }

        return $event->toResource(EventRoomResource::class)->withSession($session, $people, $cannotOpen);
    }
}
