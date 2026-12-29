<?php

namespace App\Http\Controllers\API;

use App\Actions\AccessGroups\AccessDateRules;
use App\Contracts\AccessGroups\AddsAccessGroupMembers;
use App\Contracts\AccessGroups\CreatesAccessGroups;
use App\Contracts\AccessGroups\DeletesAccessGroups;
use App\Contracts\AccessGroups\RemovesAccessGroupMembers;
use App\Contracts\AccessGroups\SetsAccessGroupRules;
use App\Contracts\AccessGroups\SetsAccessGroupSpaceGroups;
use App\Contracts\AccessGroups\UpdatesAccessGroups;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiProgramState;
use App\Http\Controllers\Controller;
use App\Http\Resources\AccessGroupMembershipResource;
use App\Http\Resources\AuthorResource;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\Program;
use App\Models\User;
use App\Support\AccessReasonFor;
use App\Support\Features;
use App\Support\InvitationGrants;
use App\Support\OidcEntitlements;
use App\Support\Pagination;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Access groups (#1241, ADR 0025): named groups of members that open the spaces with the "groups" visibility. The
 * owner and the admins manage the groups; moderators with the "manage members" right add and remove their members.
 * Another system (the external account service, a payment tool) keeps a group in step with a token that has
 * groups:write. Changes are delegated to the actions (ADR 0006).
 */
class AccessGroupApiController extends Controller
{
    use ApiResponses;

    /**
     * List the access groups of the community, by name, with their member and space counts.
     *
     * `programs` holds the programs that the people of the group can start (`cuid`, `title`, `slug`, `state`), for the people who
     * write the programs only, and for a token with `programs:read`. `has_another_group` says whether another group can start the
     * program too. An archived program is not in it: nobody can start it. After the delete of the group, the programs stay, and nobody new can start one that has no other group.
     *
     * @throws AuthenticationException
     */
    final public function index(Request $request, Community $community): JsonResponse
    {
        Gate::authorize('viewAccessGroups', $community);

        $user = $request->user() ?? throw new AuthenticationException;
        $showsPrograms = Features::exists(KnowiiFeature::Programs) && Gate::allows('manage', [Program::class, $community]) && InvitationGrants::tokenAllows($user, 'programs:read');

        $groups = $community->accessGroups()->withCount(['members', 'spaces', 'spaceGroups'])->with('spaceGroups')->orderBy('name')
            // The keys that give a group are for the people who manage the groups, in a community that may use rules (#1386, ADR 0047)
            ->when(self::showsRules($community), static fn ($query) => $query->with('rules'))
            ->when($showsPrograms, static fn ($query) => $query->with(['programs' => static fn (BelongsToMany $programs) => $programs->withCount('accessGroups')->where('programs.state', '!=', KnowiiProgramState::Archived)->orderBy('position')->orderBy('programs.id')]))
            ->get();

        return self::success('Access groups', null, $groups->toResourceCollection());
    }

    /**
     * Create an access group (owner and admins). A personal community has none: 400 on `community`.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('name', description: 'Name of the group (2 to 64 characters), unique in the community', required: true, type: 'string', example: 'Paid members')]
    #[BodyParameter('description', description: 'What the group is for (up to 500 characters)', required: false, type: 'string', example: 'Members with a paid plan')]
    final public function store(Request $request, Community $community): JsonResponse
    {
        $group = app(CreatesAccessGroups::class)->create($request->user() ?? throw new AuthenticationException, $community, $request->only(['name', 'description']));

        return self::created($group->loadCount(['members', 'spaces', 'spaceGroups'])->load(self::relationsFor($community))->toResource(), 'Access group created');
    }

    /**
     * Rename an access group or change its description (owner and admins).
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('name', description: 'Name of the group (2 to 64 characters), unique in the community', required: false, type: 'string', example: 'Paid members')]
    #[BodyParameter('description', description: 'What the group is for (up to 500 characters)', required: false, type: 'string')]
    final public function update(Request $request, Community $community, AccessGroup $accessGroup): JsonResponse
    {
        $group = app(UpdatesAccessGroups::class)->update($request->user() ?? throw new AuthenticationException, $accessGroup, $request->only(['name', 'description']));

        return self::success('Access group updated', null, $group->loadCount(['members', 'spaces', 'spaceGroups'])->load(self::relationsFor($community))->toResource());
    }

    /**
     * Delete an access group (owner and admins). Its members lose the spaces that only it opened.
     *
     * @throws AuthenticationException
     */
    final public function destroy(Request $request, Community $community, AccessGroup $accessGroup): Response
    {
        app(DeletesAccessGroups::class)->delete($request->user() ?? throw new AuthenticationException, $accessGroup);

        return self::deleted();
    }

    /**
     * List the members of an access group, by name, each with why they are in it (#1452).
     *
     * `ends_at` is the end of the access: the latest end of the reasons that hold, null while one of them has no end. With
     * `ends_before`, only the people whose access ends before that moment, the first end first. `reads_every_space`: the owner
     * and the admins of the community read every space, with or without the group.
     *
     * `reasons` holds the reasons that hold now, and the ones with a later `starts_at`: a person stays in the group while one of them holds. `kind` is `manual` (a
     * manager added them), `invitation`, `invite_link`, `new_member` (the group is one of every new member), `rule` (an
     * entitlement of their account at the sign-in provider gives it: `account` is the name of the provider) or `other`. The
     * fields: `granted_by` (who added or invited them, null when the account is gone), `invite_link`, `starts_at`, `ends_at`
     * (null: no end), `note`, and `removable`: whether `DELETE` ends the reason and `PATCH` of the reason changes its end. `ended_reasons` holds the newest 20 that ended,
     * each with `ended_at` and `ended_by` (null: it ended by itself).
     *
     * The owner and the admins read everything. A moderator reads no name of an invite link, and one `other` with nothing else
     * in place of the `rule` reasons.
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('ends_before', description: 'Only the people whose access ends before this moment (ISO 8601 with its time zone)', type: 'string', format: 'date-time', example: '2027-02-01T00:00:00Z')]
    #[QueryParameter('limit', description: 'Number of members (default 20, maximum 100)', type: 'int', example: 20)]
    #[QueryParameter('offset', description: 'Number of members to skip', type: 'int', example: 0)]
    final public function members(Request $request, Community $community, AccessGroup $accessGroup): JsonResponse
    {
        Gate::authorize('viewAccessGroups', $community);

        $reader = $request->user() ?? throw new AuthenticationException;
        $people = User::query()
            ->join('access_group_members as memberships', 'memberships.user_id', '=', 'users.id')
            ->where('memberships.access_group_id', $accessGroup->id)
            ->select('users.*');
        $endsBefore = AccessDateRules::endsBefore($request);
        if ($endsBefore !== null) {
            $people->joinSub(AccessReasonFor::endsOf($accessGroup, $endsBefore), 'ends', 'ends.user_id', '=', 'users.id')->orderBy('ends.ends_at');
        }
        $page = Pagination::fromRequest($request)->apply($people->orderBy('users.name')->orderBy('users.id'));

        return self::success('Access group members', $page['metadata'], AccessGroupMembershipResource::listFor($reader, $accessGroup, $page['items']));
    }

    /**
     * Add a member of the community to the group, by hand, named by exactly one of member (user cuid), username or email. Adding
     * a member twice changes nothing, so a sync can send the same list again.
     *
     * `ends_at` gives the access an end. A member whom a manager added before gets this end too, also an earlier one, and null
     * takes the end away; without the field, the end stays as it is. `starts_at` in the future: the member comes into the group
     * at that moment, within a minute.
     *
     * With `member` or `username` the answer is the member (200), or a validation error when no member of the community
     * matches. With `email` the answer is always 204 with no body, whether a member of the community has the address or
     * not (nothing is added then): the answer never tells who has an address. Only the owner and the admins add by
     * `email` (a token follows the role of its account): a moderator gets 403 and adds by `member` or `username`. At most
     * 10 adds and removals a minute for each account.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('member', description: 'Cuid of the user', required: false, type: 'string')]
    #[BodyParameter('username', description: 'Username of the member', required: false, type: 'string', example: 'ada-lovelace')]
    #[BodyParameter('email', description: 'Email address of the member (for a sync from another system), for the owner and the admins only: the answer is 204 with no body', required: false, type: 'string', format: 'email', example: 'ada@example.com')]
    #[BodyParameter('starts_at', description: 'The first moment of the access (ISO 8601 with its time zone), at most 10 years from now. Null or a moment that passed: now', required: false, type: 'string|null', format: 'date-time', example: '2027-01-14T17:00:00Z')]
    #[BodyParameter('ends_at', description: 'The last moment of the access (ISO 8601 with its time zone), in the future and at most 10 years from now. Null: no end', required: false, type: 'string|null', format: 'date-time', example: '2027-01-28T22:59:59Z')]
    final public function addMember(Request $request, Community $community, AccessGroup $accessGroup): JsonResponse|Response
    {
        $member = app(AddsAccessGroupMembers::class)->add($request->user() ?? throw new AuthenticationException, $accessGroup, $request->only(['member', 'username', 'email', 'starts_at', 'ends_at']));

        // The selector `email`: one answer, with no member in it
        if ($member === null) {
            return response()->noContent();
        }

        return self::success('Member added to the group', null, $member->toResource(AuthorResource::class));
    }

    /**
     * Remove a member from the group: end the reasons that people of the community gave (`removable`). 204 when the person left
     * the group. A person with another reason, for example an entitlement rule, stays in it: 200, with the member and the
     * `reasons` that stay, as in the list. 404 for a person who is not in the group.
     * At most 10 adds and removals a minute for each account.
     *
     * @throws AuthenticationException
     */
    final public function removeMember(Request $request, Community $community, AccessGroup $accessGroup, string $member): JsonResponse|Response
    {
        $reader = $request->user() ?? throw new AuthenticationException;
        $stays = app(RemovesAccessGroupMembers::class)->remove($reader, $accessGroup, $member);
        if ($stays === null) {
            return self::deleted();
        }

        return self::success('The member stays in the group', null, AccessGroupMembershipResource::forMember($reader, $accessGroup, $stays));
    }

    /**
     * The entitlement keys that give members this group (#1386, ADR 0047): "a member who holds one of these keys at the
     * sign-in provider is in this group". Owner and admins. 404 when the instance has no provider with entitlements, or the
     * community is not one that the operator lists.
     */
    final public function rules(Community $community, AccessGroup $accessGroup): JsonResponse
    {
        Gate::authorize('manageAccessGroups', $community);
        abort_unless(OidcEntitlements::allows($community), 404);

        return self::success('Entitlement rules of the access group', null, ['entitlement_keys' => self::keysOf($accessGroup)]);
    }

    /**
     * Replace the entitlement keys that give members this group (#1386, ADR 0047). Free text, letters, digits, dot, dash and
     * underscore, 100 characters at most, 20 keys at most. An empty list removes every rule. A rule that is added, changed or
     * removed runs the sync for the members of the community in the background. Owner and admins.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('entitlement_keys', description: 'The keys that give the group: replaces the current ones. An empty list removes them all', required: true, type: 'array<string>', example: ['example.paid'])]
    final public function setRules(Request $request, Community $community, AccessGroup $accessGroup): JsonResponse
    {
        $group = app(SetsAccessGroupRules::class)->set($request->user() ?? throw new AuthenticationException, $accessGroup, $request->only(['entitlement_keys']));

        return self::success('Entitlement rules of the access group saved', null, ['entitlement_keys' => self::keysOf($group)]);
    }

    /**
     * @return list<string>
     */
    private static function keysOf(AccessGroup $group): array
    {
        /** @var list<string> $keys */
        $keys = $group->rules()->orderBy('entitlement_key')->pluck('entitlement_key')->values()->all();

        return $keys;
    }

    /**
     * Whether the answer carries the keys of the rules: the feature is on for the community and the caller manages the groups
     */
    private static function showsRules(Community $community): bool
    {
        return OidcEntitlements::allows($community) && Gate::check('manageAccessGroups', $community);
    }

    /**
     * @return list<string>
     */
    private static function relationsFor(Community $community): array
    {
        return self::showsRules($community) ? ['spaceGroups', 'rules'] : ['spaceGroups'];
    }

    /**
     * List the space groups that the group opens whole, in navigation order (#1422, ADR 0041). `position` is only in the
     * answer of a person who manages the spaces of the community.
     */
    final public function spaceGroups(Community $community, AccessGroup $accessGroup): JsonResponse
    {
        Gate::authorize('viewAccessGroups', $community);

        $groups = $accessGroup->spaceGroups()->orderBy('position')->orderBy('space_groups.id')->get();

        return self::success('Space groups of the access group', null, $groups->toResourceCollection());
    }

    /**
     * Replace the space groups that the group opens whole (#1422, ADR 0041). Its members read every space of those
     * space groups that has the groups visibility, the spaces added later included. An empty list removes every link.
     * Owner, admins, and moderators with the manage spaces right.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('space_groups', description: 'Cuids of the space groups of the community: replaces the current ones. An empty list removes them all', required: true, type: 'array<string>', example: ['q8kspacegroupstarthere01'])]
    final public function setSpaceGroups(Request $request, Community $community, AccessGroup $accessGroup): JsonResponse
    {
        $group = app(SetsAccessGroupSpaceGroups::class)->set($request->user() ?? throw new AuthenticationException, $accessGroup, $request->only(['space_groups']));

        return self::success('Space groups of the access group saved', null, $group->spaceGroups()->orderBy('position')->orderBy('space_groups.id')->get()->toResourceCollection());
    }
}
