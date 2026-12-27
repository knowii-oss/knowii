<?php

namespace App\Http\Controllers\API;

use App\Contracts\Programs\FollowsPrograms;
use App\Contracts\Programs\MarksProgramSteps;
use App\Contracts\Programs\MarksStageResults;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProgramResource;
use App\Models\Community;
use App\Models\Program;
use App\Models\User;
use App\Support\NextPrograms;
use App\Support\ProgramPaths;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Your own progress in a program (#1864, ADR 0085). Every route is about the person of the token: none names another account,
 * and nobody else reads this progress, also not the people who write the program. So the ability to read is enough.
 */
class ProgramProgressApiController extends Controller
{
    use ApiResponses;

    private const string MESSAGE = 'array{message: string}';

    private const string NO_ABILITY = 'A token without the ability `programs:read`';

    private const string NO_MARK = 'The step is not open for you, or the token cannot mark it: a lesson also needs the ability `pages:read`, and an event `events:read`. A person who cannot start the program marks a lesson or a page only';

    private const string CANNOT_START = 'You cannot start the program, or the token has no ability `programs:read`';

    private const string NOT_STARTED = 'You can start the program, and you did not';

    private const string NO_MARK_YET = 'You can start the program and you did not, the event did not start or is cancelled, or the step is a whole course';

    /**
     * Start a published program. What you did before counts at once. A second start changes nothing. `progress` of the answer
     * holds your dates, the number of steps that you did (`done`), and the next step (`next_step`, by its `cuid`).
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, 'The program is a draft or it is archived, or the token has no ability `programs:read`', type: self::MESSAGE)]
    final public function start(Request $request, Community $community, Program $program): JsonResponse
    {
        $user = self::user($request);
        app(FollowsPrograms::class)->start($user, $program);

        return self::success('Program started', null, self::now($user, $program));
    }

    /**
     * Leave a program. What you marked as done stays, and a new start finds it. With `forget`, your marks on the steps of
     * this program go too, but for a page that is in another program that you started. The lessons that you did stay done.
     * It works for each program that you started, also when the managers took it back to draft.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('forget', description: 'Also forget what you marked in this program. False by default', required: false, type: 'bool', example: false)]
    #[OpenApiResponse(403, self::NO_ABILITY, type: self::MESSAGE)]
    final public function leave(Request $request, Community $community, Program $program): Response
    {
        app(FollowsPrograms::class)->leave(self::user($request), $program, $request->boolean('forget'));

        return self::deleted();
    }

    /**
     * Mark a step of a program that you started as done. When you cannot start the program, you can try it: mark a lesson or
     * a page that is open for you, without a start. It counts when you start the program later. A step to a lesson marks the lesson itself. A page is then done in
     * every program that has it, and so is an event, a resource or a space. An event can be marked from its start on. A whole
     * course has no mark: it is done when its lessons are done. A step that is done already keeps its date.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, self::NO_MARK, type: self::MESSAGE)]
    #[OpenApiResponse(422, self::NO_MARK_YET, type: self::MESSAGE)]
    final public function mark(Request $request, Community $community, Program $program, string $step): JsonResponse
    {
        $user = self::user($request);
        app(MarksProgramSteps::class)->mark($user, $program, $step);

        return self::success('Step marked as done', null, self::now($user, $program));
    }

    /**
     * Take back the mark of a step. It works also when you left the program, and when the step is closed for you now. The
     * mark that completed the program takes the day of completion back with it, within 24 hours.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, 'The token cannot change this step: a lesson also needs the ability `pages:read`, and an event `events:read`', type: self::MESSAGE)]
    final public function unmark(Request $request, Community $community, Program $program, string $step): JsonResponse
    {
        $user = self::user($request);
        app(MarksProgramSteps::class)->unmark($user, $program, $step);

        return self::success('Step marked as not done', null, self::now($user, $program));
    }

    /**
     * "I know this already": mark every required step of a stage that is open for you and not done. The optional steps stay
     * as they are, and so does an event that did not start. A whole course is done by its lessons, so each of its lessons is
     * marked. `metadata.marked` holds the `cuid` of each step that this request marked, and `metadata.marked_lessons` the
     * `cuid` of each lesson of a whole course: send both lists to take them back.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, 'The token cannot mark a step of the stage: a lesson and a whole course also need the ability `pages:read`, and an event `events:read`. Or you cannot start the program. Nothing is marked', type: self::MESSAGE)]
    #[OpenApiResponse(422, self::NOT_STARTED, type: self::MESSAGE)]
    final public function markStage(Request $request, Community $community, Program $program, string $stage): JsonResponse
    {
        $user = self::user($request);
        $marked = app(MarksProgramSteps::class)->markStage($user, $program, $stage);

        return self::success('Steps marked as done', ['marked' => $marked['steps'], 'marked_lessons' => $marked['lessons']], self::now($user, $program));
    }

    /**
     * Take back several steps of a stage: the lists that "I know this already" gave. Of a whole course, only the lessons of the
     * list `lessons` are taken back.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('steps', description: 'The `cuid` of each step to take back', required: true, type: 'list<string>')]
    #[BodyParameter('lessons', description: 'The `cuid` of each lesson to take back, of the steps that are a whole course', type: 'list<string>')]
    #[OpenApiResponse(400, 'A field has another shape: `errors` holds the messages by field', type: 'array{message: string, errors: array<string, list<string>>}')]
    #[OpenApiResponse(403, 'The token cannot change a step of the list: a lesson and a whole course also need the ability `pages:read`, and an event `events:read`', type: self::MESSAGE)]
    final public function unmarkStage(Request $request, Community $community, Program $program, string $stage): JsonResponse
    {
        $user = self::user($request);
        app(MarksProgramSteps::class)->unmarkStage($user, $program, $stage, $request->only(['steps', 'lessons']));

        return self::success('Steps marked as not done', null, self::now($user, $program));
    }

    /**
     * "I have the result": say that you have the result of a stage of a program that you started. It is your own word:
     * `has_result` of the stage gives it to you, nobody else gets it, and it completes nothing. The steps of the stage do not
     * have to be done. A second mark changes nothing.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, self::CANNOT_START, type: self::MESSAGE)]
    #[OpenApiResponse(422, 'You can start the program and you did not, or the stage has no result', type: self::MESSAGE)]
    final public function markResult(Request $request, Community $community, Program $program, string $stage): JsonResponse
    {
        $user = self::user($request);
        app(MarksStageResults::class)->mark($user, $program, $stage);

        return self::success('Result marked', null, self::now($user, $program));
    }

    /**
     * Take back "I have the result" of a stage. It works also when you left the program.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, self::NO_ABILITY, type: self::MESSAGE)]
    final public function unmarkResult(Request $request, Community $community, Program $program, string $stage): JsonResponse
    {
        $user = self::user($request);
        app(MarksStageResults::class)->unmark($user, $program, $stage);

        return self::success('Mark of the result taken back', null, self::now($user, $program));
    }

    /**
     * The program as this person gets it after the change, with what comes next (#1868): the page puts this answer in the place of
     * its program
     */
    private static function now(User $user, Program $program): ProgramResource
    {
        $manages = Gate::forUser($user)->allows('manage', [Program::class, $program->community]);
        ProgramPaths::load($user, new Collection([$program]), $manages);
        NextPrograms::load($user, $program, $manages);

        return $program->toResource();
    }

    /**
     * @throws AuthenticationException
     */
    private static function user(Request $request): User
    {
        return $request->user() ?? throw new AuthenticationException;
    }
}
