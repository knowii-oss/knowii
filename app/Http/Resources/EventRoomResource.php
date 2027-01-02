<?php

namespace App\Http\Resources;

use App\Enums\KnowiiMediaSource;
use App\Enums\KnowiiRecordingEnd;
use App\Enums\KnowiiRoomEndReason;
use App\Http\Resources\Concerns\HasAuthor;
use App\Models\Event;
use App\Models\RoomGroup;
use App\Models\RoomRound;
use App\Models\RoomSession;
use App\Models\User;
use App\Support\AccessEnd;
use App\Support\Rooms\MediaPerson;
use App\Support\Rooms\RecordingNotice;
use App\Support\Rooms\Recordings;
use App\Support\Rooms\RoomAnswers;
use App\Support\Rooms\RoomNote;
use App\Support\Rooms\RoomPlaces;
use App\Support\Rooms\RoomRights;
use App\Support\Rooms\RoomRounds;
use App\Support\Rooms\RoomSessions;
use App\Support\Rooms\RoomSize;
use App\Support\Rooms\RoomSlots;
use App\Support\Rooms\RoomSources;
use App\Support\Rooms\RoomTurnedOff;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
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

    private ?string $place = null;

    /**
     * The place that the reader asks from: their answer about the recording is the one of this place (#1939)
     */
    final public function forPlace(?string $place): static
    {
        $this->place = $place;

        return $this;
    }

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
        $round = $this->session === null ? null : RoomRounds::openOf($this->session);
        $groups = $round?->groups()->with('people:id,cuid')->get();
        $isInRound = $groups !== null && $reader instanceof User && $this->isIn($reader, $groups);
        $closing = $this->session === null ? null : RoomSlots::closing($this->session, $event);
        $closing = $closing?->isAnnounced() === true ? $closing : null;
        $entries = $this->people === null ? null : $this->entries($request, $event, $this->people, $canModerate, $isInRound);
        $noHostAt = $this->noHostAt($entries ?? []);
        $lastEnded = $this->session === null ? RoomSessions::lastEndedOf($event) : null;
        $isNoHost = $noHostAt !== null && ($closing === null || $noHostAt->lt($closing->at));

        return [
            'open' => $this->session !== null,
            // The open session: the live channel of its chat has its name (#1935)
            'session' => $this->session?->cuid,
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
            // Only while small groups are open, and only for a person in the session (#2048): nobody else learns that there are any
            ...$isInRound ? ['groups' => $this->groups($request, $event, $round, $groups, $canModerate)] : [],
            // Only when the plan of the community has no live rooms (#1910): what the page says in the place of "Open the room"
            ...$this->cannotOpen === null ? [] : ['cannot_open' => $this->cannotOpen],
            // Only on an instance with a recorder (#1939)
            ...Recordings::exist() ? ['recording' => $this->recording($event, $reader, $gate->check('runRoom', $event))] : [],
        ];
    }

    /**
     * Whether the reader is in the session: they are there, or the open round expects them. Without an answer of the media server, their place says it
     *
     * @param  Collection<int, RoomGroup>|null  $groups
     */
    private function isIn(?User $reader, ?Collection $groups = null): bool
    {
        return $reader !== null && $this->session !== null
            && (in_array($reader->cuid, MediaPerson::counted($this->people ?? []), true)
                || ($this->people === null && isset(RoomNote::read($this->session)[$reader->cuid]['given']))
                || $groups?->contains(static fn (RoomGroup $group): bool => $group->people->contains('cuid', $reader->cuid)) === true);
    }

    /**
     * The open round, for a person in the session: their own group, and for who moderates the room each of them. Who visits a group is there too
     *
     * @param  Collection<int, RoomGroup>  $groups
     * @return array<string, mixed>
     */
    private function groups(Request $request, Event $event, RoomRound $round, Collection $groups, bool $canModerate): array
    {
        $mine = $groups->first(static fn (RoomGroup $group): bool => $group->people->contains('cuid', $request->user()?->cuid));
        $there = array_column(array_filter($this->people ?? [], static fn (MediaPerson $person): bool => ! $person->isHidden), 'room', 'identity');
        $entries = [];
        foreach ($canModerate ? $groups : $groups->where('id', $mine?->id) as $group) {
            $belongs = $group->people->map(static fn (User $person): string => $person->cuid)->all();
            // Who lost the access is in no group any more, also before the media server took them out
            $accounts = RoomPlaces::accounts([...array_values($belongs), ...array_keys($there, $group->room_name, true)])->filter(static fn (User $user): bool => Gate::forUser($user)->allows('joinRoom', $event));
            $entries[$group->id] = ['id' => $group->cuid, 'number' => $group->position, 'people' => array_values($accounts->map(static fn (User $user): array => [
                'author' => self::authorOf($request, $event->community_id, $user),
                'is_there' => ($there[$user->cuid] ?? null) === $group->room_name,
            ])->all())];
        }

        return [
            'id' => $round->cuid,
            'opened_at' => $round->created_at,
            'closes_at' => $round->closes_at,
            // The clock of a page can be wrong: it counts from this one
            'now' => now(),
            'yours' => $mine === null ? null : $entries[$mine->id],
            ...$canModerate ? ['all' => array_values($entries)] : [],
        ];
    }

    /**
     * The recording of the open session, and what the reader said about it. Nobody reads the answer of another person, and no number says
     * how many people said yes
     *
     * @return array<string, mixed>
     */
    private function recording(Event $event, ?User $reader, bool $canRun): array
    {
        $last = $this->session === null ? null : Recordings::lastOf($this->session);
        $active = $last?->ended_at === null ? $last : null;
        $ofAllPlaces = $this->session === null || $reader === null ? null : RoomAnswers::of($this->session, $reader->cuid);
        $answer = $this->place === null ? $ofAllPlaces : $ofAllPlaces?->for($this->place);
        $isPlanned = Recordings::isPlanned($event);
        $isSkipped = $this->session?->recording_skipped_at !== null;
        $began = $last?->started_at !== null || ($last !== null && Recordings::began($this->session));
        $beganBefore = Recordings::beganBefore($event, $this->session);
        // Only when somebody reads it: the mark of everybody, or "Record"
        $refusal = $active === null && $reader !== null && ($canRun || $isPlanned || $began || $beganBefore) ? Recordings::refusal($event, $reader) : null;

        return [
            'id' => $active?->cuid,
            'state' => $active?->state,
            // Who asks: "Mara wants to record this session"
            'started_by' => $active?->startedBy?->name,
            'is_planned' => $isPlanned,
            // The team said "Not this time" about this session
            'is_skipped' => $isSkipped,
            // A recording of this session began to store. It can be over
            'began' => $began,
            // An earlier session of the event has one: the replay is of both
            'began_before' => $beganBefore,
            // False: nobody can record now. Only the people who run the room read why
            'can_start' => $refusal === null,
            'notice' => RecordingNotice::words(isRunning: $active !== null, isPlanned: $isPlanned && ! $isSkipped),
            'your_answer' => $answer?->said(),
            // The people who run the event took the reader out (#1941), on each of their devices. Until they say yes again
            'taken_out_by_team' => $ofAllPlaces?->isByTeam === true,
            ...$canRun ? [
                'cannot_start' => $refusal,
                'is_empty' => $active !== null && $this->people !== null && ! Recordings::holdsSomebody($this->session, $this->people),
                'has_no_answer' => $active?->unanswered_since !== null,
                // Null while one runs, and before the first one. Who is not in the session reads the end for small groups as one by the team
                'last_ended_because' => match (true) {
                    $active !== null => null,
                    $last?->stop_reason === KnowiiRecordingEnd::Groups && ! $this->isIn($reader) => KnowiiRecordingEnd::Asked,
                    default => $last?->stop_reason,
                },
            ] : [],
        ];
    }

    /**
     * When the session ends because nobody who is there can run it. An empty room ends sooner, and nobody reads it
     *
     * @param  list<array{author: ?AuthorResource, runs_room: bool, microphone: bool, camera: bool, screen: bool, hand_raised_at: ?CarbonInterface, can_remove?: bool, in_other_room?: bool}>  $there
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
     * Each small group has its cameras and its shared screen. Who is not in the session reads no more of them than one room can have, and the
     * same ones each time
     *
     * @param  list<MediaPerson>  $people
     * @return array<string, list<string>> The people of each source
     */
    private static function shownAsOneRoom(array $people): array
    {
        $shown = [];
        foreach ([KnowiiMediaSource::Camera, KnowiiMediaSource::Screen] as $source) {
            $sending = array_column(array_filter($people, static fn (MediaPerson $person): bool => $person->track($source)?->isMuted === false), 'identity');
            sort($sending);
            $shown[$source->value] = array_slice($sending, 0, RoomSources::most($source));
        }

        return $shown;
    }

    /**
     * @param  list<MediaPerson>  $people
     * @return list<array{author: ?AuthorResource, runs_room: bool, microphone: bool, camera: bool, screen: bool, hand_raised_at: ?CarbonInterface, can_remove?: bool, in_other_room?: bool}>
     */
    private function entries(Request $request, Event $event, array $people, bool $canModerate, bool $isInRound): array
    {
        $accounts = RoomPlaces::accounts(array_column($people, 'identity'));
        $reader = $request->user();
        // Only a person who can moderate reads whom they can remove (#1934)
        $removable = $canModerate && $reader instanceof User ? RoomRights::removable($reader, $event, array_map(static fn (User $there): int => $there->id, array_values($accounts->all()))) : null;
        // The room where the reader is. Who is not in the session reads everybody as without a round
        $ownRoom = array_column($people, 'room', 'identity')[$reader->cuid ?? ''] ?? $this->session?->room_name;
        $shown = $isInRound || count(array_unique(array_column($people, 'room'))) < 2 ? null : self::shownAsOneRoom($people);
        $entries = [];
        foreach ($people as $person) {
            $user = $accounts->get($person->identity);
            if (! $user instanceof User) {
                continue;
            }
            $isElsewhere = $isInRound && $person->room !== $ownRoom;
            $isOn = static fn (KnowiiMediaSource $source): bool => ! $isElsewhere && $person->track($source)?->isMuted === false && in_array($person->identity, $shown[$source->value] ?? [$person->identity], true);
            $entries[] = [
                'author' => self::authorOf($request, $event->community_id, $user),
                'runs_room' => Gate::forUser($user)->check('runRoom', $event),
                'microphone' => $isOn(KnowiiMediaSource::Microphone),
                'camera' => $isOn(KnowiiMediaSource::Camera),
                'screen' => $isOn(KnowiiMediaSource::Screen),
                // Since when their hand is up (#1935). The order in which they asked, and never two alike
                'hand_raised_at' => $person->hand === null || $isElsewhere ? null : CarbonImmutable::createFromTimestampMsUTC($person->hand),
                ...($removable === null ? [] : ['can_remove' => in_array($user->id, $removable, true)]),
                ...($isInRound ? ['in_other_room' => $isElsewhere] : []),
            ];
        }

        return $entries;
    }
}
