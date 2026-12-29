<?php

namespace App\Http\Controllers\Inertia;

use App\Actions\Events\DeleteEvent;
use App\Contracts\Notifications\TracksSpaceVisits;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiPlanGate;
use App\Enums\KnowiiSpaceType;
use App\Models\Community;
use App\Models\Event;
use App\Models\Space;
use App\Support\AuthorLinks;
use App\Support\CommentThread;
use App\Support\CommunityRoles;
use App\Support\Features;
use App\Support\PlanGate;
use App\Support\ProgramContext;
use App\Support\Rooms\RoomSessions;
use App\Support\Rooms\RoomSize;
use App\Support\Rooms\RoomsSettings;
use App\Support\SpaceAccess;
use App\Support\SpaceTree;
use App\Support\TimeZones;
use App\Support\UnseenOnPage;
use App\Support\UpcomingEvents;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Response;
use Laravel\Jetstream\Jetstream;

/**
 * The pages of an event of an events space (#1514, ADR 0053): the event, and the form of the host for a new event and
 * for a change. They only read: every change goes through the API (`EventApiController`).
 */
class EventController extends Controller
{
    /**
     * Show an event. A reader who may not see it (a draft that is not theirs) gets the answer of an event that does not
     * exist (404, ADR 0053 point 9), which is the sign-in page for a visitor (ADR 0044 point 4).
     */
    public function show(Request $request, string $communitySlug, string $spaceSlug, string $eventSlug): Response
    {
        [$community, $space] = self::space($request, $communitySlug, $spaceSlug);
        $event = self::event($community, $space, $eventSlug);
        $user = $request->user();
        $beside = ProgramContext::of($user, $community, $event, $request->query('program'));
        $beside->followVisit($request);

        JsonResource::withoutWrapping();
        $comments = CommentThread::page($event, CommentThread::firstPage(), $request->user());
        // The authors of the page, with one query (#1586)
        AuthorLinks::preload($request, [$event, ...$comments['items']]);
        $canDelete = $user !== null && Gate::check('delete', $event);
        $deleteReader = $canDelete ? DeleteEvent::reader($user, $event) : null;

        // WARNING: The props passed here must remain aligned with the props expected by the page (Pages/Events/Show.tsx)
        return Jetstream::inertia()->render($request, 'Events/Show', [
            'community' => $community->toResource()->withLargeFields(),
            'space' => $space->toResource()->withLargeFields(),
            'spaceGroups' => SpaceTree::forNavigation($community, $user, $request),
            // The resource cuts the meeting address and the place for the readers who may not see them. The Markdown sources are
            // for the reader who may change the event (ADR 0044): every reader gets the HTML
            'event' => $event->toResource()->withLargeFields()->withSource(Gate::check('update', $event)),
            ...$beside->toProps(),
            // The comments of the event (#1516), for every reader of the event: a visitor of a public space too
            'comments' => $comments['items']->toResourceCollection(),
            // The pagination of the comments (ADR 0073): the page loads the next ones
            'commentsPagination' => $comments['metadata']['pagination'],
            // The lines about this page: the client marks them as seen when the tab is visible (#1393). A partial reload has none
            'unseenNotifications' => static fn (): array => UnseenOnPage::of($user, $event, $comments['shown']),
            // All false for a visitor and for a person who is not a member (ADR 0044 point 8)
            'permissions' => [
                'canUpdate' => Gate::check('update', $event),
                'canCancel' => Gate::check('cancel', $event),
                'canDelete' => $canDelete,
                // A copy is a new event of the space: the right to change this one, and the right to create one
                'canDuplicate' => Gate::check('update', $event) && Gate::check('contribute', $space),
                // "Answers" (#1515): the owner, the admins and the host, never for a draft, never a moderator. No field
                // of the event says it: the limit of places is null for the host of an event without a limit
                'canViewAnswers' => Gate::check('viewAnswers', $event),
                // The comments (#1516): a member who can see the event, never on a draft
                'canComment' => Gate::check('comment', $event),
                // Delete the comments of others, and their replies
                'canModerate' => Gate::check('moderate', $space),
                // "Delete" offers the cancel (#1516): the server would refuse a delete that names no rule of an event that
                // members still expect. Only for the people who may delete it; it names no member and gives no count
                'mustCancelBeforeDelete' => $canDelete && $deleteReader === null && DeleteEvent::isExpected($event),
            ],
            // "Delete" asks for the rule that the event breaks (#1394): the name of the person who reads it. Null when the
            // delete names no rule, and for a reader who may not delete the event
            'deleteReaderName' => $deleteReader?->name,
        ]);
    }

