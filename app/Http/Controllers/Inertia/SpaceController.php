<?php

namespace App\Http\Controllers\Inertia;

use App\Constants;
use App\Contracts\Notifications\TracksSpaceVisits;
use App\Enums\KnowiiPlanGate;
use App\Enums\KnowiiSpaceType;
use App\Models\ChatMessage;
use App\Models\ChatRead;
use App\Models\Page;
use App\Models\Space;
use App\Models\User;
use App\Support\CourseProgress;
use App\Support\EventAnswers;
use App\Support\ItemDeleteRights;
use App\Support\Pagination;
use App\Support\PlanGate;
use App\Support\ProgramContext;
use App\Support\SpaceAccess;
use App\Support\SpaceTree;
use App\Support\UpcomingEvents;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Response;
use Laravel\Jetstream\Jetstream;

class SpaceController extends Controller
{
    // WARNING: aligned with POSTS_PER_PAGE (constants.ts)
    public const int POSTS_PER_PAGE = 20;

    // WARNING: aligned with RESOURCES_PER_PAGE (constants.ts)
    public const int RESOURCES_PER_PAGE = 24;

    // WARNING: aligned with EVENTS_PER_PAGE (constants.ts)
    public const int EVENTS_PER_PAGE = 20;

    public const string EVENTS_SCOPE_UPCOMING = 'upcoming';

    public const string EVENTS_SCOPE_PAST = 'past';

    /**
     * Show a space of a community.
     */
    public function show(Request $request, string $communitySlug, string $spaceSlug): Response
    {
        [$community, $space] = SpaceAccess::forPage($request, $communitySlug, $spaceSlug);

        // A member who opens the space has visited it: the dot of the navigation goes (#1476). Before the navigation is built
        if ($request->user() !== null) {
            app(TracksSpaceVisits::class)->visit($request->user(), $space);
        }

        JsonResource::withoutWrapping();

        // Discussion spaces: the first page of posts (the page loads more through the API)
        $posts = null;
        if ($space->type === KnowiiSpaceType::Discussion) {
            $page = (new Pagination(self::POSTS_PER_PAGE, 0))->apply($space->posts()->listed()->with(['author', 'space', 'reactions'])->withCount('comments')->forSpacePage());
            $posts = [
                'items' => $page['items']->toResourceCollection(),
                'pagination' => $page['metadata']['pagination'],
            ];
        }

        // Resources spaces: the first page of resources, newest first (ADR 0015)
        $resources = null;
        if ($space->type === KnowiiSpaceType::Resources) {
            $page = (new Pagination(self::RESOURCES_PER_PAGE, 0))->apply($space->resources()->with(['resource', 'curator'])->newestFirst());
            $resources = [
                'items' => $page['items']->toResourceCollection(),
                'pagination' => $page['metadata']['pagination'],
            ];
        }

        // Events spaces: the first page of the upcoming or of the past events (#1514, design 6.1). A draft only for its
        // host, the owner and the admins. Any other value of `scope` than "past" means "upcoming"
        $events = null;
        $eventsScope = null;
        if ($space->type === KnowiiSpaceType::Events) {
            $eventsScope = $request->query('scope') === self::EVENTS_SCOPE_PAST ? self::EVENTS_SCOPE_PAST : self::EVENTS_SCOPE_UPCOMING;
            $query = $space->events()->visibleTo($request->user(), $community)->with(UpcomingEvents::RELATIONS);
            $page = (new Pagination(self::EVENTS_PER_PAGE, 0))->apply($eventsScope === self::EVENTS_SCOPE_PAST ? $query->past() : $query->upcoming());
            // The policy of each event reads its space and its community: they are known, so no query per event
            $space->setRelation('community', $community);
            foreach ($page['items'] as $event) {
                $event->setRelation('space', $space);
                $event->setRelation('community', $community);
            }
            $events = [
                // The answers of the reader and the places load once for the page (#1515)
                'items' => EventAnswers::forList($page['items'], $request->user(), $community, static fn (): array => $page['items']->toResourceCollection()->resolve($request)),
                'pagination' => $page['metadata']['pagination'],
            ];
        }

        // Chat spaces: the newest messages, oldest first, and where the unread ones start (#1185)
        $chat = $space->type === KnowiiSpaceType::Chat ? self::chat($space, $request->user()) : null;

        // Page spaces and course spaces: the titles of the pages, lessons and sections, in their order (#1179, #1188)
        $pages = $space->type->holdsPages() ? $space->pages()->select(Page::LIST_COLUMNS)->withExists('quiz')->get()->toResourceCollection() : null;

        // Course spaces: the progress of the member (#1304); none for a signed-in outsider of a public course
        $user = $request->user();
        $progress = $space->type === KnowiiSpaceType::Course && $user !== null && Gate::check('trackProgress', $space)
            ? CourseProgress::for($user, $space)
            : null;

        $beside = ProgramContext::of($user, $community, $space, $request->query('program'));
        $beside->followVisit($request);

        // WARNING: The props passed here must remain aligned with the props expected by the page (Pages/Spaces/Show.tsx)
        return Jetstream::inertia()->render($request, 'Spaces/Show', [
            'posts' => $posts,
            'resources' => $resources,
            'events' => $events,
            'eventsScope' => $eventsScope,
            'pages' => $pages,
            'progress' => $progress,
            'chat' => $chat,
            ...$beside->toProps(),
            // "Make a program from this course" is not there when the plan has no programs (#1910)
            ...($space->type === KnowiiSpaceType::Course ? PlanGate::closed($community, $user, KnowiiPlanGate::Programs) : []),
            'community' => $community->toResource()->withLargeFields(),
            'space' => $space->toResource()->withLargeFields(),
            'spaceGroups' => SpaceTree::forNavigation($community, $request->user(), $request),
            'permissions' => [
                'canManageSpaces' => Gate::check('manageSpaces', $community),
                'canContribute' => Gate::check('contribute', $space),
                'canModerate' => Gate::check('moderate', $space),
                'canManagePages' => Gate::check('managePages', $space),
                // Members react to and comment what they can read
                'canReact' => $request->user()?->belongsToCommunity($community) ?? false,
            ],
        ]);
    }

    /**
     * @return array{messages: ResourceCollection, has_more: bool, first_unread_cuid: string|null}
     */
    private static function chat(Space $space, ?User $user): array
    {
        $items = $space->chatMessages()->whereNull('parent_id')->with(['author', 'reactions'])
            ->orderByDesc('id')->limit(Constants::CHAT_MESSAGES_PER_PAGE + 1)->get();
        $page = $items->take(Constants::CHAT_MESSAGES_PER_PAGE)->reverse()->values();

        $firstUnread = null;
        if ($user !== null && $user->belongsToCommunity($space->community)) {
            $value = ChatRead::query()->where('user_id', $user->id)->where('space_id', $space->id)->value('last_read_message_id');
            $lastRead = is_numeric($value) ? (int) $value : 0;
            $firstUnread = $page->first(fn (ChatMessage $message) => $message->id > $lastRead && $message->author_id !== $user->id)?->cuid;
        }

        ItemDeleteRights::attach($user, $page);

        return [
            'messages' => $page->toResourceCollection(),
            'has_more' => $items->count() > Constants::CHAT_MESSAGES_PER_PAGE,
            'first_unread_cuid' => $firstUnread,
        ];
    }
}
