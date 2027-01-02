<?php

namespace App\Http\Controllers\Inertia;

use App\Contracts\Communities\UpdatesGettingStarted;
use App\Enums\KnowiiCommunityNextStep;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiNoAccessKind;
use App\Enums\KnowiiPlanGate;
use App\Enums\KnowiiSpaceType;
use App\Http\Resources\GettingStartedResource;
use App\Http\Resources\MemberWithRoleResource;
use App\Http\Resources\NewestPostResource;
use App\Http\Resources\NextProgramResource;
use App\Http\Resources\OwnershipOfferResource;
use App\Http\Resources\UserCohortResource;
use App\Http\Resources\UserProgramResource;
use App\Models\Community;
use App\Models\ModerationCase;
use App\Models\OwnershipOffer;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\AccessReasonFor;
use App\Support\AuthorLinks;
use App\Support\CohortPages;
use App\Support\CommunityMemberQuery;
use App\Support\CommunityNextStep;
use App\Support\CommunityRoles;
use App\Support\EventAnswers;
use App\Support\Features;
use App\Support\GettingStarted;
use App\Support\GettingStartedCard;
use App\Support\JoinDoor;
use App\Support\MemberTagsOfMembers;
use App\Support\NextPrograms;
use App\Support\NoAccess;
use App\Support\OidcEntitlements;
use App\Support\OwnershipOffers;
use App\Support\PlanGate;
use App\Support\PublicCommunity;
use App\Support\RunningPrograms;
use App\Support\SpaceTree;
use App\Support\UpcomingEvents;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Response;
use Laravel\Jetstream\Jetstream;
use Laravel\Jetstream\RedirectsActions;

class CommunityController extends Controller
{
    use RedirectsActions;

    // The details page lists the owner, the admins and the moderators: more than this is not a team, it is a directory
    private const int MAX_TEAM_MEMBERS = 50;

    /**
     * Show the community screen.
     */
    public function show(Request $request, string $slug): Response
    {
        $community = Community::where('slug', $slug)->firstOrFail();

        // Someone who is not a member (a visitor, a signed-in outsider) gets the public page, or nothing (#1485)
        if (! PublicCommunity::isMember($request->user(), $community)) {
            return $this->showPublic($request, $community);
        }

        Gate::authorize('view', $community);

        $spaceGroups = SpaceTree::for($community, $request->user());

        // Recent resources: only from the resources spaces that the member can see (ADR 0015)
        $resourcesSpaceIds = $spaceGroups
            ->flatMap(fn (SpaceGroup $group) => $group->spaces)
            ->filter(fn (Space $space) => $space->type === KnowiiSpaceType::Resources)
            ->map(fn (Space $space) => $space->id)
            ->values()
            ->all();
        $recentResources = $community->recentResources($resourcesSpaceIds);
        // "Next events" (#1514): the first upcoming events of the events spaces of the navigation of the member
        $nextEvents = UpcomingEvents::next($community, $request->user(), $spaceGroups);
        // The authors of the page, with one query (#1586)
        AuthorLinks::preload($request, [...$recentResources, ...$nextEvents]);

        // Disable wrapping for the data we return to the frontend from this controller
        // This lets us use the API Resources classes without the wrapping that is normally applied
        JsonResource::withoutWrapping();

        // Two props ask for the card of the programs: it is read when the first one asks
        $known = null;
        $card = static function () use (&$known, $request, $community): ?array {
            $user = $request->user();

            return $known ??= $user instanceof User ? RunningPrograms::home($user, $community) : null;
        };

        $permissions = $this->getCommunityPermissions($community);

        // Two props ask for the next step too
        $step = null;
        $nextStep = static function () use (&$step, $request, $community): ?string {
            $user = $request->user();

            // An empty text: it was read, and there is none
            return ($step ??= ($user instanceof User ? CommunityNextStep::of($user, $community)?->value : null) ?? '') ?: null;
        };
        // A plan can have no space at all: its words then stand in the place of the first one (#1910). A community that has a space reads
        // them where it adds one, so its home counts nothing
        $gates = array_map(
            static fn (Closure $closed): Closure => static fn (): ?array => $nextStep() === KnowiiCommunityNextStep::FirstSpace->value ? $closed() : null,
            $permissions['canManageSpaces'] ? PlanGate::closed($community, $request->user(), KnowiiPlanGate::Spaces) : [],
        );

        // WARNING: The props passed here must remain aligned with the props expected by the page
        return Jetstream::inertia()->render($request, 'Communities/Show', [
            // WARNING: The props passed here must remain aligned with the props expected by the page
            'community' => $community->loadCount('users')->toResource()->withLargeFields(),

            'recentResources' => $recentResources->toResourceCollection(),
            // The answers of the member and the places load once for the list (#1515)
            'nextEvents' => EventAnswers::forList($nextEvents, $request->user(), $community, static fn (): array => $nextEvents->toResourceCollection()->resolve($request)),
            'spaceGroups' => SpaceTree::forNavigation($community, $request->user(), $request),
            // The owner asks this person to become the owner (#1910), or null
            'ownershipOffer' => static fn (): ?OwnershipOfferResource => ($offer = self::ownershipOffer($request, $community)) !== null && $offer->user_id === $request->user()?->id ? OwnershipOfferResource::make($offer) : null,
            // What this person can do first here (#1575), or null
            'nextStep' => $nextStep,
            ...$gates,
            // The open "Getting started" card of the member, or null (#1398). A closure: a reload of other props neither
            // reads the steps nor finishes the card
            'gettingStarted' => static fn (): ?GettingStartedResource => self::gettingStarted($request, static fn (User $user): ?GettingStartedCard => app(UpdatesGettingStarted::class)->showOnPage($user, $community)),

            // The program that the member goes on with, or null (#1864): their own progress. A closure, as the card before
            'runningProgram' => static fn (): ?UserProgramResource => ($program = $card()['running'] ?? null) === null ? null : UserProgramResource::make($program),
            // The places that somebody keeps for the member here, and the cohort of each of their programs (#2063)
            'cohorts' => static fn (): array => ($user = $request->user()) === null ? [] : CohortPages::ofPerson($user, $community)->toResourceCollection(UserCohortResource::class)->resolve($request),
            // When none runs: the program that the member completed, and the one that comes next, or the others that they can start (#1868), or null
            'afterProgram' => static fn (): ?array => ($after = $card()['after'] ?? null) === null ? null : [
                'completed' => $after['completed']->only(['cuid', 'title']),
                'next' => $after['next'] === null ? null : NextProgramResource::make($after['next']),
                'other_programs' => NextPrograms::othersInWords($after['others']),
            ],

            'permissions' => $permissions,
        ]);
    }

