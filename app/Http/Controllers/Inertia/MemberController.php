<?php

namespace App\Http\Controllers\Inertia;

use App\Constants;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiMemberSort;
use App\Enums\KnowiiNoAccessKind;
use App\Http\Resources\MemberProfileResource;
use App\Http\Resources\MemberWithRoleResource;
use App\Models\Community;
use App\Models\User;
use App\Support\CommunityMemberQuery;
use App\Support\MemberTagsOfMembers;
use App\Support\NoAccess;
use App\Support\Pagination;
use App\Support\SpaceTree;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Response;
use Laravel\Jetstream\Jetstream;

class MemberController extends Controller
{
    /**
     * The request attribute of an answer of the directory that read no member list (a reload for another prop of the
     * page): the limiter `member-lists` does not count such an answer
     */
    public const string NO_MEMBER_LIST_ATTRIBUTE = 'member-lists.none';

    /**
     * The member directory of a community (#148, ADR 0056): its members, for its members, with a search by name and two
     * sorts. The first entries come with the page; the page loads the next ones through the API list of the members. An
     * entry is the one of that list (MemberWithRoleResource): the headline is its only profile field. The people who hide
     * from the member list are left out for a reader who does not manage the members (#1466).
     */
    public function index(Request $request, string $communitySlug): Response
    {
        $community = Community::where('slug', $communitySlug)->firstOrFail();
        NoAccess::authorizeView($request, $community, $community, KnowiiNoAccessKind::Community);
        /** @var User $reader The route needs an account */
        $reader = $request->user();

        JsonResource::withoutWrapping();

        // Every prop is a closure: a visit builds only the props that it asks for. A search asks for `members`, `sort` and
        // `query`, so the community and its navigation are not built again. A reload for another prop (the community
        // after an event of its channel) reads no member, and the request says so until the list is read
        $request->attributes->set(self::NO_MEMBER_LIST_ATTRIBUTE, true);

        /** @var array{members: array{items: ResourceCollection, pagination: array<string, int|null>}, sort: string, query: string}|null $list */
        $list = null;
        // One value for the three props of the list: the first prop that is asked for reads the members, one time
        $directory = static function () use (&$list, $request, $community, $reader): array {
            if ($list !== null) {
                return $list;
            }

            // Any other value of `sort` than "newest" means "name": the page never shows the order of the roles. A value
            // that is not a text (`?query[]=a`, `?sort[]=newest`) counts as no value
            $sort = $request->query('sort');
            $search = $request->query('query');
            $sort = KnowiiMemberSort::forDirectory(is_string($sort) ? $sort : null);
            $search = CommunityMemberQuery::searchText(is_string($search) ? $search : '');
            $page = (new Pagination(Constants::COMMUNITY_MEMBERS_PAGE_SIZE, 0))->apply(CommunityMemberQuery::for($community, $reader, $search, $sort));
            // The entries are those of the API list: their tags too, with one query for the page (#1389, ADR 0060)
            MemberTagsOfMembers::attach($community, $page['items'], $reader);
            $request->attributes->set(self::NO_MEMBER_LIST_ATTRIBUTE, false);

            return $list = [
                'members' => [
                    'items' => $page['items']->toResourceCollection(MemberWithRoleResource::class),
                    'pagination' => $page['metadata']['pagination'],
                ],
                'sort' => $sort->value,
                'query' => $search,
            ];
        };

        // WARNING: aligned with the props of Pages/Members/Index.tsx
        return Jetstream::inertia()->render($request, 'Members/Index', [
            'community' => static fn () => $community->toResource()->withLargeFields(),
            'spaceGroups' => static fn () => SpaceTree::forNavigation($community, $request->user(), $request),
            'members' => static fn (): array => $directory()['members'],
            'sort' => static fn (): string => $directory()['sort'],
            'query' => static fn (): string => $directory()['query'],
            // The link "Manage members" to the settings: the people who can add members (#1240). A personal community has
            // no such part in its settings (#1575)
            'canManageMembers' => static fn (): bool => $community->visibility !== KnowiiCommunityVisibility::Personal && Gate::check('addCommunityMember', $community),
            // The line above the list for a reader who chose to hide from it and is not on the team (#1466)
            'hiddenFromList' => static fn (): bool => CommunityMemberQuery::hidesReader($community, $reader),
        ]);
    }

    /**
     * The profile of a member, as the other members of the community see it (mentions link here). The member tags are
     * those that the reader may see (#1389, ADR 0060): the member themself gets what another member gets, and reads the
     * tags of the managers in the export of their data.
     */
    public function show(Request $request, string $communitySlug, string $username): Response
    {
        $community = Community::where('slug', $communitySlug)->firstOrFail();
        NoAccess::authorizeView($request, $community, $community, KnowiiNoAccessKind::Community);

        $member = User::with('profile')->whereRaw('lower(username) = ?', [mb_strtolower($username)])->firstOrFail();
        abort_unless($member->belongsToCommunity($community), 404);

        JsonResource::withoutWrapping();

        // Direct messages (#1186): what the current member can do with this member
        $viewer = $request->user();
        $isSelf = $viewer !== null && $viewer->is($member);
        $blockedByMe = $viewer !== null && ! $isSelf && $viewer->blockedUsers()->whereKey($member->id)->exists();

        // WARNING: aligned with the props of Pages/Members/Show.tsx
        return Jetstream::inertia()->render($request, 'Members/Show', [
            'community' => $community->toResource()->withLargeFields(),
            'spaceGroups' => SpaceTree::forNavigation($community, $request->user(), $request),
            'member' => $member->toResource(MemberProfileResource::class),
            'memberTags' => (MemberTagsOfMembers::for($community, [$member], $viewer)[$member->id] ?? new Collection)->toResourceCollection(),
            'messaging' => [
                'isSelf' => $isSelf,
                'blockedByMe' => $blockedByMe,
                // The same for every member (ADR 0028 point 5): a block of either side is not told here. A conversation that
                // cannot start is refused with the general words of StartConversation
                'canMessage' => $viewer !== null && ! $isSelf && $viewer->belongsToCommunity($community)
                    && $community->allowsDirectMessages(),
            ],
        ]);
    }
}
