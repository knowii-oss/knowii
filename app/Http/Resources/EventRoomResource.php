<?php

namespace App\Http\Resources;

use App\Enums\KnowiiMediaSource;
use App\Http\Resources\Concerns\HasAuthor;
use App\Models\Event;
use App\Models\RoomSession;
use App\Models\User;
use App\Support\Rooms\MediaPerson;
use App\Support\Rooms\RoomPlaces;
use App\Support\Rooms\RoomSessions;
use App\Support\Rooms\RoomSize;
use App\Support\Rooms\RoomSlots;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The live room of an event (#1931, ADR 0092), for a person who passes EventPolicy::joinRoom or runRoom: whether it is open, and who
 * is there now. The names go to nobody else.
 *
 * WARNING: aligned with eventRoomSchema (event-room.schema.ts)
 *
 * @mixin Event
 */
class EventRoomResource extends AbstractKnowiiJsonResource
{
    use HasAuthor;

    private ?RoomSession $session = null;

    /**
     * @var list<MediaPerson>|null
     */
    private ?array $people = null;

    /**
     * @param  list<MediaPerson>|null  $people  Null: the media server does not answer
     */
    final public function withSession(?RoomSession $session, ?array $people): static
    {
        $this->session = $session;
        $this->people = $people;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var Event $event */
        $event = $this->resource;
        $gate = Gate::forUser($request->user());
        $closing = $this->session === null ? null : RoomSlots::closing($this->session, $event);
        $closing = $closing?->isAnnounced() === true ? $closing : null;

        return [
            'open' => $this->session !== null,
            'opened_at' => $this->session?->opened_at,
            // From this moment on, the people who run the room can open it
            'opens_at' => RoomSessions::opensAt($event),
            // The room closes by itself (#1932): booked, 15 minutes before the rooms are needed for another event, or too_long, 10
            // minutes before the end of the longest session. Null before that
            'closes_at' => $closing?->at,
            'closes_because' => $closing?->reason,
            'max_people' => RoomSize::peopleOf($event, MediaPerson::counted($this->people ?? [])),
            'can_join' => $gate->check('joinRoom', $event),
            'can_run' => $gate->check('runRoom', $event),
            'can_moderate' => $gate->check('moderateRoom', $event),
            // Who is there now. Null: the media server does not answer
            'people' => $this->people === null ? null : $this->entries($request, $event, $this->people),
        ];
    }

    /**
     * @param  list<MediaPerson>  $people
     * @return list<array{author: ?AuthorResource, runs_room: bool, microphone: bool, camera: bool, screen: bool}>
     */
    private function entries(Request $request, Event $event, array $people): array
    {
        $accounts = RoomPlaces::accounts(array_column($people, 'identity'));
        $entries = [];
        foreach ($people as $person) {
            $user = $accounts->get($person->identity);
            if (! $user instanceof User) {
                continue;
            }
            $isOn = static fn (KnowiiMediaSource $source): bool => $person->track($source)?->isMuted === false;
            $entries[] = [
                'author' => self::authorOf($request, $event->community_id, $user),
                'runs_room' => Gate::forUser($user)->check('runRoom', $event),
                'microphone' => $isOn(KnowiiMediaSource::Microphone),
                'camera' => $isOn(KnowiiMediaSource::Camera),
                'screen' => $isOn(KnowiiMediaSource::Screen),
            ];
        }

        return $entries;
    }
}
