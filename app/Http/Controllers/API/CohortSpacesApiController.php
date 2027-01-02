<?php

namespace App\Http\Controllers\API;

use App\Actions\Cohorts\OpenCohortSpaces;
use App\Constants;
use App\Contracts\Cohorts\OpensCohortSpaces;
use App\Http\Controllers\Controller;
use App\Http\Resources\CohortCheckResource;
use App\Models\Cohort;
use App\Models\Community;
use App\Models\Program;
use App\Models\User;
use App\Support\CohortCheck;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The steps that are closed for the people of a cohort, and the spaces that it opens for them (#2064, ADR 0108, design 6.3).
 */
class CohortSpacesApiController extends Controller
{
    use ApiResponses;

    private const string MESSAGE = 'array{message: string}';

    private const string RUNNERS_ONLY = 'A member who is not a host of the cohort and has no right to write the programs, or a token without the abilities `programs:write` and `groups:read`';

    /**
     * Check the steps of a program for a cohort that is not made yet: which ones are closed for a person who is in no group, and who can open them.
     * For the people who write the programs. The answer has the fields of `GET .../cohorts/{cohort}/check`.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, 'A member without the right to write the programs, or a token without the abilities `programs:write` and `groups:read`', type: self::MESSAGE)]
    final public function checkNew(Request $request, Community $community, Program $program): JsonResponse
    {
        $user = self::user($request);
        Gate::forUser($user)->authorize('manage', [Program::class, $community]);

        return self::success('Check', null, CohortCheckResource::make(CohortCheck::of($user, $program, null)));
    }

    /**
     * Check which steps of the program this cohort does not open. For its hosts and for the people who write the programs. The check changes
     * nothing and stops nothing.
     *
     * `closed` has one entry for each space that holds closed steps: the `space`, and its `steps` with their `number` (null for an optional step)
     * and their `title`. `steps_count` is the number of steps that count. `drafts` are steps to an event that is a draft: no space opens them.
     * `unknown` are steps that you cannot open, or whose kind your token does not read: nothing else in the answer is about them.
     *
     * `opened_spaces` are the spaces that are open for this cohort, among the ones that you can open. `can_open_spaces` says whether you can open
     * more of them with `POST .../open-spaces`, and `openers` who can: the owner, then the admins, 10 at most. `can_let_people_in` is false when
     * the cohort opens a space that you cannot open: you then name no host, keep no place, and open neither the cohort nor its door.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, self::RUNNERS_ONLY, type: self::MESSAGE)]
    final public function check(Request $request, Community $community, Program $program, Cohort $cohort): JsonResponse
    {
        $user = self::user($request);
        Gate::forUser($user)->authorize('change', $cohort);

        return self::success('Check', null, CohortCheckResource::make(CohortCheck::of($user, $program, $cohort)));
    }

    /**
     * Open closed spaces of the program for the people of this cohort: its hosts and the people who are in it read them from now on. For the owner
     * and the admins. Take the spaces from `closed` of the check. A space that is open for the cohort already stays as it is.
     *
     * The spaces do not close at the end of the cohort. A delete of the cohort closes them for its people.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('spaces', description: 'The cuids of the spaces, 1 to '.Constants::MAX_SPACES_OPENED_AT_ONCE.'. Each one holds a step of the program and is for some groups', required: true, type: 'list<string>', example: ['tz4a98xxat96iws9zmbrgj3a'])]
    #[OpenApiResponse(400, 'The list is empty or too long, or one of the spaces is not a closed space of this program (`errors.spaces`)', type: 'array{message: string, errors: array<string, list<string>>}')]
    #[OpenApiResponse(403, 'A member who is not the owner or an admin, or a token without the abilities `programs:write` and `groups:write`', type: self::MESSAGE)]
    final public function open(Request $request, Community $community, Program $program, Cohort $cohort): JsonResponse
    {
        $user = self::user($request);
        $stored = app(OpensCohortSpaces::class)->open($user, $cohort, $request->only([OpenCohortSpaces::FIELD]));

        return self::success('Spaces opened', null, CohortCheckResource::make(CohortCheck::of($user, $stored->program, $stored)));
    }

    /**
     * @throws AuthenticationException
     */
    private static function user(Request $request): User
    {
        return $request->user() ?? throw new AuthenticationException;
    }
}
