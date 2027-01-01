<?php

namespace App\Http\Controllers\API;

use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Http\Controllers\Controller;
use App\Models\Community;
use App\Models\User;
use App\Support\OwnershipOffers;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The owner gives a community to a member, who says yes first (#1339, #1910, ADR 0035). The changes are delegated to the action (ADR 0006).
 */
class OwnershipOfferApiController extends Controller
{
    use ApiResponses;

    /**
     * Ask a member of the community to become its owner (owner only, never for a personal community). Nothing changes before the member says
     * yes (`POST .../ownership-offer/acceptance`). The member reads the question on the home of the community, and gets an email about it. The
     * question ends after 7 days, when the member is not in the community any more, and when the owner gets a new password: the owner then
     * gets the notification `ownership_unanswered`. After a yes, the new owner gets `ownership_received`. A community has one open question: a second one gets a 409 until the
     * owner takes the first one back.
     *
     * After the yes, the owner becomes an admin. When the community has a plan whose team has no free place at that moment, and the member is
     * not in the team, the owner becomes a member instead, and only with `accept_member_role: true`. When the team has no free place now, the
     * question needs this field (a 400 on `accept_member_role`).
     *
     * The owner confirms with their password: after 5 wrong passwords in 15 minutes of the tokens of the account together, each token of the
     * account gets a 429 until the 15 minutes are over (`Retry-After`). A session of the web application ends at its fifth wrong password
     * (401). An owner with two-factor authentication sends `code` too: a code of the authenticator app or a recovery code (a 400 on `code`
     * when it is missing or wrong; after 5 wrong codes in a minute or 10 in an hour for the account on every path, every code waits).
     *
     * A member who did not confirm their email address, or who already owns the most shared communities that one account can own here, is
     * refused (422, ADR 0077): the answer does not say which of the two. An account asks 5 times a day (422): the day starts with the first question. 409 when the community got
     * another owner meanwhile. Returns the question.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('member', description: 'The user cuid of the member who is asked', required: true, type: 'string', example: 'tz4a98xxat96iws9zmbrgj3a')]
    #[BodyParameter('password', description: 'The password of the current owner', required: true, type: 'string')]
    #[BodyParameter('code', description: 'The code of the authenticator app or a recovery code of the current owner: required with two-factor authentication', required: false, type: 'string', example: '123456')]
    #[BodyParameter('accept_member_role', description: 'true: the current owner agrees to become a member when the team has no free place for them. Default: false', required: false, type: 'boolean', example: false)]
    final public function store(Request $request, Community $community): JsonResponse
    {
        $offer = app(TransfersCommunityOwnership::class)->ask(self::account($request), $community, $request->only(['member', 'password', 'code', 'accept_member_role']));

        return self::created($offer->toResource(), 'The member is asked');
    }

    /**
     * The open question about the owner of the community, for the owner and for the member who is asked. Every other member gets a 404, as
     * when there is no question, and a person who is not in the community a 403. The member also gets `refusal`, why they cannot say yes now (null: they can), and `owned_max`, the most shared
     * communities that they can own (null: no limit).
     *
     * @throws AuthenticationException
     */
    final public function show(Request $request, Community $community): JsonResponse
    {
        Gate::authorize('view', $community);
        $offer = OwnershipOffers::for(self::account($request), $community) ?? throw new NotFoundHttpException;

        return self::success('The open question', null, $offer->toResource());
    }

    /**
     * Take the question back (the owner), or say no (the member who is asked). `offer` is the `cuid` of the question. The owner gets an email
     * about a no. Nothing else changes. 409 when the question is over, is another one now, or was for somebody else. Answers 204.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('offer', description: 'The cuid of the question that the person read', required: true, type: 'string', example: 'tz4a98xxat96iws9zmbrgj3a')]
    final public function destroy(Request $request, Community $community): Response
    {
        app(TransfersCommunityOwnership::class)->end(self::account($request), $community, $request->only(['offer']));

        return self::deleted();
    }

    /**
     * Say yes (the member who is asked): they own the community now, and it counts among the communities that they can own. The owner before
     * becomes an admin or a member, as the question says. Both get an email. With the yes, the new owner accepts the data processing agreement
     * of the instance, when it has one. `offer` is the `cuid` of the question that the member read.
     *
     * 422 when the member already owns the most shared communities that one account can own here, or when the team has no free place for the
     * owner before and they did not agree to become a member: nothing changes, and the question stays open. 409 when the question is over, is
     * another one now, or was for somebody else. Returns the community.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('offer', description: 'The cuid of the question that the person read', required: true, type: 'string', example: 'tz4a98xxat96iws9zmbrgj3a')]
    final public function accept(Request $request, Community $community): JsonResponse
    {
        $community = app(TransfersCommunityOwnership::class)->accept(self::account($request), $community, $request->only(['offer']));

        return self::success('You own this community now', null, $community->refresh()->loadCount('users')->toResource()->withLargeFields());
    }

    /**
     * @throws AuthenticationException
     */
    private static function account(Request $request): User
    {
        return $request->user() ?? throw new AuthenticationException;
    }
}
