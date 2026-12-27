<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserProgramResource;
use App\Support\Pagination;
use App\Support\UserPrograms;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Your programs" (#1868, ADR 0085): what the current member started, in all their communities. It only reads.
 */
class UserProgramApiController extends Controller
{
    use ApiResponses;

    /**
     * The programs that you started, in all your communities: the ones that you did not complete first, then the completed ones,
     * and in each part your last activity first. Each one has its `community`, `started_at`, and `is_here`.
     *
     * With `is_here: true`, it has its `title`, `slug` and `emoji`, `archived` (nobody new can start it, and you go on), the
     * number of required `steps` and the ones that you did (`done`), `completed_at`, `new_steps` (the ones that came after your
     * completion), and `next`: the step to go on with, or the event that you wait for, with the fields of a step of
     * `GET .../programs/{program}`. It is null when nothing is left that you can do now.
     *
     * With `is_here: false`, the managers took the program back to draft: the answer has no word of its content, and
     * `DELETE .../programs/{program}/enrolment` takes it off your list. Offset pagination (ADR 0011).
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('limit', description: 'Number of programs (default 20, maximum 100)', type: 'int', example: 20)]
    #[QueryParameter('offset', description: 'Number of programs to skip (default 0)', type: 'int', example: 0)]
    #[OpenApiResponse(403, 'A token without the ability `programs:read`', type: 'array{message: string}')]
    final public function index(Request $request): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        $page = Pagination::fromRequest($request, UserPrograms::PER_PAGE)->apply(UserPrograms::query($user));

        return self::success('Your programs', $page['metadata'], UserPrograms::load($user, $page['items'])->toResourceCollection(UserProgramResource::class));
    }
}
