<?php

namespace App\Http\Controllers\API;

use App\Constants;
use App\Contracts\Communities\PausesJoins;
use App\Http\Controllers\Controller;
use App\Models\Community;
use App\Traits\ApiResponses;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Nobody new for some days (#1910, ADR 0044, "Who can join", point 8). The change is delegated to the action (ADR 0006).
 */
class JoinPauseApiController extends Controller
{
    use ApiResponses;

    /**
     * Let nobody new join the community for 7 days, from now (owner and admins). The request has no body. Until the end,
     * `POST .../membership` and `POST /v1/invite-links/{token}/membership` answer a 422 with `metadata.reason` `joins_paused` and
     * `metadata.until`. An invitation by email still works, and everybody who is a member stays. During a pause, it starts again
     * from now. Never for a personal community (400). Returns the community, with the end in `joins_paused_until`.
     *
     * @throws AuthenticationException
     */
    final public function update(Request $request, Community $community): JsonResponse
    {
        $community = app(PausesJoins::class)->pause($request->user() ?? throw new AuthenticationException, $community);

        return self::success('Nobody new can join for '.Constants::JOIN_PAUSE_DAYS.' days', null, $community->loadCount('users')->toResource()->withLargeFields());
    }

    /**
     * End the pause (owner and admins): people can join again, as `join_policy` and the invite links say. Without a pause, nothing
     * changes, and the answer is the same. Returns the community, without `joins_paused_until`.
     *
     * @throws AuthenticationException
     */
    final public function destroy(Request $request, Community $community): JsonResponse
    {
        $community = app(PausesJoins::class)->end($request->user() ?? throw new AuthenticationException, $community);

        return self::success('People can join again', null, $community->loadCount('users')->toResource()->withLargeFields());
    }
}
