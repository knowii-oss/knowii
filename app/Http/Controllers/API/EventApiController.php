<?php

namespace App\Http\Controllers\API;

use App\Actions\Events\EventPublication;
use App\Contracts\Events\CreatesEvents;
use App\Contracts\Events\DeletesEvents;
use App\Contracts\Events\DuplicatesEvents;
use App\Contracts\Events\SetsEventStates;
use App\Contracts\Events\UpdatesEvents;
use App\Enums\KnowiiSpaceType;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Community;
use App\Models\Event;
use App\Models\Space;
use App\Support\EventAnswers;
use App\Support\Pagination;
use App\Support\PublicCommunity;
use App\Support\TooManyTries;
use App\Support\UpcomingEvents;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The events of the events spaces (#1513, ADR 0053). Changes are delegated to the actions (ADR 0006). The start and the
 * end are UTC instants; a request gives them in ISO 8601 with the offset of the time zone of the event. The meeting
 * address and the place are cut on the server for the readers who may not see them. An event carries the answer of the
 * reader (`my_answer`) and, with a limit of places, the places that are left (`places_left`): never the answer of another
 * member, and the limit itself (`capacity`) only for the host, the owner and the admins, and with a token only with the
 * ability `event-answers:read` (#1515, `EventAnswerApiController`). With a live room, both follow its places (#1932).
 */
class EventApiController extends Controller
{
    use ApiResponses;

    public const string NOT_IN_THE_PLAN = 'the plan of the community has no live rooms. `metadata.reason` then says it: `plan_required` for the owner and the admins of a shared community (a token needs `communities:read` too), with the `plan` that has them, or null, and `plan_url` when there is one, and `not_available` for everybody else';

    public const string MESSAGE_WITH_REASON = 'array{message: string, errors?: array{has_room: list<string>}, metadata: array{reason: "plan_required"|"not_available", feature?: "rooms", plan?: string|null, plan_url?: string}|null}';

    private const array RELATIONS = UpcomingEvents::RELATIONS;

    private const string SCOPE_UPCOMING = 'upcoming';

    private const string SCOPE_PAST = 'past';

    /**
     * List the events of an events space. `upcoming` (the default): the events that end now or later, the drafts first,
     * then the next start first. `past`: the events that ended, the newest start first. A cancelled event stays in the
     * list with its state. A draft is listed only for its host, the owner and the admins. Offset pagination (ADR 0011).
     * Lists never carry the description: get one event for it.
     *
     * `can_open` of the `host` says whether the member page of this person opens. A member of the community gets it; a
     * token needs the ability `communities:read` for it, as for the member list. Without it, the field is absent.
     */
    #[QueryParameter('scope', description: 'upcoming (default) or past', type: 'string', example: 'upcoming')]
    #[QueryParameter('limit', description: 'Number of events (default 10, maximum 100)', type: 'int', example: 10)]
    #[QueryParameter('offset', description: 'Number of events to skip (default 0)', type: 'int', example: 0)]
    final public function index(Request $request, Community $community, Space $space): JsonResponse
    {
        Gate::authorize('view', $space);
        self::assertEventsSpace($space);

        $scope = $request->query('scope', self::SCOPE_UPCOMING);
        if ($scope !== self::SCOPE_UPCOMING && $scope !== self::SCOPE_PAST) {
            throw ValidationException::withMessages(['scope' => 'Use upcoming or past']);
        }

        $query = $space->events()->visibleTo($request->user(), $community)->with(self::RELATIONS);
        $page = Pagination::fromRequest($request)->apply($scope === self::SCOPE_PAST ? $query->past() : $query->upcoming());
        self::inSpace($page['items'], $space);

        // The answers of the reader and the places load once for the page (#1515)
        return EventAnswers::forList($page['items'], $request->user(), $community, static fn (): JsonResponse => self::success('Events', $page['metadata'], $page['items']->toResourceCollection()));
    }

    /**
     * The upcoming events of every events space that the reader can read, the next start first: never a draft. A member
     * gets the events spaces of their navigation. A visitor and a signed-in person who is not a member get the public
     * events spaces, when the community has a public page: 404 to a visitor and 403 to the signed-in person otherwise.
     * Offset pagination (ADR 0011).
     *
     * `can_open` of the `host` says whether the member page of this person opens. A member of the community gets it; a
     * token needs the ability `communities:read` for it, as for the member list. Without it, the field is absent.
     */
    #[QueryParameter('limit', description: 'Number of events (default 10, maximum 100)', type: 'int', example: 10)]
    #[QueryParameter('offset', description: 'Number of events to skip (default 0)', type: 'int', example: 0)]
    final public function community(Request $request, Community $community): JsonResponse
    {
        $user = $request->user();
        if (! PublicCommunity::isMember($user, $community)) {
            PublicCommunity::ensureExists($community, $request);
        }

        // The same query as "Next events" on the home and on the public page of the community (#1514)
        $spaces = UpcomingEvents::spaces($community, $user);
        $page = Pagination::fromRequest($request)->apply(UpcomingEvents::query($community, $spaces));
        UpcomingEvents::inSpaces($page['items'], $community, $spaces);

        return EventAnswers::forList($page['items'], $user, $community, static fn (): JsonResponse => self::success('Upcoming events', $page['metadata'], $page['items']->toResourceCollection()));
    }

    /**
     * Get an event with its description and its notes as HTML; a member of the community also gets their Markdown (`body`,
     * `notes`), which the form needs, null for a visitor and a person who is not a member (ADR 0044). A draft is for its
     * host, the owner and the admins. A reader
     * who cannot see the event (a draft of another host), a visitor too, gets 404, with the body of an event that does not
     * exist: the same answer as every other route of an event (ADR 0053, "The answers and the places", point 3). A
     * space that the reader cannot read answers before the event is read (`SpaceAccess`).
     *
     * `can_open` of the `host` says whether the member page of this person opens. A member of the community gets it; a
     * token needs the ability `communities:read` for it, as for the member list. Without it, the field is absent.
     */
    final public function show(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        EventPublication::assertVisible($request->user(), $event);

        return self::success('Event', null, self::loaded($event)->toResource()->withLargeFields());
    }

    /**
     * Create an event in an events space. The posting policy of the space decides who can create one. A draft by default:
     * only its host, the owner and the admins see it. In a public space (`visibility` public), anyone on the internet can
     * read a published event without an account: its title, cover, description, times, zone, state and host (name,
     * username and picture), never its meeting address or its place.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('title', description: 'Title (3 to 200 characters). In a public space, anyone on the internet can read it', required: true, type: 'string', example: 'Weekly review office hour')]
    #[BodyParameter('body', description: 'Description in Markdown (up to 20 000 characters). Raw HTML is escaped. Default empty. In a public space, anyone on the internet can read it', required: false, type: 'string', example: 'Bring your questions about the weekly review.')]
    #[BodyParameter('starts_at', description: 'Start in ISO 8601 with the offset of the time zone at that time. A value without an offset, a wrong offset or a time that does not exist in the zone is refused (400). A start in the past is for the owner and the admins only', required: true, type: 'string', format: 'date-time', example: '2026-11-18T17:00:00+01:00')]
    #[BodyParameter('ends_at', description: 'End in ISO 8601 with the offset of the time zone: after the start, at most 24 hours later', required: true, type: 'string', format: 'date-time', example: '2026-11-18T18:00:00+01:00')]
    #[BodyParameter('time_zone', description: 'The IANA time zone in which the times are entered. It never changes the moment. An older name of a zone is stored under the current name', required: true, type: 'string', example: 'Europe/Brussels')]
    #[BodyParameter('meeting_url', description: 'Meeting address: an absolute http or https URL (up to 2048 characters). Knowii never opens it. Never shown to a visitor or to a person who is not a member', required: false, type: 'string', format: 'uri', example: 'https://meet.example.com/abc-defg-hij')]
    #[BodyParameter('has_room', description: 'true: the event takes place in a live room of the platform, in place of a meeting address (400 with both, and when the instance has no live rooms; 403 when the plan of the community has none). A published event with a live room books the rooms of the instance: see the answer 422. Default false', required: false, type: 'bool', example: false)]
    #[BodyParameter('place', description: 'Place (up to 255 characters). Never shown to a visitor or to a person who is not a member', required: false, type: 'string', example: 'Room 2, Main street 1, Brussels')]
    #[BodyParameter('location_visibility', description: 'Who gets the meeting address and the place: members (default, every member who can see the event) or going (the members who answer Yes, the host, the owner and the admins)', required: false, type: 'string', example: 'members')]
    #[BodyParameter('capacity', description: 'The limit of places: 1 to 5 000, or null for no limit (the default). It counts the Yes answers only: a new Yes on a full event is refused. Members read the places that are left, never the limit. With a live room, not above its places: one place is kept for a person who runs it (400)', required: false, type: 'int', example: 40)]
    #[BodyParameter('replay_expected', description: 'true: a replay will exist, and members may answer "Replay only". Default false', required: false, type: 'bool', example: false)]
    #[BodyParameter('cover_upload_cuid', description: 'The cuid of an image uploaded in this community (POST communities/{community}/uploads). In a public space, anyone on the internet can see it', required: false, type: 'string')]
    #[BodyParameter('cover_alt', description: 'Text alternative of the cover (up to 125 characters). Empty: a decorative image', required: false, type: 'string')]
    #[BodyParameter('host_cuid', description: 'The user cuid of the host: a member of the community who can read the space. Default: you. Another member is for the owner and the admins only (400 for the others). In a public space, anyone on the internet can read the name, the username and the picture of the host', required: false, type: 'string')]
    #[BodyParameter('state', description: 'draft (default) or published. A published event with a start in the future tells the members at Everything after 5 minutes', required: false, type: 'string', example: 'draft')]
    #[BodyParameter('notify_now', description: 'With state published: true tells the members at Everything now, without the 5 minutes of waiting. For the people who can moderate the space only (403 for the others). Default false', required: false, type: 'bool', example: false)]
    #[OpenApiResponse(403, 'A person who may not create an event here, or a token without the ability `events:write`. Or the event would have a live room (`errors.has_room`), and '.self::NOT_IN_THE_PLAN, type: self::MESSAGE_WITH_REASON)]
    #[OpenApiResponse(422, 'With state published and has_room true: the rooms of the instance are not free at this time (metadata.free_starts gives the next free starts in UTC, and nothing says which event has the rooms), the event is longer than a live room stays open, or the community has as many events with a live room ahead as it can',
        type: 'array{message: string, metadata: array{free_starts: list<string>}|null}')]
    final public function store(Request $request, Community $community, Space $space): JsonResponse
    {
        $event = app(CreatesEvents::class)->create($request->user() ?? throw new AuthenticationException, $space, $request->only([
            'title', 'body', 'starts_at', 'ends_at', 'time_zone', 'meeting_url', 'has_room', 'place', 'location_visibility', 'capacity', 'replay_expected', 'cover_upload_cuid', 'cover_alt', 'host_cuid', 'state', 'notify_now',
        ]));

        return self::created(self::loaded($event)->toResource()->withLargeFields(), 'Event created');
    }

    /**
     * Change an event: the owner, the admins and the host. Each field is optional; the times are checked with the stored
     * values of the fields that are absent. The slug stays. The state has its own route. A change tells nobody. After
     * the event, the notes (#1516); a create and a duplicate never take them. The replay has its own routes (#1936).
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('title', description: 'Title (3 to 200 characters)', required: false, type: 'string')]
    #[BodyParameter('body', description: 'Description in Markdown (up to 20 000 characters)', required: false, type: 'string')]
    #[BodyParameter('starts_at', description: 'Start in ISO 8601 with the offset of the time zone at that time. A new start in the past is for the owner and the admins only', required: false, type: 'string', format: 'date-time', example: '2026-11-18T17:00:00+01:00')]
    #[BodyParameter('ends_at', description: 'End in ISO 8601 with the offset of the time zone: after the start, at most 24 hours later', required: false, type: 'string', format: 'date-time', example: '2026-11-18T18:00:00+01:00')]
    #[BodyParameter('time_zone', description: 'The IANA time zone in which the times are entered', required: false, type: 'string', example: 'Europe/Brussels')]
    #[BodyParameter('meeting_url', description: 'Meeting address (http or https); empty removes it', required: false, type: 'string', format: 'uri')]
    #[BodyParameter('has_room', description: 'true: the event takes place in a live room of the platform, and its meeting address goes (for an event without one: 400 when the instance has no live rooms, and 403 when the plan of the community has none). false: no live room any more, and an open session ends. A new meeting address ends the live room too; an empty one does not', required: false, type: 'bool')]
    #[BodyParameter('place', description: 'Place (up to 255 characters); empty removes it', required: false, type: 'string')]
    #[BodyParameter('location_visibility', description: 'members (every member who can see the event) or going (the members who answer Yes, the host, the owner and the admins)', required: false, type: 'string')]
    #[BodyParameter('capacity', description: 'The limit of places: 1 to 5 000; null removes the limit. A value under the number of Yes answers is accepted: nobody is removed, and no new Yes passes. With a live room, not above its places (400)', required: false, type: 'int', example: 40)]
    #[BodyParameter('replay_expected', description: 'true: a replay will exist, and members may answer "Replay only". false keeps the "Replay only" answers that exist', required: false, type: 'bool')]
    #[BodyParameter('cover_upload_cuid', description: 'The cuid of an image uploaded in this community; null removes the cover', required: false, type: 'string')]
    #[BodyParameter('cover_alt', description: 'Text alternative of the cover (up to 125 characters)', required: false, type: 'string')]
    #[BodyParameter('host_cuid', description: 'The user cuid of the new host: a member of the community who can read the space. Another host than the one of today is for the owner and the admins only, and an admin ranks above the host of today or is this host (400 for the others)', required: false, type: 'string')]
    #[BodyParameter('notes', description: 'After the event (#1516): notes in Markdown (up to 20 000 characters). Only on a published event whose end passed (400 otherwise); empty removes them at any time. Every reader of the event reads them, in a public space anyone on the internet', required: false, type: 'string')]
    #[OpenApiResponse(403, 'A person who may not change the event, or a token without the ability `events:write`. Or the event gets a live room, or an event in a live room that is over gets a time that is still to come (`errors.has_room`), and '.self::NOT_IN_THE_PLAN.'. An event that has a live room keeps it, and every other change of it is saved', type: self::MESSAGE_WITH_REASON)]
    #[OpenApiResponse(422, 'A change that the event does not take now. For a published event with a live room, a new time or a longer one: the rooms of the instance are not free (metadata.free_starts gives the next free starts in UTC). A live room for the members who said Yes, with more Yes answers than places',
        type: 'array{message: string, metadata: array{free_starts: list<string>}|null}')]
    final public function update(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        $event = app(UpdatesEvents::class)->update($request->user() ?? throw new AuthenticationException, $event, $request->only([
            'title', 'body', 'starts_at', 'ends_at', 'time_zone', 'meeting_url', 'has_room', 'place', 'location_visibility', 'capacity', 'replay_expected', 'cover_upload_cuid', 'cover_alt', 'host_cuid', 'notes',
        ]));

        return self::success('Event updated', null, self::loaded($event)->toResource()->withLargeFields());
    }

    /**
     * Change the state of an event: draft to published, published to draft (not once it started, and not once a member
     * answered it: cancel it), published to cancelled, cancelled to published (the answers of the members are still
     * there). Any other change is refused (422). The same state again changes nothing. A cancel is for the owner, the
     * admins, the host and the moderators of the space; the other changes for the owner, the admins and the host.
     *
     * A published event with a live room has its slot: from 10 minutes before the start to 10 minutes after the end. A draft and a
     * cancelled event have none. 20 changes of a state a minute (429, with the time to wait).
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('state', description: 'draft, published or cancelled', required: true, type: 'string', example: 'published')]
    #[BodyParameter('notify_now', description: 'With state published: true tells the members at Everything now, without the 5 minutes of waiting. For the people who can moderate the space only (403 for the others). Default false', required: false, type: 'bool', example: false)]
    #[OpenApiResponse(403, 'A person who may not make this change, or a token without the ability `events:write`. Or a publication of an event in a live room that is not over, also of a cancelled one (`errors.has_room`), and '.self::NOT_IN_THE_PLAN, type: self::MESSAGE_WITH_REASON)]
    #[OpenApiResponse(422, 'This change of the state is refused. For a publication of an event with a live room, also of a cancelled one: the rooms of the instance are not free (metadata.free_starts gives the next free starts in UTC), the event is longer than a live room stays open, or the community has as many events with a live room ahead as it can',
        type: 'array{message: string, metadata: array{free_starts: list<string>}|null}')]
    final public function state(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        $event = app(SetsEventStates::class)->setState($request->user() ?? throw new AuthenticationException, $event, $request->only(['state', 'notify_now']));

        return self::success('Event state', null, self::loaded($event)->toResource()->withLargeFields());
    }

    /**
     * The answer of the limit of the changes of a state (the rate limiter `event-states`)
     *
     * @param  array<string, int|string>  $headers
     */
    final public static function tooManyStates(Request $request, array $headers): JsonResponse
    {
        return self::httpIssue(Response::HTTP_TOO_MANY_REQUESTS, array_map(strval(...), $headers), TooManyTries::words((int) ($headers['Retry-After'] ?? 60)));
    }

    /**
     * A draft copy of the event in the same space, 7 days later at the same wall-clock time in the zone of the event: the
     * owner, the admins and the host.
     *
     * @throws AuthenticationException
     */
    final public function duplicate(Request $request, Community $community, Space $space, Event $event): JsonResponse
    {
        $copy = app(DuplicatesEvents::class)->duplicate($request->user() ?? throw new AuthenticationException, $event);

        return self::created(self::loaded($copy)->toResource()->withLargeFields(), 'Event duplicated');
    }

    /**
     * Delete an event with its answers and comments: its host, or a moderator of the space. A person who is not the host
     * must rank above the host (403), and names the rule that the event breaks: the host reads the rule and the note in
     * "Decisions about your content", without the name of the person who deleted it. When a report on the event is open and
     * this person may decide on it, the delete decides it, and the author of the case reads them: the host at the first
     * report. A person of the team who deletes an event with an open report about another person names a rule, also when the
     * event is theirs now or has no host. Any other delete of an own event, or of an event without a host, takes no rule
     * (400). Without a rule, a published event whose end is not passed and that has a Yes or a Replay only answer of a member
     * who can read the space is refused (422, "Cancel it first, so members are told."): cancel it first (#1516).
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('ground', description: 'The rule that the event breaks, required for the event of another host, and for a person of the team when a report about another person is open on the event: policy_illegal, policy_harassment, policy_minors, policy_personal_data, policy_impersonation, policy_spam, policy_malware, policy_rights or community_rules', required: false, type: 'string', example: 'policy_spam')]
    #[BodyParameter('note', description: 'A note to the person who reads the rule (up to 1,000 characters). Required with policy_illegal and community_rules', required: false, type: 'string')]
    #[OpenApiResponse(422, 'A delete without a rule of an event that members still expect: "Cancel it first, so members are told."', type: 'array{message: string}')]
    final public function destroy(Request $request, Community $community, Space $space, Event $event): Response
    {
        app(DeletesEvents::class)->delete($request->user() ?? throw new AuthenticationException, $event, $request->only(['ground', 'note']));

        return self::deleted();
    }

    /**
     * One event with what its resource names: the host, the cover, its space and its community (#1515), and its creator
     * (the resource gives it to the owner and the admins only, ADR 0053 point 5)
     */
    private static function loaded(Event $event): Event
    {
        return $event->load([...self::RELATIONS, 'creator', 'space', 'community']);
    }

    /**
     * The policy of each event reads its space and its community: they are known, so no query per event
     *
     * @param  Collection<int, Event>  $events
     */
    private static function inSpace(Collection $events, Space $space): void
    {
        foreach ($events as $event) {
            $event->setRelation('space', $space);
            $event->setRelation('community', $space->community);
        }
    }

    private static function assertEventsSpace(Space $space): void
    {
        if ($space->type !== KnowiiSpaceType::Events) {
            throw new BusinessException('Events only exist in events spaces');
        }
    }
}