    /**
     * The form of a new event: the people who may create one in the space (its posting policy), else 403.
     */
    public function create(Request $request, string $communitySlug, string $spaceSlug): Response
    {
        [$community, $space] = self::space($request, $communitySlug, $spaceSlug);

        Gate::authorize('contribute', $space);

        return $this->form($request, $community, $space, null);
    }

    /**
     * The form of an event that exists: 404 for a reader who may not see it, 403 for a reader who may not change it.
     */
    public function edit(Request $request, string $communitySlug, string $spaceSlug, string $eventSlug): Response
    {
        [$community, $space] = self::space($request, $communitySlug, $spaceSlug);
        $event = self::event($community, $space, $eventSlug);

        Gate::authorize('update', $event);

        return $this->form($request, $community, $space, $event);
    }

    private function form(Request $request, Community $community, Space $space, ?Event $event): Response
    {
        $user = $request->user();
        $isInRoom = $event !== null && RoomSessions::isInRoom($event);
        // What the plan does not give (#1910): for the people who can change the plan, and for everybody whose event is in a room. An event
        // that is over needs no room, but a draft waits for its day: the copy of an old event has a time that is over
        $needsNoRoom = $event !== null && $event->isPast() && $event->state !== KnowiiEventState::Draft;
        $asksPlan = ! $needsNoRoom && ($isInRoom || Gate::check('viewPlan', $community));

        JsonResource::withoutWrapping();

        // WARNING: The props passed here must remain aligned with the props expected by the page (Pages/Events/Form.tsx)
        return Jetstream::inertia()->render($request, 'Events/Form', [
            'community' => $community->toResource()->withLargeFields(),
            'space' => $space->toResource()->withLargeFields(),
            'spaceGroups' => SpaceTree::forNavigation($community, $user, $request),
            // Null: a new event
            'event' => $event?->toResource()->withLargeFields(),
            // The zones that the server accepts: the form offers no other one
            'timeZones' => TimeZones::identifiers(),
            // The live rooms (#1933). Null: the community may not use them. An event that is in a room keeps its choice
            'rooms' => Features::allows($community, KnowiiFeature::Rooms) || $isInRoom ? [
                'max_people' => RoomsSettings::maxPeople(),
                'longest_minutes' => RoomsSettings::longestEventMinutes(),
                // The size of the room of this event, when it has one of its own
                'own_people' => $event === null ? null : RoomSize::ownPeopleOf($event),
            ] : null,
            ...PlanGate::closed($community, $user, ...($asksPlan ? [KnowiiPlanGate::Rooms] : [])),
            'permissions' => [
                // "Publish now" skips the 5 minutes before the members are told
                'canNotifyNow' => Gate::check('moderate', $space),
                // The owner and the admins see and change the events of every host
                'canManageAllEvents' => $user !== null && CommunityRoles::isOwnerOrAdmin($user, $community),
                // The field "Host" (ADR 0053 point 5): the owner and the admins, and for an event that exists, the rank
                // above its host too
                'canChooseHost' => $event === null
                    ? $user !== null && CommunityRoles::isOwnerOrAdmin($user, $community)
                    : Gate::check('giveToAnotherHost', $event),
            ],
        ]);
    }

    /**
     * The community and its events space, for a reader who may read the space (`SpaceAccess`). A space of another type
     * does not exist here.
     *
     * @return array{0: Community, 1: Space}
     */
    private static function space(Request $request, string $communitySlug, string $spaceSlug): array
    {
        // The access to the space comes first: the type of a space that the reader cannot read never leaves
        [$community, $space] = SpaceAccess::forPage($request, $communitySlug, $spaceSlug);
        abort_unless($space->type === KnowiiSpaceType::Events, 404);

        // A member who opens the space has visited it: the dot of the navigation goes (#1476). Before the navigation is built
        if ($request->user() !== null) {
            app(TracksSpaceVisits::class)->visit($request->user(), $space);
        }

        return [$community, $space];
    }

    /**
     * The event of the space with this slug, when the reader may see it. A draft is for its host, the owner and the
     * admins: for the others it does not exist.
     */
    private static function event(Community $community, Space $space, string $eventSlug): Event
    {
        // The creator: the resource gives it to the owner and the admins only (ADR 0053 point 5)
        $event = $space->events()->where('slug', $eventSlug)->with([...UpcomingEvents::RELATIONS, 'creator'])->firstOrFail();
        $event->setRelation('space', $space);
        $event->setRelation('community', $community);

        abort_unless(Gate::check('view', $event), 404);

        return $event;
    }
}
