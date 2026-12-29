<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Resources\CommunityPlanResource;
use App\Models\Community;
use App\Support\CommunityPlanPage;
use App\Traits\ApiResponses;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * The plan of a community (#1910, ADR 0090): the same as its page
 */
class CommunityPlanApiController extends Controller
{
    use ApiResponses;

    /**
     * Read the plan of a community: what it can use, how much it uses, and the plans of this instance. For the owner and the admins of a
     * shared community; a moderator, a member and an outsider get a 404. An instance without plans has no such address.
     *
     * `plan` is the plan of now. Its key `all` is everything that the instance has, as an exemption, and has no name. `source` says why:
     * `first` (every community starts with it), `given` (by an administrator of the instance) or `exemption`. `ends_on` is the last day,
     * in UTC, and null without one. `plan` and `source` are null until the first run of `plans:settle`: the community can use everything
     * until then. `kept_plan` is a larger plan of before, with what the plan of now does not have: the community can still use it. `since`
     * is the day on which the community got the smaller plan. It is null when it has nothing to name, and its numbers can still count.
     *
     * In `limits`, `most` is what counts for the community and `of_the_plan` is the number of its plan. Null is no limit. The storage is in
     * bytes. `state` is `room`, `nearly_full` (from 80 %) or `full`, as for the storage, and null without a limit. In `plans`, from small to
     * large, `prices` are in hundredths of the currency, without tax, and null for a plan without a price. In `acts`, `changed` is a new last day and `last_day` is a plan whose last day is over.
     */
    final public function show(Community $community): JsonResponse
    {
        // The same words as for an address that does not exist
        abort_unless(Gate::check('viewPlan', $community), 404);

        return self::success('Plan of the community', null, CommunityPlanResource::make(CommunityPlanPage::of($community)));
    }
}
