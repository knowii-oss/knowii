<?php

namespace App\Http\Controllers\API;

use App\Contracts\Plans\EndsCommunityPlans;
use App\Contracts\Plans\GivesCommunityPlans;
use App\Http\Controllers\Controller;
use App\Http\Resources\GivenPlansResource;
use App\Models\Community;
use App\Models\CommunityPlanGrant;
use App\Support\GivenPlans;
use App\Support\InstancePlans;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The plan of a community in the hands of an administrator of the instance (#1910, ADR 0090): what counts and what was given, as in
 * `plans:show`, and the acts of `plans:give` and `plans:end`. The route checks the person first, and the actions check the person again.
 */
class InstancePlanGrantApiController extends Controller
{
    use ApiResponses;

    /**
     * Read what counts for a community, and each plan that was given to it by hand, the newest one first.
     *
     * For an administrator of the instance: a verified account of `COMMUNITY_RESERVED_NAMES_OWNERS`. Everybody else gets a 404, as for an
     * address that does not exist, also without an account and with a token that has every ability.
     *
     * `plan` is the plan of now. Its key `all` is everything that the instance has, as an exemption, and has no name. `kept_plan` is the
     * larger plan of before, which still counts. `exemption` is the line of the file of the plans. `plan` is null for a personal
     * community, and before the first run of `plans:settle`. `kept_plan` and `exemption` are null when there is none. A plan that the
     * file does not have any more has no name.
     *
     * In `grants`, `ended_at`, `end_kind`, `end_reason` and `ended_by` are null while the plan runs. `end_kind` is `last_day`, `by_hand`
     * or `replaced` (the same plan was given again). `given_by` and `ended_by` are also null for the command line of the server and for an
     * account that is gone, and nobody ended a plan that reached its last day. Such a plan runs until the job of the night, after 00:00
     * UTC. The managers of the community read the reasons, never the names.
     */
    final public function index(Community $community): JsonResponse
    {
        return self::success('Plans that were given to the community', null, GivenPlansResource::make(GivenPlans::of($community)));
    }

    /**
     * Give a plan to a community, or everything, as an exemption. For an administrator of the instance; everybody else gets a 404.
     *
     * The largest plan counts, so the plan of now can stay a larger one. The same plan again takes the place of the one that runs, with the
     * new reason and the new last day. The owner of the community gets an email with the reason, and `message` says when no email goes. The
     * answer is the one of the `GET`, after the change. 422 while the file of the instance does not have a plan that communities have.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('plan', description: 'The key of a plan in the file of the instance, not the first one: every community has it. `all` is everything, as an exemption', required: true, type: 'string', example: 'standard')]
    #[BodyParameter('reason', description: 'Why, at most 500 characters. Line breaks become spaces. The owner and the admins of the community read it', required: true, type: 'string', example: 'Pilot of the writing course')]
    #[BodyParameter('until', description: 'The last day, in UTC, today or later. It counts in full. Null, or left out: no last day', required: false, type: 'string|null', format: 'date', example: '2027-06-30')]
    final public function store(Request $request, Community $community): JsonResponse
    {
        app(GivesCommunityPlans::class)->give($request->user() ?? throw new AuthenticationException, $community, $request->only(['plan', 'reason', 'until']));

        return self::created(self::now($community), 'The plan was given. '.InstancePlans::mail($community));
    }

    /**
     * End a plan that was given by hand, or an exemption, with a reason. For an administrator of the instance; everybody else gets a 404.
     *
     * What the community could do until now is kept for it (`kept_plan`), so nothing stops today. The owner gets an email with the reason,
     * and `message` says when no email goes. The answer is the one of the `GET`, after the change. 409 for a plan that ended already. 422
     * while the file of the instance does not have a plan that communities have.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('reason', description: 'Why, at most 500 characters. Line breaks become spaces. The owner and the admins of the community read it', required: true, type: 'string', example: 'The pilot is over')]
    final public function destroy(Request $request, Community $community, CommunityPlanGrant $planGrant): JsonResponse
    {
        app(EndsCommunityPlans::class)->end($request->user() ?? throw new AuthenticationException, $planGrant, $request->only(['reason']));

        return self::success('The plan ended. '.InstancePlans::mail($community), null, self::now($community));
    }

    /**
     * After an act: the plan of the community was written by another object of the same row
     */
    private static function now(Community $community): GivenPlansResource
    {
        return GivenPlansResource::make(GivenPlans::of($community->refresh()));
    }
}
