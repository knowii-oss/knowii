<?php

namespace App\Http\Controllers\API;

use App\Actions\Programs\ProgramInputRules;
use App\Contracts\Programs\ArchivesPrograms;
use App\Contracts\Programs\CreatesPrograms;
use App\Contracts\Programs\CreatesProgramsFromCourses;
use App\Contracts\Programs\DeletesPrograms;
use App\Contracts\Programs\PublishesPrograms;
use App\Contracts\Programs\ReordersPrograms;
use App\Contracts\Programs\SavesProgramPaths;
use App\Contracts\Programs\UnpublishesPrograms;
use App\Contracts\Programs\UpdatesPrograms;
use App\Enums\KnowiiProgramState;
use App\Exceptions\ConflictException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProgramCheckLineResource;
use App\Http\Resources\ProgramResource;
use App\Models\Community;
use App\Models\Program;
use App\Models\User;
use App\Support\NextPrograms;
use App\Support\Pagination;
use App\Support\ProgramAccess;
use App\Support\ProgramCheck;
use App\Support\ProgramPaths;
use App\Support\ProgramProgress;
use App\Support\ProgramWayIn;
use App\Traits\ApiResponses;
use Closure;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Programs (#1861, ADR 0085): a path of a community to one outcome, with steps that point at its pages, its lessons and web
 * addresses. The members read the published programs; the people who manage the spaces write them and see the drafts. A
 * program opens nothing: each step follows the reading rule of its target (ProgramPaths).
 *
 * A program that the caller does not see answers as one that does not exist: the binding of `{program}`
 * (ProgramAccess::bindRoute). Changes are delegated to the actions (ADR 0006).
 */
class ProgramApiController extends Controller
{
    use ApiResponses;

    private const string TITLE = 'Title of the program (3 to 100 characters, one line)';

    private const string EMOJI = 'One emoji, or null for none';

    private const string START_HERE_FOR = 'For whom the program is a start, in the words of the managers (160 characters at most, one line): the program is then in the list "Start here", which has 3 programs at most. Null takes it out';

    private const string OUTCOME = 'What a person has at the end (200 characters at most, one line). A published program always has one';

    private const string DESCRIPTION = 'Plain text of several lines (1000 characters at most)';

    private const string DOOR = 'Who can start the program: `members` for every member (the default), or `groups` for the people of its `access_groups`. It opens no step. With `members`, the groups and the link are cleared';

    private const string ACCESS_GROUPS = 'The cuids of the access groups whose people can start the program, 20 at most, with `door: groups`. One of them is enough for a person. The list replaces the groups that are stored';

    private const string WAY_IN_NAME = 'With `door: groups`: the words of a link for the members outside the groups (80 characters at most, one line), with `way_in_url`. Null for none';

    private const string WAY_IN_URL = 'The http or https address of that link, with `way_in_name`. Null for none';

    private const string NEXT_PROGRAMS = 'What comes next after this program: 3 programs at most, in their order, each with the cuid of a `program` of the community and the words that say `for_whom` it is (160 characters at most, one line). The list replaces the one that is stored';

    private const string NEXT_PROGRAMS_TYPE = 'list<array{program: string, for_whom: string}>';

    private const string MESSAGE = 'array{message: string}';

    private const string MESSAGE_WITH_ERRORS = 'array{message: string, errors: array<string, list<string>>}';

    private const string REFUSAL = 'array{message: string, metadata: array{reason: string}}';

    private const string HAS_COHORTS = 'The program has cohorts, in any state (`metadata.reason` is `program_has_cohorts`)';

    private const string FORBIDDEN = 'A member without the right to write the programs, or a token without the ability `programs:write`';

    // One text for every route that a plan can refuse (PlanRefusalException)
    private const string NOT_IN_THE_PLAN = 'the plan of the community has no programs. `metadata.reason` then says it: `plan_required` for the owner and the admins (a token needs `communities:read` too), with the `plan` that has them, or null, and `plan_url` when there is one, and `not_available` for everybody else';

    private const string MESSAGE_WITH_REASON = 'array{message: string, metadata: array{reason: "plan_required"|"not_available", feature?: "programs", plan?: string|null, plan_url?: string}|null}';

    private const string WRONG_FIELD = 'A field has another shape: `errors` holds the messages by field';

    private const string STAGES_TYPE = 'list<array{cuid?: string, title?: string|null, text?: string|null, result?: string|null, steps: list<array{cuid?: string, target?: array{type: "page"|"course"|"event"|"resource"|"space"|"link", cuid?: string, url?: string}, title?: string|null, minutes?: int|null, required?: bool, only_if?: string|null}>}>';

    private const string STAGES_WITH_WORDS = 'The path, with the words of the program in one save: the body of `PUT .../path`, with its rules. Without it, the path stays';

    private const string EXPECTED_VERSION_TO_PUBLISH = 'The `version` that you read. The request answers 409 when the stored one is another one, and nothing is published. Without it, the request publishes what is stored';

    private const string EXPECTED_VERSION = 'The `version` that you read before the change. The request answers 409 when the stored one is another one, and nothing is saved. Without it, the request replaces what is stored';

    /**
     * List the programs of the community, in their order, without their steps. A member gets the published ones. The people
     * who write the programs (owner, admins, moderators with the "manage spaces" right) get all of them, with `state`,
     * `version`, `door`, `access_groups`, `way_in_name` and `way_in_url`. A person who is not a member gets a 404, and so does everyone in a personal community.
     *
     * `counts` holds the number of `stages`, of required `steps`, and their time in `minutes`: null when a required step
     * gives no time. `progress` holds the dates of your own start and completion, or null for each. `start_here_for` says for
     * whom the program is a start, or null. `can_start` says whether you can start the program, and `way_in` is its link when
     * you cannot: `type` (`link`), `name` and `url`, or null. `archived` says that nobody new can start it.
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('limit', description: 'Number of programs (default 20, maximum 100)', type: 'int', example: 20)]
    #[QueryParameter('offset', description: 'Number of programs to skip', type: 'int', example: 0)]
    #[OpenApiResponse(403, 'A token without the ability `programs:read`', type: self::MESSAGE)]
    final public function index(Request $request, Community $community): JsonResponse
    {
        $user = self::user($request);
        ProgramAccess::ensureListIsVisible($user, $community);
        $manages = self::manages($user, $community);

        $programs = $community->programs()->orderBy('position')->orderBy('id');
        $page = Pagination::fromRequest($request)->apply($manages ? $programs : $programs->where('state', KnowiiProgramState::Published));
        $page['items']->each(static fn (Program $program) => $program->setRelation('community', $community));
        ProgramPaths::counts($user, $page['items'], $manages);
        ProgramProgress::dates($user, $page['items']);
        ProgramWayIn::loadList($user, $community, $page['items']);
        $page['items']->each(static function (Program $program) use ($manages): void {
            $program->readerManages = $manages;
        });

        return self::success('Programs', $page['metadata'], $page['items']->toResourceCollection());
    }

    /**
     * Create a program: a draft at the end of the list. The title is enough. With `stages`, the program comes with its path, and a
     * refused path creates nothing. For the owner, the admins and
     * the moderators with the "manage spaces" right. A community has at most 50 programs, and a personal community has none
     * (422).
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('title', description: self::TITLE, required: true, type: 'string', example: 'Notes that work')]
    #[BodyParameter('emoji', description: self::EMOJI, required: false, type: 'string|null', example: '🌱')]
    #[BodyParameter('outcome', description: self::OUTCOME, required: false, type: 'string|null', example: 'A small set of notes that you use each day')]
    #[BodyParameter('description', description: self::DESCRIPTION, required: false, type: 'string|null')]
    #[BodyParameter('start_here_for', description: self::START_HERE_FOR, required: false, type: 'string|null', example: 'You are new to notes')]
    #[BodyParameter('door', description: self::DOOR, required: false, type: '"members"|"groups"', example: 'groups')]
    #[BodyParameter('access_groups', description: self::ACCESS_GROUPS, required: false, type: 'list<string>', example: ['tz4a98xxat96iws9zmbrgj3a'])]
    #[BodyParameter('way_in_name', description: self::WAY_IN_NAME, required: false, type: 'string|null', example: 'See what Gold gives you')]
    #[BodyParameter('way_in_url', description: self::WAY_IN_URL, required: false, type: 'string|null', example: 'https://example.com/gold')]
    #[BodyParameter('next_programs', description: self::NEXT_PROGRAMS, required: false, type: self::NEXT_PROGRAMS_TYPE, example: [['program' => 'tz4a98xxat96iws9zmbrgj3a', 'for_whom' => 'If you want an answer to what you write']])]
    #[BodyParameter('stages', description: self::STAGES_WITH_WORDS, required: false, type: self::STAGES_TYPE)]
    #[OpenApiResponse(400, self::WRONG_FIELD, type: self::MESSAGE_WITH_ERRORS)]
    #[OpenApiResponse(403, self::FORBIDDEN.'. Or '.self::NOT_IN_THE_PLAN, type: self::MESSAGE_WITH_REASON)]
    #[OpenApiResponse(422, 'The community has 50 programs, it is a personal community, "Start here" has 3 programs already (`errors.start_here_for`), an access group is not one of the community (`errors.access_groups`), a link misses its words or its address (`errors.way_in_name`, `errors.way_in_url`), a program of `next_programs` is not one of the community or is archived (`errors.next_programs.0.program`), or a rule refuses the path: `errors` then holds the messages by place', type: 'array{message: string, errors?: array<string, list<string>>}')]
    final public function store(Request $request, Community $community): JsonResponse
    {
        $user = self::user($request);
        $program = app(CreatesPrograms::class)->create($user, $community, $request->only([...ProgramInputRules::FIELDS, 'stages']));

        return self::created(self::withPath($user, $program), 'Program created');
    }

    /**
     * Set the order of the programs, for the members and for the people who write them: every program that is not archived, the drafts
     * too, exactly once. An archived one stands after the others, and goes to the end when it is published again. A program keeps
     * its `version`: its place is not a part of it.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('programs', description: 'The cuid of every program that is not archived, exactly once, in the new order', required: true, type: 'list<string>', example: ['tz4a98xxat96iws9zmbrgj3a'])]
    #[OpenApiResponse(400, self::WRONG_FIELD, type: self::MESSAGE_WITH_ERRORS)]
    #[OpenApiResponse(403, self::FORBIDDEN, type: self::MESSAGE)]
    #[OpenApiResponse(422, 'A program is missing, archived, unknown or in the list twice (`errors.programs`), and nothing is saved', type: self::MESSAGE_WITH_ERRORS)]
    final public function reorder(Request $request, Community $community): JsonResponse
    {
        app(ReordersPrograms::class)->reorder(self::user($request), $community, $request->only(['programs']));

        return self::success('Programs reordered');
    }

    /**
     * Make a program from a course: a draft with the name and the emoji of the course, one stage for each section with its
     * title, and one step for each lesson. The lessons before the first section heading make a first stage without a title, and
     * a section without a lesson makes none. A course without sections, or with more than 12, makes one stage. The course does
     * not change, and the steps point at its lessons. The results of the stages and the outcome are still to write.
     *
     * A course that you cannot read, a space that is not a course and a cuid of nothing get the same 404.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(201, 'The new draft, with its path', type: 'array{status: string, message: string, data: '.ProgramResource::class.'}')]
    #[OpenApiResponse(403, self::FORBIDDEN.', or without `pages:read`. Or '.self::NOT_IN_THE_PLAN, type: self::MESSAGE_WITH_REASON)]
    #[OpenApiResponse(422, 'The course has more than 100 lessons, or none, or the community has 50 programs', type: self::MESSAGE)]
    final public function storeFromCourse(Request $request, Community $community, string $course): JsonResponse
    {
        $user = self::user($request);

        return self::created(self::withPath($user, app(CreatesProgramsFromCourses::class)->create($user, $community, $course)), 'Program created');
    }

    /**
     * Read a program with its path: `stages`, and in each stage its `steps`, in their order. `type` of a step is `lesson`,
     * `page`, `course`, `event`, `resource`, `space` or `link`. A stage has its `title` (null while the program has one stage),
     * its `text`, its `result`, and `counts`: its required `steps`, their `minutes` and the ones that you did (`done`), and
     * `has_result`: whether you said that you have its result. With several stages, a stage without a step to show is for the people who write the programs only.
     *
     * A program opens nothing: `can_open` says whether you can read the target of the step. An open step has `target`: the
     * page (`cuid`, `slug`, and the `space`) or the address (`url`), and its `title` is the one of the program, else the one
     * of the page. `space` has a `cuid` and a `slug`, and the `slug` only for a free preview of a space that is hidden for you. A closed step has no `target`, and a `title` only when the program gives one. It has `locked_space` when
     * the managers of its space show the space locked to you.
     *
     * `counts` also has `closed`: the required steps that you cannot open. An optional step and a step whose target was
     * deleted are in no number.
     *
     * `progress` is your own, and nobody else gets it: `started_at`, `completed_at`, `done` (the required steps that you did,
     * also before you started), `next_step` (the `cuid` of the step to go on with, null when nothing is left that you can
     * open) and `new_steps` (the required steps to do that came after you completed the program). Each step has `done`, and
     * `is_new` when it came after your start. A lesson or a page that you can open has `free_preview`: true when it is open for
     * you only as a free preview, false when you read its space. `can_start` says whether you can start the program.
     *
     * `way_in` says how you get access to a published program that you cannot start and did not start, and is null else. Its
     * `type` is `link` (the `name` and the `url` that the managers gave), `locked_space` (the first closed step whose `space`
     * shows itself locked to you) or `team`. It names no access group.
     *
     * `next_programs` is what comes next, in the order of the managers: the published programs that they name after this one, each
     * with `for_whom`, `can_start` and your own `progress`. The people who write the programs also get the drafts and the
     * archived ones there, and the `state` of each. When you completed the program and none of them is left for you to start,
     * `other_programs` says how many other programs you can start and did not start (`count`), and names the only one in
     * `program`. It is absent when there is none.
     *
     * The people who write the programs also get `state`, `version`, `door` (`members` or `groups`: who can start the program),
     * `access_groups` (the `cuid` and the `name` of each group of the door; null for a token without `groups:read`), `way_in_name`
     * and `way_in_url` (the link for the members outside the door, both or null), and for each step `own_title` (the title as the program
     * gives it, or null), `target_title` (the title of the target; null for a link and a step that you cannot open) and `gone` (the target was deleted; the members do not get this step).
     * A step that you can open also has `page_access`: what a member in no access group gets of it. `access` is `members` (its
     * space is open for every member), `free` (only its free preview opens it), `locked` (closed, and they see the name of its
     * space) or `hidden` (closed). `space_name` is the name of the space, and `can_set_free_preview`, for a lesson or a page,
     * whether you can make it a free preview and take that back (`PATCH /free-previews`).
     *
     * A token gets what a step points at with the ability to read its kind only: `pages:read` for a page, a lesson and a
     * course, `events:read`, `resources:read`, and `communities:read` for a space. Without it, `target`, `event`, `course` and
     * `resource_type` are null, `free_preview` and `page_access` are not there, and `title` is the one that the program gives, or null. The place, the type, the time and your
     * own `done` are always there. A web address is a part of the program.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, 'A token without the ability `programs:read`', type: self::MESSAGE)]
    final public function show(Request $request, Community $community, Program $program): JsonResponse
    {
        return self::success('Program', null, self::withPath(self::user($request), $program));
    }

    /**
     * Change the fields of a program. Only the fields of the request change, and null clears one. The `slug` stays after a
     * change of the title. A published program keeps its outcome (422). A save cannot take the last group out of its door (422);
     * when the groups were deleted, the other fields still change. A request that changes nothing keeps the `version`.
     *
     * With `stages`, the same request replaces the path too: both are saved, or nothing is, and the `version` rises once.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('title', description: self::TITLE, required: false, type: 'string', example: 'Notes that work')]
    #[BodyParameter('emoji', description: self::EMOJI, required: false, type: 'string|null', example: '🌱')]
    #[BodyParameter('outcome', description: self::OUTCOME, required: false, type: 'string|null', example: 'A small set of notes that you use each day')]
    #[BodyParameter('description', description: self::DESCRIPTION, required: false, type: 'string|null')]
    #[BodyParameter('stages', description: self::STAGES_WITH_WORDS, required: false, type: self::STAGES_TYPE)]
    #[BodyParameter('start_here_for', description: self::START_HERE_FOR, required: false, type: 'string|null', example: 'You are new to notes')]
    #[BodyParameter('door', description: self::DOOR, required: false, type: '"members"|"groups"', example: 'groups')]
    #[BodyParameter('access_groups', description: self::ACCESS_GROUPS, required: false, type: 'list<string>', example: ['tz4a98xxat96iws9zmbrgj3a'])]
    #[BodyParameter('way_in_name', description: self::WAY_IN_NAME, required: false, type: 'string|null', example: 'See what Gold gives you')]
    #[BodyParameter('way_in_url', description: self::WAY_IN_URL, required: false, type: 'string|null', example: 'https://example.com/gold')]
    #[BodyParameter('next_programs', description: self::NEXT_PROGRAMS, required: false, type: self::NEXT_PROGRAMS_TYPE, example: [['program' => 'tz4a98xxat96iws9zmbrgj3a', 'for_whom' => 'If you want an answer to what you write']])]
    #[BodyParameter('expected_version', description: self::EXPECTED_VERSION, required: false, type: 'int', example: 3)]
    #[OpenApiResponse(409, 'The stored version is not the `expected_version`: nothing was saved, and `data` holds the program of now', type: 'array{message: string, data: '.ProgramResource::class.'}')]
    #[OpenApiResponse(400, self::WRONG_FIELD, type: self::MESSAGE_WITH_ERRORS)]
    #[OpenApiResponse(403, self::FORBIDDEN.'. Or the program has more steps than before, and '.self::NOT_IN_THE_PLAN, type: self::MESSAGE_WITH_REASON)]
    #[OpenApiResponse(422, 'A published program would lose its outcome (`errors.outcome`) or the last group that can start it (`errors.access_groups`), an access group is not one of the community (`errors.access_groups`), a link misses its words or its address (`errors.way_in_name`, `errors.way_in_url`), "Start here" has 3 programs already or the program is archived (`errors.start_here_for`), a program of `next_programs` is not one of the community, is this one, is in the list twice, or is archived and new in it (`errors.next_programs.0.program`), or a rule refuses the path: `errors` holds the messages by place, for example `stages.0.steps.3.target`', type: self::MESSAGE_WITH_ERRORS)]
    final public function update(Request $request, Community $community, Program $program): JsonResponse
    {
        return self::saved($request, $program, 'Program saved', static fn (User $user): Program => app(UpdatesPrograms::class)
            ->update($user, $program, $request->only([...ProgramInputRules::FIELDS, 'stages', ProgramInputRules::FIELD_EXPECTED_VERSION])));
    }

    /**
     * Replace the path of a program: the whole list of its stages and their steps, in their order. A stage or a step that is
     * not in the body goes. A program has at most 12 stages, and 100 steps over all of them. Each stage has a `title` (100
     * characters), a `text` of several lines (500) and a `result` (200): what the person has at its end. A program with one
     * stage has no title of a stage (422), and the last stage that is left loses its own.
     *
     * A step can go to another stage with its `cuid`: it keeps its row and what the members marked, also when its old stage goes.
     *
     * A step with its `cuid` stays the same step: a field that is not in the entry keeps its value, null clears it, and
     * without `target` it keeps its target, also when you cannot open it. A step with another target is a new step, with the
     * words of the request only; another address of a link is a correction of the same step. A step without a `cuid` needs a
     * `target`, and a link needs a `title`.
     *
     * A 422 names the place (`stages.0.steps.3.target`). A target that you or your token cannot read, one of another community
     * and one that does not exist get the same answer. A section heading and a link space are not a step, a target is a step of
     * a program once, a lesson is not a step beside its whole course, and `only_if` is for an optional step. A program has at
     * most 20 whole courses. A published program keeps at least one required step, and with several stages a title, a result
     * and a required step in each one. The same path again keeps the `version`.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('stages', description: 'The whole path. `target` is `{"type": "page", "cuid"}` for a page or a lesson, the same with `course`, `event`, `resource` or `space`, or `{"type": "link", "url"}` for an http or https address. `minutes` goes from 1 to 1440. `required` is true by default', required: true, type: self::STAGES_TYPE, example: [['result' => 'Ten notes that link to each other', 'steps' => [['target' => ['type' => 'page', 'cuid' => 'tz4a98xxat96iws9zmbrgj3a'], 'minutes' => 10], ['target' => ['type' => 'link', 'url' => 'https://example.com/video'], 'title' => 'The video', 'required' => false, 'only_if' => 'Only if you use a tablet']]]])]
    #[BodyParameter('expected_version', description: self::EXPECTED_VERSION, required: false, type: 'int', example: 3)]
    #[OpenApiResponse(409, 'The stored version is not the `expected_version`: nothing was saved, and `data` holds the program of now', type: 'array{message: string, data: '.ProgramResource::class.'}')]
    #[OpenApiResponse(400, 'The body has another shape: `errors` holds the messages by place, for example `stages.0.steps.3.minutes`', type: self::MESSAGE_WITH_ERRORS)]
    #[OpenApiResponse(403, self::FORBIDDEN.'. Or the program has more steps than before, and '.self::NOT_IN_THE_PLAN, type: self::MESSAGE_WITH_REASON)]
    #[OpenApiResponse(422, 'A rule refuses the path, and nothing is saved: `errors` holds the messages by place, for example `stages.0.steps.3.target`, or `stages` for a limit and for what a published program needs', type: self::MESSAGE_WITH_ERRORS)]
    final public function updatePath(Request $request, Community $community, Program $program): JsonResponse
    {
        return self::saved($request, $program, 'Path saved', static fn (User $user): Program => app(SavesProgramPaths::class)
            ->save($user, $program, $request->only(['stages', 'expected_version'])));
    }

    /**
     * Show a program to the members. It needs an outcome, a step, a required step, no step that lost its target, and with the
     * door `groups` at least one group (`errors.access_groups`). With
     * several stages, each of them needs a title, a result and a required step. An archived program needs the same, and goes to
     * the end of the order. The 422 has a line for each thing that is
     * missing, by its place (`outcome`, `stages`, `stages.1.title`). The `version` rises. A second publish changes nothing.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('expected_version', description: self::EXPECTED_VERSION_TO_PUBLISH, required: false, type: 'int', example: 3)]
    #[OpenApiResponse(409, 'The stored version is not the `expected_version`: nothing was published, and `data` holds the program of now', type: 'array{message: string, data: '.ProgramResource::class.'}')]
    #[OpenApiResponse(400, self::WRONG_FIELD, type: self::MESSAGE_WITH_ERRORS)]
    #[OpenApiResponse(403, self::FORBIDDEN.'. Or '.self::NOT_IN_THE_PLAN, type: self::MESSAGE_WITH_REASON)]
    #[OpenApiResponse(422, 'The program cannot be published yet: `errors` has a line for each thing that is missing, under `outcome`, `stages`, or the place in a stage, for example `stages.1.result`', type: self::MESSAGE_WITH_ERRORS)]
    final public function publish(Request $request, Community $community, Program $program): JsonResponse
    {
        return self::saved($request, $program, 'Program published', static fn (User $user): Program => app(PublishesPrograms::class)
            ->publish($user, $program, $request->only([ProgramInputRules::FIELD_EXPECTED_VERSION])));
    }

    /**
     * Take a published program back to draft: the members no longer see it. `published_at` keeps the date of the first
     * publication, and the `version` rises. A second request changes nothing. A program with a cohort cannot go back: archive it.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, self::FORBIDDEN, type: self::MESSAGE)]
    #[OpenApiResponse(409, self::HAS_COHORTS, type: self::REFUSAL)]
    final public function unpublish(Request $request, Community $community, Program $program): JsonResponse
    {
        $user = self::user($request);

        return self::success('Program taken back to draft', null, self::withPath($user, app(UnpublishesPrograms::class)->unpublish($user, $program)));
    }

    /**
     * Archive a published program: it leaves the list of the members, "Start here" (`start_here_for` becomes null) and what comes
     * next after another program, and nobody can start it. The people who started it go on, and its page says that nobody keeps it
     * up to date. The `version` rises. A second request changes nothing. `POST .../publish` brings it back, at the end of the order.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, self::FORBIDDEN, type: self::MESSAGE)]
    #[OpenApiResponse(422, 'The program is a draft: publish it first', type: self::MESSAGE)]
    final public function archive(Request $request, Community $community, Program $program): JsonResponse
    {
        $user = self::user($request);

        return self::success('Program archived', null, self::withPath($user, app(ArchivesPrograms::class)->archive($user, $program)));
    }

    /**
     * Check a program before people start it, as it is stored. Each line has its `text`, a `code`, the `step` that it is about
     * (its `cuid`, or null), and `asks`: whether the editor asks before it publishes the program with it. The check changes
     * nothing and stops nothing. No line: the check found nothing.
     *
     * The codes: `no_group` (nobody can start it), `nobody_completes` (no group of the door opens every required step),
     * `closed` (steps that are closed for some of the people who can start), `unknown` (required steps that you cannot open, or
     * whose kind your token does not read: nothing else in the answer is about them), `draft_event`, `cancelled_event`,
     * `past_event`, `empty_course`, `no_minutes` and `long_start`. When the door is for groups: `nothing_to_try` (no lesson is
     * open for a member who is in no group) and `closed_start` (the first step is closed for them, and a later one is a free
     * preview). `quiz_not_free`: a free lesson has a quiz, which is not in the free preview. A step has the number that the
     * pages give it.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, self::FORBIDDEN, type: self::MESSAGE)]
    final public function check(Request $request, Community $community, Program $program): JsonResponse
    {
        $user = self::user($request);
        Gate::forUser($user)->authorize('manage', [Program::class, $community]);

        return self::success('Check', null, ProgramCheckLineResource::collection(ProgramCheck::of($user, $program)));
    }

    /**
     * Delete a program with its path. The pages of its steps stay. It cannot be undone. A program with a cohort cannot be deleted.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, self::FORBIDDEN, type: self::MESSAGE)]
    #[OpenApiResponse(409, self::HAS_COHORTS, type: self::REFUSAL)]
    final public function destroy(Request $request, Community $community, Program $program): Response
    {
        app(DeletesPrograms::class)->delete(self::user($request), $program);

        return self::deleted();
    }

    /**
     * The answer of a save; the program of now when another person changed it first (409): the client shows it and lets the
     * person decide
     *
     * @param  Closure(User): Program  $save
     *
     * @throws AuthenticationException
     */
    private static function saved(Request $request, Program $program, string $message, Closure $save): JsonResponse
    {
        $user = self::user($request);
        try {
            return self::success($message, null, self::withPath($user, $save($user)));
        } catch (ConflictException $e) {
            return self::conflictIssue($e->getMessage(), metadata: $e->getMetadata(), data: self::withPath($user, $program->refresh()));
        }
    }

    private static function withPath(User $user, Program $program): ProgramResource
    {
        $manages = self::manages($user, $program->community);
        ProgramPaths::load($user, new Collection([$program]), $manages);
        NextPrograms::load($user, $program, $manages);

        return $program->toResource();
    }

    private static function manages(User $user, Community $community): bool
    {
        return Gate::forUser($user)->allows('manage', [Program::class, $community]);
    }

    /**
     * @throws AuthenticationException
     */
    private static function user(Request $request): User
    {
        return $request->user() ?? throw new AuthenticationException;
    }
}