    /**
     * The "Getting started" card of the current member for a page (#1398, ADR 0083), or null
     *
     * @param  Closure(User): ?GettingStartedCard  $read
     */
    private static function gettingStarted(Request $request, Closure $read): ?GettingStartedResource
    {
        $user = $request->user();
        $card = $user instanceof User ? $read($user) : null;

        return $card === null ? null : GettingStartedResource::make($card);
    }

    /**
     * The public page of a community (#1485, ADR 0044), for a visitor and for a signed-in person who is not a member. It
     * exists only when the community has a public space that is not a chat space: any other community answers 404 to a
     * visitor (the sign-in page) and 403 to an outsider, with the page without access (#1561), which has "Join" for a public and open
     * community (#1910). Its props
     * are cut here, on the server: the community without its member count, rights and settings, the public spaces without
     * any chat space, the newest public posts, the next events of the public events spaces. No team, no member list, no
     * permission.
     */
    private function showPublic(Request $request, Community $community): Response
    {
        NoAccess::ensurePublicPage($request, $community);
        $nextEvents = UpcomingEvents::next($community, $request->user());

        JsonResource::withoutWrapping();

        // WARNING: The props passed here must remain aligned with the props expected by Pages/Communities/Public.tsx
        return Jetstream::inertia()->render($request, 'Communities/Public', [
            'community' => $community->toResource(),
            'spaceGroups' => PublicCommunity::tree($community, $request->user())->toResourceCollection(),
            'newestPosts' => PublicCommunity::newestPosts($community)->toResourceCollection(NewestPostResource::class),
            // "Next events" (#1514): the first upcoming events of the public events spaces. The resource cuts the meeting
            // address and the place for a reader who is not a member
            'nextEvents' => EventAnswers::forList($nextEvents, $request->user(), $community, static fn (): array => $nextEvents->toResourceCollection()->resolve($request)),
        ]);
    }

