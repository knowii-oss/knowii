<?php

namespace App\Http\Controllers\API;

use App\Contracts\Communities\UpdatesGettingStarted;
use App\Http\Controllers\Controller;
use App\Http\Resources\GettingStartedResource;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Support\GettingStarted;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The "Getting started" card of the current member (#1398, ADR 0083): own card only. The changes are delegated to the
 * action (ADR 0006).
 */
class GettingStartedApiController extends Controller
{
    use ApiResponses;

    /**
     * The open "Getting started" cards of the current user, the newest join first. Each card has its `state` and its
     * `community` (`cuid`, `name`, `slug`). Only the first card holds `steps`, `done_count`, `total` and `all_done`. It
     * writes nothing.
     *
     * @throws AuthenticationException
     */
    final public function index(Request $request): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;

        return self::success('Getting started', null, GettingStartedResource::collection(GettingStarted::openOf($user)));
    }

    /**
     * The "Getting started" card of the current member in this community: `state` (`open`, `hidden` or `done`) and `steps`,
     * each with its `key` (`profile`: a picture or a headline; `landing_space`: a visit of the landing space, only when the
     * community has one that the member reads; `program`: a start of any program of the community, only when the managers marked
     * one "Start here"; `first_post`: a post, a comment or a message in the community) and `done`.
     * The step `landing_space` holds the `space` (`cuid`, `name`, `slug`, `type`, and `can_contribute`: whether the member may
     * write there). The step `first_post` holds the same `space` when there is one: the landing space, else the first
     * discussion or chat space that takes a post or a message of the member. The step `program` holds the
     * number of the marked `programs`, and the `program` (`cuid`, `title`, `slug`) when one is marked and the member did not
     * start another one instead, both with the ability `programs:read` only. `done_count`, `total` and `all_done` count the
     * steps as they are now. It writes nothing: a client stores `done` with the `PATCH`. Members only (403); 404 for a member
     * without a card (the owner, a member from before the card).
     *
     * @throws AuthenticationException
     * @throws ModelNotFoundException<CommunityMember>
     */
    final public function show(Request $request, Community $community): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        Gate::authorize('view', $community);
        $card = GettingStarted::of($user, $community) ?? throw (new ModelNotFoundException)->setModel(CommunityMember::class);

        return self::success('Getting started', null, GettingStartedResource::make($card));
    }

    /**
     * Hide the "Getting started" card (`hidden`), show it again (`open`), or finish it (`done`). `done` needs an open card
     * whose steps are all done: 409 "Some steps are not done yet", or 409 "Show the card again first" for a hidden card. A
     * card that is done does not change any more: 422. Another value: 400. Members only (403); 404 for a member without a
     * card. Answers the card.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('state', description: '`hidden`, `open` or `done`', required: true, type: "'open'|'hidden'|'done'", example: 'hidden')]
    final public function update(Request $request, Community $community): JsonResponse
    {
        $card = app(UpdatesGettingStarted::class)->update($request->user() ?? throw new AuthenticationException, $community, $request->only(['state']));

        return self::success('Getting started saved', null, GettingStartedResource::make($card));
    }
}
