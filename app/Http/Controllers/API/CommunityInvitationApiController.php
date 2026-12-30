<?php

namespace App\Http\Controllers\API;

use App\Constants;
use App\Contracts\CommunityMembers\CancelsCommunityInvitations;
use App\Contracts\CommunityMembers\InvitesCommunityMembers;
use App\Http\Controllers\Controller;
use App\Models\Community;
use App\Models\CommunityInvitation;
use App\Models\User;
use App\Support\InvitationGrants;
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
 * Invitations to a community (#1242): an email address with a role, accepted from the signed link of the email.
 * Changes are delegated to the actions (ADR 0006).
 */
class CommunityInvitationApiController extends Controller
{
    use ApiResponses;

    /**
     * List the pending invitations, newest first (owner, admins, moderators with the "manage members" right), with the
     * access groups and the member tags that each gives at the join.
     */
    #[QueryParameter('limit', description: 'Number of invitations (default 10, maximum 1000)', type: 'int', example: 10)]
    #[QueryParameter('offset', description: 'Number of invitations to skip', type: 'int', example: 0)]
    final public function index(Request $request, Community $community): JsonResponse
    {
        Gate::authorize('addCommunityMember', $community);

        $page = Pagination::fromRequest($request, Constants::PAGINATION_DEFAULT_LIMIT, Constants::MAX_INVITATIONS_PAGE_LIMIT)
            ->apply($community->communityInvitations()->latest()->latest('id'));
        $reader = $request->user();
        InvitationGrants::loadFor($page['items'], $community, $reader instanceof User ? $reader : null);

        return self::success('Invitations', $page['metadata'], $page['items']->toResourceCollection());
    }

    /**
     * Invite an email address with a role lower than the role of the caller, and send the invitation email. Inviting
     * the same address again replaces its invitation. The invitation can carry access groups (with the "manage the
     * members of access groups" right, and `groups:write` for a token) and member tags (with the "assign member tags"
     * right, and `member-tags:write` for a token): the person gets them when they accept it. A personal community
     * invites nobody. On an instance with plans, an invitation for an admin or a moderator needs a free place in the team of the plan
     * (#1910): without one, the answer is a 403 with `metadata.reason` `limit_reached`. An invitation that waits takes no place, and a person
     * who accepts it when the team is full joins as a member. An account, a community and the instance send at most a number of invitation mails a day (1000
     * by default): past a daily cap, 422 with the time from when it works again. While the instance holds its mail, an
     * invitation is refused: 422 with the time from when it works again.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('email', description: 'Email address of the person to invite', required: true, type: 'string', format: 'email', example: 'grace@example.com')]
    #[BodyParameter('role', description: 'admin, moderator or member: lower than the role of the caller', required: true, type: 'string', example: 'member')]
    #[BodyParameter('access_groups', description: 'Cuids of access groups of the community that the person gets at the join (at most 50, a duplicate counts once)', required: false, type: 'array<string>', example: ['clx8ag0000000paid000000'])]
    #[BodyParameter('access_days', description: 'For how many days the person gets the access groups after the join (1 to 365), until the end of the last day in their time zone. Null: no end. It needs an access group. A person gets one length for each group: a second one gives nothing', required: false, type: 'int|null', example: 30)]
    #[BodyParameter('member_tags', description: 'Cuids of member tags of the community that the person gets at the join (at most 20, a duplicate counts once)', required: false, type: 'array<string>', example: ['clx8mt0000000found00000'])]
    #[OpenApiResponse(403, 'A person without the right to invite, or to give this role, these access groups or these tags, or a token without the abilities that they need. Or the plan of the community has no free place in the team, for an invitation of an admin or a moderator: `metadata.reason` is then `limit_reached`, `errors.role` has the same words, and no email goes out. The owner and the admins (a token needs `communities:read` too) also get `limit` (`team`), `used`, `most`, the smallest `plan` that has a place for one more, or null, and `plan_url` when there is one', type: 'array{message: string, errors?: array{role: list<string>}, metadata: array{reason: "limit_reached", limit?: "team", used?: int, most?: int, plan?: string|null, plan_url?: string}|null}')]
    final public function store(Request $request, Community $community): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        $invitation = app(InvitesCommunityMembers::class)->invite($user, $community, $request->only(['email', 'role', 'access_groups', 'access_days', 'member_tags']));
        InvitationGrants::loadFor([$invitation], $community, $user);

        return self::created($invitation->toResource(), 'Invitation sent');
    }

    /**
     * Cancel a pending invitation: its link stops working.
     *
     * @throws AuthenticationException
     */
    final public function destroy(Request $request, Community $community, CommunityInvitation $communityInvitation): Response
    {
        app(CancelsCommunityInvitations::class)->cancel($request->user() ?? throw new AuthenticationException, $community, $communityInvitation);

        return self::deleted();
    }
}