    /**
     * The details page of a community (#1135): what it is, its team, what moderators can do, and the controls of the
     * current user. Same access as the community page.
     */
    public function about(Request $request, string $slug): Response
    {
        $community = Community::where('slug', $slug)->firstOrFail();

        NoAccess::authorizeView($request, $community, $community, KnowiiNoAccessKind::Community);

        JsonResource::withoutWrapping();

        // WARNING: The props passed here must remain aligned with the props expected by Pages/Communities/About.tsx
        return Jetstream::inertia()->render($request, 'Communities/About', [
            'community' => $community->loadCount('users')->toResource()->withLargeFields(),
            'spaceGroups' => SpaceTree::forNavigation($community, $request->user(), $request),
            'team' => $this->team($request, $community)->toResourceCollection(MemberWithRoleResource::class),
            'permissions' => $this->getCommunityPermissions($community),
            'currentRole' => $this->currentRole($request, $community),
            // Who asks the reader to become the owner (#1910), or null: the question ends with a leave
            'askedToOwnBy' => static fn (): ?string => ($offer = self::ownershipOffer($request, $community)) !== null && $offer->user_id === $request->user()?->id ? $offer->owner->name : null,
            // Whether a person who leaves can come back by themselves (#1910)
            ...JoinDoor::placesAfterALeave($community, $request->user()),
            // "Your access": the access groups of the reader, and why they have each one (#1452). Only their own
            'access' => static fn (): array => ($user = $request->user()) === null ? [] : AccessReasonFor::own($user, $community),
            // The "Getting started" card that the member hid, to show it again; null for any other state or reader (#1398)
            'gettingStarted' => static fn (): ?GettingStartedResource => self::gettingStarted($request, static fn (User $user): ?GettingStartedCard => GettingStarted::hiddenIn($user, $community)),
        ]);
    }

    /**
     * The owner, the admins and the moderators, each with the member tags that the reader may see (#1389, ADR 0060)
     *
     * @return Collection<int, User>
     */
    private function team(Request $request, Community $community): Collection
    {
        $team = CommunityMemberQuery::team($community)->limit(self::MAX_TEAM_MEMBERS)->get();
        MemberTagsOfMembers::attach($community, $team, $request->user());

        return $team;
    }

    /**
     * Show the community settings screen.
     */
    public function settings(Request $request, string $slug): Response
    {
        $community = (new Community)->where('slug', $slug)->firstOrFail();

        // Owner and admins; moderators see the parts that their rights open: spaces (#1240), members (#1242)
        abort_unless(Gate::any(['manage', 'manageSpaces', 'addCommunityMember'], $community), 403);

        // Disable wrapping for the data we return to the frontend from this controller
        // This lets us use the API Resources classes without the wrapping that is normally applied
        JsonResource::withoutWrapping();

        // WARNING: The props passed here must remain aligned with the props expected by the page
        $permissions = $this->getCommunityPermissions($community);

        return Jetstream::inertia()->render($request, 'Communities/Settings', [
            // WARNING: The props passed here must remain aligned with the props expected by the page
            'community' => $community->toResource()->withLargeFields(),
            'spaceGroups' => SpaceTree::for($community, $request->user())->toResourceCollection(),

            'permissions' => [
                ...$permissions,
                // The removal of a member because of what they wrote is a decision (#1394): the people of the queue. Only this
                // page has the dialog: the other pages do not pay the query
                'canRemoveMembersForContent' => $permissions['canRemoveCommunityMembers'] && Gate::check('viewAny', [ModerationCase::class, $community]),
            ],
            // The member management screen offers only the roles below this one (#1242)
            'currentRole' => $this->currentRole($request, $community),
            // How the last question of the owner ended: a no, or no answer (#1910). Null after a yes, while one is open, and for everybody else
            'endedOwnershipOffer' => static fn (): ?array => $permissions['canTransferOwnership'] ? self::endedOwnershipOffer($request, $community) : null,
            // The question of the owner to a member that is still open (#1910), or null
            'ownershipOffer' => static fn (): ?OwnershipOfferResource => $permissions['canTransferOwnership'] && ($offer = self::ownershipOffer($request, $community)) !== null ? OwnershipOfferResource::make($offer) : null,
            ...PlanGate::closed($community, $request->user(), KnowiiPlanGate::Private, KnowiiPlanGate::Invitation, KnowiiPlanGate::Spaces, KnowiiPlanGate::Members, KnowiiPlanGate::Team),
        ]);
    }

