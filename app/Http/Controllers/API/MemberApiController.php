<?php

namespace App\Http\Controllers\API;

use App\Contracts\CommunityMembers\JoinsCommunities;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Contracts\CommunityMembers\UpdatesCommunityMemberRoles;
use App\Enums\KnowiiMemberSort;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Resources\MemberWithRoleResource;
use App\Models\Community;
use App\Models\User;
use App\Support\AccessReasonFor;
use App\Support\CommunityMemberQuery;
use App\Support\Landing;
use App\Support\MemberTagsOfMembers;
use App\Support\Pagination;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Members of a community: the list with roles and the mention autocomplete (#1177), role changes and removals
 * (#1242, role hierarchy of ADR 0017). Changes are delegated to the actions (ADR 0006).
 */
class MemberApiController extends Controller
{
    use ApiResponses;

    /**
     * List the members of the community with their role. Without `sort`: owner first, then admins, moderators and
     * members. With a query: the members for whom each word of it starts a word of the username or of the name,
     * without the capitals and the accents (`soren` finds `Søren`, `obrien` finds `O'Brien`). Each entry holds the
     * member tags that the caller may see (`tags`, by name): every tag for the people who manage the members, the tags
     * that the managers show to the members for another member. The list leaves out the members who chose to hide from
     * it (#1466), except the owner, the admins, the moderators and the caller; the people who manage the members get
     * everyone. `in_member_list` tells whether the other members find the person in the list. Limited per minute.
     */
    #[QueryParameter('query', description: 'One or more words, in any order: each one is the beginning of a word of the username or of the name. Capitals and accents do not count. The server keeps the first 100 characters. Empty: every member. Only signs, as %: nobody', type: 'string', example: 'ada')]
    #[QueryParameter('sort', description: 'The order. role: owner, admins, moderators, members, each by username. name: the name from A to Z. newest: the date of joining, the newest first. Any other value: role', type: "'role'|'name'|'newest'", default: 'role', example: 'name')]
    #[QueryParameter('limit', description: 'Number of members (default 10, maximum 100)', type: 'int', example: 20)]
    #[QueryParameter('offset', description: 'Number of members to skip', type: 'int', example: 0)]
    final public function index(Request $request, Community $community): JsonResponse
    {
        Gate::authorize('view', $community);

        // A value that is not a text (`?query[]=a`, `?sort[]=name`) counts as no value
        $query = $request->query('query');
        $sort = $request->query('sort');
        $query = CommunityMemberQuery::searchText(is_string($query) ? $query : '');
        $sort = KnowiiMemberSort::forApi(is_string($sort) ? $sort : null);
        $page = Pagination::fromRequest($request)->apply(CommunityMemberQuery::for($community, $request->user() ?? throw new AuthenticationException, $query, $sort));
        // One query for the tags of the whole page (#1389, ADR 0060)
        MemberTagsOfMembers::attach($community, $page['items'], $request->user());

        return self::success('Members', $page['metadata'], $page['items']->toResourceCollection(MemberWithRoleResource::class));
    }

    /**
     * Change the role of a member (owner, admins, moderators with the "manage members" right). Nobody changes the
     * owner; only the owner makes or changes admins; nobody acts on a member with their own role or a higher one. On an instance with
     * plans, a member who becomes an admin or a moderator needs a free place in the team of the plan (#1910): without one, the answer is a
     * 403 with `metadata.reason` `limit_reached`, and the member keeps the role.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('role', description: 'admin, moderator or member: lower than the role of the caller', required: true, type: 'string', example: 'moderator')]
    #[OpenApiResponse(403, 'A person without the right to give this role, or to change the role of this member, or a token without the ability `communities:write`. Or the plan of the community has no free place in the team, for a member who becomes an admin or a moderator: `metadata.reason` is then `limit_reached`, and `errors.role` has the same words. The owner and the admins (a token needs `communities:read` too) also get `limit` (`team`), `used`, `most`, the smallest `plan` that has a place for one more, or null, and `plan_url` when there is one. Everybody keeps the role', type: 'array{message: string, errors?: array{role: list<string>}, metadata: array{reason: "limit_reached", limit?: "team", used?: int, most?: int, plan?: string|null, plan_url?: string}|null}')]
    final public function update(Request $request, Community $community, string $member): JsonResponse
    {
        $caller = $request->user() ?? throw new AuthenticationException;
        app(UpdatesCommunityMemberRoles::class)->update($caller, $community, $member, $request->only(['role']));

        // The caller manages the members, so the member is in the list that the caller reads (#1466)
        /** @var User $updated */
        $updated = CommunityMemberQuery::for($community, $caller)->where('users.cuid', $member)->firstOrFail();
        MemberTagsOfMembers::attach($community, [$updated], $request->user());

        return self::success('Role changed', null, $updated->toResource(MemberWithRoleResource::class));
    }

    /**
     * Remove a member from the community, within the same role hierarchy. What they wrote stays. When you remove them
     * because of what they wrote or of their profile, give `ground` and `note`: the member reads both in "Decisions about your
     * content", without your name. It needs the
     * right "delete content" too (422). Without `ground`, the removal is for another reason and the member gets no statement.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('ground', description: 'The rule that the member broke with what they wrote or with their profile: policy_illegal, policy_harassment, policy_minors, policy_personal_data, policy_impersonation, policy_spam, policy_malware, policy_rights or community_rules. Leave it out for a removal for another reason', required: false, type: 'string', example: 'policy_harassment')]
    #[BodyParameter('note', description: 'What they wrote, or what in their profile breaks the rule (up to 1,000 characters). The removed member reads it. Always required with ground', required: false, type: 'string', example: 'Insults in three comments on Monday.')]
    final public function destroy(Request $request, Community $community, string $member): Response
    {
        app(RemovesCommunityMembers::class)->remove($request->user() ?? throw new AuthenticationException, $community, $member, $request->only(['ground', 'note']));

        return self::deleted();
    }

    /**
     * Join an open community by yourself, as a member (#1486, ADR 0044). The community must be open (`join_policy`), and
     * your email address verified. You must not be a member yet, and no manager must have removed you: ask the team for an
     * invitation then. Joining gives the access groups that the managers marked for every new member (#1398), and no
     * other group by itself. On an instance with plans, the plan of the community needs a free place (#1910): without one, the answer is a
     * 403 with `metadata.reason` `limit_reached`, and `is_full` of the community says it before. During a pause of the joins, it is a 422 with `metadata.reason` `joins_paused` and
     * `metadata.until`, and `joins_paused_until` of the community says it before. An address that is not verified is a 403 too. A community that is not open, or a manager who removed you, is a 422 with a message. When you are a member already, the 422 has
     * `metadata.landing` too (#1883). Returns the community as a
     * member sees it, `metadata.hidden_from_member_list`: whether the join hid you from the member lists, because an
     * invitation of your address carried that choice (#1396), and `metadata.landing`: the path of the page to open after
     * the join (#1398). That page is `from` when it is a page in a space of this community (not a link space) that you
     * now read, or the page of a program of this community that you now see (#1883), or the search or the members of this community with a question (`?query=`), else the landing space that the managers chose when you read it, else the community home. A `from` that
     * is not a string or that is longer than 2048 characters gives a 400, and nothing changes. Limited per minute.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('from', description: 'The path of the page where you pressed "Join" (optional, at most 2048 characters). When it is a page in a space of this community (not a link space) that you read after the join, or the page of a program of this community that you see after the join (/community/my-community/program/first-steps), metadata.landing is that page. The search and the members of this community come back with their question (/community/my-community/search?query=notes). For any other program, also one that does not exist, metadata.landing is the landing space or the community home', required: false, example: '/community/my-community/space/general/post/hello')]
    #[OpenApiResponse(403, 'An email address that is not verified, or a token without the ability `communities:write`. Or the plan of the community has no free place: `metadata.reason` is then `limit_reached`. The answer gives no number', type: 'array{message: string, metadata: array{reason: "limit_reached"}|null}')]
    #[OpenApiResponse(422, 'You are a member already (`metadata.landing` is then the page to open), the community is not open, or a manager removed you. Or nobody new can join until `metadata.until`: `metadata.reason` is then `joins_paused`', type: 'array{message: string, metadata: array{reason: "joins_paused", until: string}|array{landing: string}|null}')]
    final public function join(Request $request, Community $community): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        // Read before the join: a refused request writes nothing
        $input = $request->validate(['from' => ['nullable', 'string', 'max:'.Landing::MAX_LENGTH]]);
        $from = is_string($input['from'] ?? null) ? $input['from'] : null;

        $wasShown = $user->showsInMemberList();
        try {
            $joined = app(JoinsCommunities::class)->join($user, $community);
        } catch (BusinessException $refusal) {
            // The answer of a join can get lost, and the person presses "Join" again: they get the page to open too
            if (! $user->unsetRelation('communities')->belongsToCommunity($community)) {
                throw $refusal;
            }
            throw new BusinessException($refusal->getMessage(), 0, $refusal, [], ['landing' => Landing::afterJoin($user, $community, $from)]);
        }

        return self::created($joined->loadCount('users')->toResource()->withLargeFields(), 'Community joined', [
            'hidden_from_member_list' => $wasShown && ! $user->showsInMemberList(),
            'landing' => Landing::afterJoin($user, $joined, $from),
        ]);
    }

    /**
     * The access groups of the current member in this community, by name, and why they have each one (#1452). Only their own.
     *
     * Each line has the `group` (`cuid`, `name`) and its `reasons` that hold now, with the fields of the member list of a group.
     * A person keeps a group while one of its reasons holds. `granted_by` names who invited them; it is null for a group that a
     * manager gave, and `invite_link` is always null. `removable` is always false: a person cannot end their own reasons, they
     * leave the community. `once` is true for an access for a number of days that did not end: a person gets it once, so it does
     * not come back after they leave the community and join again. Members only (403).
     *
     * @throws AuthenticationException
     */
    final public function access(Request $request, Community $community): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        Gate::authorize('view', $community);

        return self::successList('Your access', AccessReasonFor::own($user, $community));
    }

    /**
     * Leave the community: the current member removes their own membership (#1338). They leave its access groups and
     * lose their course progress; what they wrote stays. The owner gets a 422: they ask a member to become the owner first.
     *
     * @throws AuthenticationException
     */
    final public function leave(Request $request, Community $community): Response
    {
        app(LeavesCommunities::class)->leave($request->user() ?? throw new AuthenticationException, $community);

        return self::deleted();
    }
}
