<?php

namespace App\Http\Controllers\API;

use App\Actions\AccessGroups\AccessDateRules;
use App\Contracts\AccessGroups\ChangesAccessEnds;
use App\Contracts\AccessGroups\EndsAccessReasons;
use App\Http\Controllers\Controller;
use App\Http\Resources\AccessGroupMembershipResource;
use App\Models\AccessGroupGrant;
use App\Models\Community;
use App\Support\AccessReasonFor;
use App\Support\Pagination;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The reasons of the members for their access groups, one by one (#1452, ADR 0088): the list of a community by their end, the
 * end of one, and the removal of one. A new reason comes with a member of a group (AccessGroupApiController::addMember()).
 */
class AccessGrantApiController extends Controller
{
    use ApiResponses;

    /**
     * List the reasons for access of a community that did not end: which member has which group, why, and until when.
     *
     * Each line has the `group`, the `member` and the fields of a reason, as in the list of the members of a group. With
     * `ends_before`, only the reasons that end before that moment, the first end first: read who loses an access soon, for
     * example to renew it. Without it, all of them, the oldest first, also the ones that start later.
     *
     * A line is a reason, not an access: a member keeps a group while one of their reasons holds. `GET` the members of a group
     * with `ends_before` to read the end of the access. The owner and the admins read everything. A moderator who sees the
     * access groups does not read the reasons of an entitlement rule, nor the name of an invite link.
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('ends_before', description: 'Only the reasons that end before this moment (ISO 8601 with its time zone)', type: 'string', format: 'date-time', example: '2027-02-01T00:00:00Z')]
    #[QueryParameter('limit', description: 'Number of reasons (default 20, maximum 100)', type: 'int', example: 20)]
    #[QueryParameter('offset', description: 'Number of reasons to skip', type: 'int', example: 0)]
    final public function index(Request $request, Community $community): JsonResponse
    {
        Gate::authorize('viewAccessGroups', $community);

        $reader = $request->user() ?? throw new AuthenticationException;
        $page = Pagination::fromRequest($request)->apply(AccessReasonFor::openIn($community, $reader, AccessDateRules::endsBefore($request)));

        return self::successList('Reasons for access', AccessReasonFor::lines($page['items'], $community, $reader), $page['metadata']);
    }

    /**
     * Change the end of a reason for access: a later one, an earlier one, or none (`null`). The person hears of a new end only
     * through the reminder, which counts again from it.
     *
     * The answer is the member with their reasons, as in the list of the members of the group. 404 for a reason that ended, also
     * when its end passed just now, and for one that no person gave (an entitlement rule). At most 10 changes a minute for each
     * account, with the adds and the removals.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('ends_at', description: 'The last moment of the access (ISO 8601 with its time zone), in the future and at most 10 years from now. Null: no end', required: true, type: 'string|null', format: 'date-time', example: '2027-01-28T22:59:59Z')]
    final public function update(Request $request, Community $community, AccessGroupGrant $accessGrant): JsonResponse
    {
        $reader = $request->user() ?? throw new AuthenticationException;
        app(ChangesAccessEnds::class)->change($reader, $accessGrant, $request->only(['ends_at']));

        return self::success('End of the access changed', null, AccessGroupMembershipResource::forMember($reader, $accessGrant->accessGroup, $accessGrant->user));
    }

    /**
     * End one reason for access now, also one that starts later. The member keeps the group while another reason holds. To end
     * every reason that people gave, remove the member from the group.
     *
     * 404 for a reason that ended, and for one that no person gave (an entitlement rule). At most 10 changes a minute for each
     * account, with the adds and the removals.
     *
     * @throws AuthenticationException
     */
    final public function destroy(Request $request, Community $community, AccessGroupGrant $accessGrant): Response
    {
        app(EndsAccessReasons::class)->end($request->user() ?? throw new AuthenticationException, $accessGrant);

        return self::deleted();
    }
}