    /**
     * WARNING: aligned with EndedOwnershipOffer (community.schema.ts)
     *
     * @return ?array{member: ?string, said_no: bool}
     */
    private static function endedOwnershipOffer(Request $request, Community $community): ?array
    {
        $user = $request->user();
        $offer = $user instanceof User ? OwnershipOffers::ended($user, $community) : null;

        return $offer === null ? null : ['member' => $offer->member?->name, 'said_no' => $offer->said_no];
    }

    private static function ownershipOffer(Request $request, Community $community): ?OwnershipOffer
    {
        $user = $request->user();

        return $user instanceof User ? OwnershipOffers::for($user, $community) : null;
    }

    /**
     * The role of the current user in the community: owner, admin, moderator or member.
     */
    private function currentRole(Request $request, Community $community): string
    {
        /** @var User $user */
        $user = $request->user();

        return CommunityRoles::roleName($user, $community) ?? 'member';
    }

    /**
     * Get the permissions for a community.
     *
     *
     * @return array<string,bool>
     */
    private function getCommunityPermissions(Community $community): array
    {
        $user = request()->user();
        if (! $user instanceof User) {
            return $this->permissionsOf($community);
        }

        // The admin status of the user is read once for the many checks below (each one asks whether the user is an admin)
        return CommunityRoles::withKnownAdmins($community, [$user->id], fn (): array => $this->permissionsOf($community));
    }

    /**
     * @return array<string,bool>
     */
    private function permissionsOf(Community $community): array
    {
        // A personal community is for one person: nothing about other people. Here and not in the policy, because the
        // actions say why they refuse (#1575)
        $shared = $community->visibility !== KnowiiCommunityVisibility::Personal;

        // WARNING: The props passed here must remain aligned with the props defined in community.schema.ts
        return [
            'canManageCommunity' => Gate::check('manage', $community),
            'canManageSpaces' => Gate::check('manageSpaces', $community),
            'canManageModeratorPermissions' => $shared && Gate::check('manageModeratorPermissions', $community),
            'canManageJoinPolicy' => Gate::check('manageJoinPolicy', $community),
            // Owner and admins, in a shared community (#1391, ADR 0062)
            'canManageInviteLinks' => $shared && Gate::check('manageInviteLinks', $community),
            // Owner and admins, in a shared community: nobody joins a personal one (#1398, ADR 0083)
            'canManageOnboarding' => $shared && Gate::check('manageOnboarding', $community),
            // Owner and admins (#1909)
            'canViewStorage' => Gate::check('viewStorage', $community),
            'canManageIndexing' => Gate::check('manageIndexing', $community),
            'canUpdateCommunity' => Gate::check('update', $community),
            'canDeleteCommunity' => Gate::check('delete', $community),
            'canTransferOwnership' => $shared && Gate::check('transferOwnership', $community),

            'canAddCommunityMembers' => $shared && Gate::check('addCommunityMember', $community),
            'canUpdateCommunityMembers' => $shared && Gate::check('updateCommunityMember', $community),
            'canRemoveCommunityMembers' => $shared && Gate::check('removeCommunityMember', $community),

            'canManageAccessGroups' => $shared && Gate::check('manageAccessGroups', $community),
            'canManageAccessGroupMembers' => $shared && Gate::check('manageAccessGroupMembers', $community),
            'canViewAccessGroups' => $shared && Gate::check('viewAccessGroups', $community),
            // Member tags (#1389, ADR 0060): the owner and the admins define them, the people who manage members put them on members
            'canManageMemberTags' => $shared && Gate::check('manageMemberTags', $community),
            'canAssignMemberTags' => $shared && Gate::check('assignMemberTags', $community),
            'canViewMemberTags' => $shared && Gate::check('viewMemberTags', $community),
            // The entitlement keys that give an access group (#1386, ADR 0047): a listed community, and the people who manage the groups
            'canManageEntitlementRules' => $shared && OidcEntitlements::allows($community) && Gate::check('manageAccessGroups', $community),
            // Owner and admins, on an instance with plans (#1910). For everybody else the key is not there: it would say that there are some
            ...Features::exists(KnowiiFeature::Plans) && Gate::check('viewPlan', $community) ? ['canViewPlan' => true] : [],
        ];
    }
}
