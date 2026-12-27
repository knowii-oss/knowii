<?php

namespace App\Http\Controllers\API;

use App\Constants;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProgramTargetCourseResource;
use App\Http\Resources\ProgramTargetResource;
use App\Models\Community;
use App\Models\Page;
use App\Models\Program;
use App\Models\User;
use App\Support\PlainText;
use App\Support\ProgramAccess;
use App\Support\ProgramTargets;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * What a person can add to a program (#1863, #1865, ADR 0085): the courses, the lessons, the pages, the events, the resources
 * and the spaces of the community that they read themselves (ProgramTargets). For the people who write the programs.
 *
 * @phpstan-import-type ProgramTargetsFound from ProgramTargets
 */
class ProgramTargetApiController extends Controller
{
    use ApiResponses;

    private const string MESSAGE = 'array{message: string}';

    private const string FOUND = 'array{status: string, message: string, data: array{courses: list<'.ProgramTargetCourseResource::class.'>, pages: list<'.ProgramTargetResource::class.'>, events: list<'.ProgramTargetResource::class.'>, resources: list<'.ProgramTargetResource::class.'>, spaces: list<'.ProgramTargetResource::class.'>}}';

    private const string FORBIDDEN = 'A member without the right to write the programs, or a token without the ability `programs:write`';

    /**
     * Find what a program can point at, among what you can read: the `courses`, the `pages` (`type` is `page`, or `lesson` in
     * a course), the `events`, the `resources` and the whole `spaces` whose title has the text of `search`. At most 20 courses
     * and pages together, and 8 of each other kind, the titles that start with the text first. Without `search`: the courses,
     * the pages outside the courses that changed last, the next events, the newest resources and the spaces. A cancelled event
     * is not in the list.
     *
     * A token gets a kind with the ability to read it only, and an empty list without it: `pages:read` for the courses and the
     * pages, `events:read`, `resources:read`, and `communities:read` for the spaces.
     *
     * `minutes` is the time to read the text, at 200 words a minute, or how long an event lasts. It is null when nothing says
     * it: for a page with a video, for a text in a script without spaces between its words, for a resource without a saved copy
     * and for a space. `page_access` says what a member in no access group gets of it, as on a step of `GET /programs/{program}`.
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('search', description: 'A part of the title, in any case (100 characters are read)', type: 'string', example: 'notes')]
    #[OpenApiResponse(200, 'What was found, by kind', type: self::FOUND)]
    #[OpenApiResponse(403, self::FORBIDDEN, type: self::MESSAGE)]
    final public function index(Request $request, Community $community): JsonResponse
    {
        $user = self::writer($request, $community);
        $search = $request->query('search');
        $found = ProgramTargets::search($user, $community, is_string($search) ? PlainText::oneLine(mb_substr(mb_scrub($search), 0, Constants::MAX_LENGTH_PROGRAM_TARGET_SEARCH)) : null);

        return self::found($found);
    }

    /**
     * Find what is behind an address of the community, from its slugs: a page or a lesson with `space` and `page`, an event with
     * `event`, a resource with `resource`, a course or another space with `space` alone. The answer has the form of the search,
     * with one item. What you cannot read, what your token has no ability for and an address of nothing get the same 404.
     *
     * @throws AuthenticationException
     * @throws ModelNotFoundException<Page>
     */
    #[QueryParameter('space', description: 'The slug of the space in the address', required: true, type: 'string', example: 'better-notes')]
    #[QueryParameter('page', description: 'The slug of the page or of the lesson in the address', type: 'string', example: 'one-idea-one-note')]
    #[QueryParameter('event', description: 'The slug of the event in the address', type: 'string', example: 'open-hour')]
    #[QueryParameter('resource', description: 'The slug of the resource in the address', type: 'string', example: 'how-to-take-smart-notes')]
    #[OpenApiResponse(200, 'One item, in the list of its kind', type: self::FOUND)]
    #[OpenApiResponse(403, self::FORBIDDEN, type: self::MESSAGE)]
    final public function at(Request $request, Community $community): JsonResponse
    {
        $user = self::writer($request, $community);
        $slug = static fn (string $name): ?string => is_string($request->query($name)) ? mb_scrub($request->query($name)) : null;

        return self::found(ProgramTargets::at($user, $community, $slug('space') ?? '', ['page' => $slug('page'), 'event' => $slug('event'), 'resource' => $slug('resource')]));
    }

    /**
     * @param  ProgramTargetsFound  $found
     */
    private static function found(array $found): JsonResponse
    {
        return self::success('Targets', null, [
            'courses' => $found['courses']->toResourceCollection(ProgramTargetCourseResource::class),
            'pages' => $found['pages']->toResourceCollection(ProgramTargetResource::class),
            'events' => $found['events']->toResourceCollection(ProgramTargetResource::class),
            'resources' => $found['resources']->toResourceCollection(ProgramTargetResource::class),
            'spaces' => $found['spaces']->toResourceCollection(ProgramTargetResource::class),
        ]);
    }

    /**
     * Read the sections of a course with their lessons, in their order, to add them to a program. The lessons before the first
     * section heading come in a section whose `title` is null. A course that you cannot read, a space that is not a course and
     * a cuid of nothing get the same 404.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, self::FORBIDDEN.', or without `pages:read`', type: self::MESSAGE)]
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
