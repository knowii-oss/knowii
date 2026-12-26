<?php

namespace App\Http\Controllers\API;

use App\Constants;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProgramTargetCourseResource;
use App\Http\Resources\ProgramTargetResource;
use App\Models\Community;
use App\Models\Program;
use App\Models\User;
use App\Support\PlainText;
use App\Support\ProgramAccess;
use App\Support\ProgramTargets;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * What a person can add to a program (#1863, ADR 0085): the courses, the lessons and the pages of the community that they read
 * themselves (ProgramTargets). For the people who write the programs.
 */
class ProgramTargetApiController extends Controller
{
    use ApiResponses;

    private const string MESSAGE = 'array{message: string}';

    private const string FORBIDDEN = 'A member without the right to write the programs, or a token without the ability `programs:write`';

    /**
     * Find what a program can point at, among what you can read: the `courses` and the `pages` (`type` is `page`, or `lesson`
     * in a course) whose title has the text of `search`. At most 20 items, the titles that start with the text first.
     * Without `search`: the courses, and the pages outside the courses that changed last.
     *
     * `minutes` is the time to read the text, at 200 words a minute. It is null for a page with a video.
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('search', description: 'A part of the title, in any case (100 characters are read)', type: 'string', example: 'notes')]
    #[OpenApiResponse(200, 'The courses and the pages', type: 'array{status: string, message: string, data: array{courses: list<'.ProgramTargetCourseResource::class.'>, pages: list<'.ProgramTargetResource::class.'>}}')]
    #[OpenApiResponse(403, self::FORBIDDEN, type: self::MESSAGE)]
    final public function index(Request $request, Community $community): JsonResponse
    {
        $user = self::writer($request, $community);
        $search = $request->query('search');
        $found = ProgramTargets::search($user, $community, is_string($search) ? PlainText::oneLine(mb_substr(mb_scrub($search), 0, Constants::MAX_LENGTH_PROGRAM_TARGET_SEARCH)) : null);

        return self::success('Targets', null, [
            'courses' => $found['courses']->toResourceCollection(ProgramTargetCourseResource::class),
            'pages' => $found['pages']->toResourceCollection(ProgramTargetResource::class),
        ]);
    }

    /**
     * Read the sections of a course with their lessons, in their order, to add them to a program. The lessons before the first
     * section heading come in a section whose `title` is null. A course that you cannot read, a space that is not a course and
     * a cuid of nothing get the same 404.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, self::FORBIDDEN, type: self::MESSAGE)]
    final public function course(Request $request, Community $community, string $course): JsonResponse
    {
        $user = self::writer($request, $community);

        return self::success('Course', null, ProgramTargets::course($user, $community, $course)->toResource(ProgramTargetCourseResource::class));
    }

    /**
     * The person, who writes the programs of this community. A person who is not a member, and everyone in a personal
     * community, get the answer of a community that does not exist, as for the list of the programs
     *
     * @throws AuthenticationException
     */
    private static function writer(Request $request, Community $community): User
    {
        $user = $request->user() ?? throw new AuthenticationException;
        ProgramAccess::ensureListIsVisible($user, $community);
        Gate::forUser($user)->authorize('manage', [Program::class, $community]);

        return $user;
    }
}
