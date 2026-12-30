<?php

namespace App\Http\Controllers\API;

use App\Contracts\InviteLinks\JoinsCommunitiesThroughInviteLinks;
use App\Exceptions\InviteLinkUnusableException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\InviteLinks;
use App\Support\InviteLinkTexts;
use App\Support\JoinDoor;
use App\Support\Landing;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The person who opens an invite link (#1391, ADR 0062): what the link opens, and the join. The token is the one of the
 * address of the link. A link that does not work (an unknown token, a link that is off, ended, full or deleted, or a link
 * of a personal community) gives one 404 with one message, so a person learns nothing about it. The answers never hold
 * the name of the link, its groups, its tags, its counts or its end.
 */
class InviteLinkJoinApiController extends Controller
{
    use ApiResponses;

    /**
     * Read what an invite link opens: the community (its public shape, or the shape of a member for a member) and the state
     * of the caller: `join` (the caller can join), `member` (the caller is a member already) or `blocked` (a manager
     * removed the caller: a link does not bring them back). `is_full` is there, and true, when the caller could join and the plan of the
     * community has no free place (#1910). During a pause of the joins, `joins_paused_until` is there in its place, with the end. Limited
     * per minute.
     *
     * @throws AuthenticationException
     */
    final public function show(Request $request, string $inviteLinkToken): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        $link = InviteLinks::usable($inviteLinkToken);
        if ($link === null) {
            return self::notFoundIssue(InviteLinkTexts::UNUSABLE);
        }

        return self::success('Invite link', null, [
            'community' => $link->community->toResource(),
            'state' => InviteLinks::stateFor($user, $link->community)->value,
            ...JoinDoor::places($link->community, $user),
        ]);
    }

    /**
     * Join the community of an invite link, as a member, with the access groups and the member tags of the link. The email
     * address of the caller must be verified. A member gets a 422 "You are already a member of this community" and a
     * person whom a manager removed a 422 with the text of the block: nothing changes for them. When the plan of the community has no free
     * place (#1910), the answer is a 403 with `metadata.reason` `limit_reached`, and the use of the link is not counted. During a pause of the
     * joins, it is a 422 with `metadata.reason` `joins_paused` and `metadata.until`. Returns the community as a
     * member sees it, `metadata.hidden_from_member_list`: whether the join hid the caller from the member lists,
     * because an invitation of their address carried that choice (#1396), and `metadata.landing`: the path of the page to
     * open after the join, the landing space that the managers chose when the caller reads it, else the community home
     * (#1398). `metadata.had_access`: the access groups of the link that gave nothing, because the caller had them for a number
     * of days before (#1452), each with its `group`, its `state` (`holds` or `had`) and `at`, the end. Limited per minute.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, 'An email address that is not verified, or a token without the ability `communities:write`. Or the plan of the community has no free place: `metadata.reason` is then `limit_reached`. The answer gives no number', type: 'array{message: string, metadata: array{reason: "limit_reached"}|null}')]
    #[OpenApiResponse(422, 'The caller is a member already, or a manager removed them. Or nobody new can join until `metadata.until`: `metadata.reason` is then `joins_paused`', type: 'array{message: string, metadata: array{reason: "joins_paused", until: string}|null}')]
    final public function join(Request $request, string $inviteLinkToken): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        $wasShown = $user->showsInMemberList();
        try {
            $joined = app(JoinsCommunitiesThroughInviteLinks::class)->join($user, $inviteLinkToken);
        } catch (InviteLinkUnusableException) {
            return self::notFoundIssue(InviteLinkTexts::UNUSABLE);
        }

        $community = $joined->community;

        return self::created($community->loadCount('users')->toResource()->withLargeFields(), 'Community joined', [
            'hidden_from_member_list' => $wasShown && ! $user->showsInMemberList(),
            'landing' => Landing::afterJoin($user, $community),
            'had_access' => $joined->hadAccess,
        ]);
    }
}
