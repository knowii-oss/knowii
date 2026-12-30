<?php

namespace App\Http\Resources;

use App\Enums\KnowiiMediaSource;
use App\Enums\KnowiiRoomEndReason;
use App\Http\Resources\Concerns\HasAuthor;
use App\Models\Event;
use App\Models\RoomSession;
use App\Models\User;
use App\Support\AccessEnd;
use App\Support\Rooms\MediaPerson;
use App\Support\Rooms\RoomPlaces;
use App\Support\Rooms\RoomRights;
use App\Support\Rooms\RoomSessions;
use App\Support\Rooms\RoomSize;
use App\Support\Rooms\RoomSlots;
use App\Support\Rooms\RoomTurnedOff;
use Carbon\CarbonInterface;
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
     * @var array{message: string, plan_url?: string}|null
     */
    private ?array $cannotOpen = null;

    /**
     * @param  list<MediaPerson>|null  $people  Null: the media server does not answer
     * @param  array{message: string, plan_url?: string}|null  $cannotOpen  Why the room cannot open, in the words for this reader (PlanGate::cannotOpen)
     */
    final public function withSession(?RoomSession $session, ?array $people, ?array $cannotOpen): static
    {
        $this->session = $session;
        $this->people = $people;
        $this->cannotOpen = $cannotOpen;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var Event $event */
        $event = $this->resource;
        $reader = $request->user();
        $gate = Gate::forUser($reader);
        $canModerate = $gate->check('moderateRoom', $event);
        $closing = $this->session === null ? null : RoomSlots::closing($this->session, $event);
        $closing = $closing?->isAnnounced() === true ? $closing : null;
        $entries = $this->people === null ? null : $this->entries($request, $event, $this->people, $canModerate);
        $noHostAt = $this->noHostAt($entries ?? []);
        $lastEnded = $this->session === null ? RoomSessions::lastEndedOf($event) : null;
        $isNoHost = $noHostAt !== null && ($closing === null || $noHostAt->lt($closing->at));

        return [
            'open' => $this->session !== null,
            'opened_at' => $this->session?->opened_at,
            // From this moment on, the people who run the room can open it
            'opens_at' => RoomSessions::opensAt($event),
            // The room closes by itself (#1932): booked, 15 minutes before the rooms are needed for another event, or too_long, 10
            // minutes before the end of the longest session. Or no_host (#1933), while nobody there can run it. Null before that
            'closes_at' => $isNoHost ? $noHostAt : $closing?->at,
            'closes_because' => $isNoHost ? KnowiiRoomEndReason::NoHost : $closing?->reason,
            // When and why the last session ended. It can be long before opens_at: a try of the host, or an event that moved. Null
            // while the room is open, and when it never was
            'ended_at' => $lastEnded?->ended_at,
            'ended_because' => $lastEnded?->end_reason,
            'max_people' => RoomSize::peopleOf($event, MediaPerson::counted($this->people ?? [])),
            'can_join' => $gate->check('joinRoom', $event),
            'can_run' => $gate->check('runRoom', $event),
            'can_moderate' => $canModerate,
            // What somebody of the team turned off for the reader in the last minute: a page that comes back after a lost connection
            // leaves it off (#1934)
            'turned_off' => $this->session !== null && $reader instanceof User ? RoomTurnedOff::of($this->session, $reader->cuid) : [],
            // When the reader cannot read the space any more. Null: not every way to it ends
            'access_ends_at' => $reader instanceof User ? AccessEnd::of($reader, $event->space) : null,
            // Who is there now. Null: the media server does not answer
            'people' => $entries,
            // Only when the plan of the community has no live rooms (#1910): what the page says in the place of "Open the room"
            ...$this->cannotOpen === null ? [] : ['cannot_open' => $this->cannotOpen],
        ];
    }

    /**
     * When the session ends because nobody who is there can run it. An empty room ends sooner, and nobody reads it
     *
     * @param  list<array{author: ?AuthorResource, runs_room: bool, microphone: bool, camera: bool, screen: bool, can_remove?: bool}>  $there
     */
    private function noHostAt(array $there): ?CarbonInterface
    {
        $since = $this->session?->without_host_since;

        // The row follows the media server some moments later: a host who is back counts at once
        return $since === null || $there === [] || in_array(true, array_column($there, 'runs_room'), true)
            ? null
            : $since->copy()->addMinutes(RoomSessions::WITHOUT_HOST_MINUTES);
    }

    /**
     * @param  list<MediaPerson>  $people
     * @return list<array{author: ?AuthorResource, runs_room: bool, microphone: bool, camera: bool, screen: bool, can_remove?: bool}>
     */
    private function entries(Request $request, Event $event, array $people, bool $canModerate): array
    {
        $accounts = RoomPlaces::accounts(array_column($people, 'identity'));
        $reader = $request->user();
        // Only a person who can moderate reads whom they can remove (#1934)
        $removable = $canModerate && $reader instanceof User ? RoomRights::removable($reader, $event, array_map(static fn (User $there): int => $there->id, array_values($accounts->all()))) : null;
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
                ...($removable === null ? [] : ['can_remove' => in_array($user->id, $removable, true)]),
            ];
        }

        return $entries;
    }
}
