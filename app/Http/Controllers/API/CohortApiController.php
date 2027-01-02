<?php

namespace App\Http\Controllers\API;

use App\Actions\Cohorts\CohortInputRules;
use App\Constants;
use App\Contracts\Cohorts\ClosesCohorts;
use App\Contracts\Cohorts\CreatesCohorts;
use App\Contracts\Cohorts\DeletesCohorts;
use App\Contracts\Cohorts\OpensCohorts;
use App\Contracts\Cohorts\SetsCohortHosts;
use App\Contracts\Cohorts\UpdatesCohorts;
use App\Exceptions\ConflictException;
use App\Http\Controllers\Controller;
use App\Http\Resources\AuthorResource;
use App\Http\Resources\CohortResource;
use App\Models\Cohort;
use App\Models\Community;
use App\Models\Program;
use App\Models\User;
use App\Support\CohortAccess;
use App\Support\CohortHosts;
use App\Support\Pagination;
use App\Traits\ApiResponses;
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
 * The cohorts of a program (#2062, ADR 0108): one run of it with a group of people, with its dates and its hosts. The people who write the
 * programs make a cohort, name its hosts and delete it; the hosts change, open and close it too.
 *
 * A cohort that the caller does not know of answers as one that does not exist: the binding of `{cohort}` (CohortAccess::bindRoute). Changes
 * are delegated to the actions (ADR 0006).
 */
class CohortApiController extends Controller
{
    use ApiResponses;

    private const string TITLE = 'Title of the cohort ('.Constants::MAX_LENGTH_COHORT_TITLE.' characters at most, one line)';

    private const string STARTS_ON = 'The first day, as `YYYY-MM-DD`';

    private const string ENDS_ON = 'The last day, a day of the cohort. Not before the first day, and at most '.Constants::MAX_DAYS_PER_COHORT.' days in all';

    private const string TIME_ZONE = 'The IANA time zone of the days. Without it, a new cohort takes yours';

    private const string ENTRY = 'Who can enter: `named` for the people with a kept place (the default), then nobody else knows of the cohort; or `door` for each person who can start the program, and every member of the community then reads the open cohort';

    private const string ENTRY_UNTIL = 'The last day of the entry by the door, not after the last day. Null: the last day of the cohort. Without it, a new cohort takes the day that is 7 days after the first one, and a change of the first day moves it by the same number of days';

    private const string PLACES = 'How many people can enter, 1 to '.Constants::MAX_PLACES_PER_COHORT.'. The hosts take no place. Null for no limit';

    private const string HOSTS = 'The cuids of the members who lead the cohort, 1 to '.Constants::MAX_HOSTS_PER_COHORT.'. The list replaces the one that is stored';

    private const string VERSION_AT = 'The `updated_at` that you read before the change. The request answers 409 when somebody changed the cohort since, and nothing is saved. Without it, the request replaces what is stored';

    private const string MESSAGE = 'array{message: string}';

    private const string MESSAGE_WITH_ERRORS = 'array{message: string, errors: array<string, list<string>>}';

    private const string WRONG_FIELD = 'A field has another shape: `errors` holds the messages by field';

    private const string WRITERS_ONLY = 'A member without the right to write the programs, or a token without the ability `programs:write`';

    private const string RUNNERS_ONLY = 'A member who is not a host of the cohort and has no right to write the programs, or a token without the ability `programs:write`';

    private const string NOT_IN_THE_PLAN = '. Or the plan of the community has no cohorts. `metadata.reason` then says it: `plan_required` for the owner and the admins (a token needs `communities:read` too), with the `plan` that has them, or null, and `plan_url` when there is one, and `not_available` for everybody else';

    private const string PLAN_REASON = 'array{message: string, metadata: array{reason: "plan_required"|"not_available", feature?: "cohorts", plan?: string|null, plan_url?: string}|null}';

    private const string REFUSAL = 'array{message: string, metadata: array{reason: string}}';

    /**
     * List the cohorts of a program that you know of, the one that starts first at the top. The people who write the programs (owner, admins,
     * moderators with the "manage spaces" right) get all of them. A host gets theirs in every state. Every other member gets the open ones with
     * the `entry` `door`. The list does not name the others.
     *
     * The days are days of `time_zone`. `phase` is `coming`, `running` or `ended` today. `places` is null without a limit. `state` (`draft`,
     * `open` or `closed`), `entry` and `opened_at` are for the people who run the cohort only.
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('limit', description: 'Number of cohorts (default 20, maximum 100)', type: 'int', example: 20)]
    #[QueryParameter('offset', description: 'Number of cohorts to skip', type: 'int', example: 0)]
    #[OpenApiResponse(403, 'A token without the ability `programs:read`', type: self::MESSAGE)]
    final public function index(Request $request, Community $community, Program $program): JsonResponse
    {
        $user = self::user($request);
        $cohorts = $program->cohorts()->orderBy('starts_on')->orderBy('id');
        $page = Pagination::fromRequest($request, CohortAccess::PER_PAGE)->apply(Gate::forUser($user)->allows('manage', [Program::class, $community]) ? $cohorts : $cohorts->knownTo($user));
        CohortAccess::load($user, $program, $page['items']);

        return self::success('Cohorts', $page['metadata'], $page['items']->toResourceCollection());
    }

    /**
     * Make a cohort of a published program: a draft that only you, its hosts and the people who write the programs know of. The title and the two
     * days are enough. Without `hosts`, you are the host. Nobody gets a message.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('title', description: self::TITLE, required: true, type: 'string', example: 'Spring 2027')]
    #[BodyParameter('starts_on', description: self::STARTS_ON, required: true, type: 'string', example: '2027-03-01')]
    #[BodyParameter('ends_on', description: self::ENDS_ON, required: true, type: 'string', example: '2027-04-11')]
    #[BodyParameter('time_zone', description: self::TIME_ZONE, required: false, type: 'string', example: 'Europe/Brussels')]
    #[BodyParameter('entry', description: self::ENTRY, required: false, type: '"named"|"door"', example: 'named')]
    #[BodyParameter('entry_until', description: self::ENTRY_UNTIL, required: false, type: 'string|null', example: '2027-03-08')]
    #[BodyParameter('places', description: self::PLACES, required: false, type: 'int|null', example: 20)]
    #[BodyParameter('hosts', description: self::HOSTS, required: false, type: 'list<string>', example: ['tz4a98xxat96iws9zmbrgj3a'])]
    #[OpenApiResponse(400, self::WRONG_FIELD, type: self::MESSAGE_WITH_ERRORS)]
    #[OpenApiResponse(403, self::WRITERS_ONLY.self::NOT_IN_THE_PLAN, type: self::PLAN_REASON)]
    #[OpenApiResponse(409, 'The program is a draft or is archived (`metadata.reason` is `program_not_published`)', type: self::REFUSAL)]
    #[OpenApiResponse(422, 'The days do not fit together (`errors.ends_on`, `errors.entry_until`)', type: self::MESSAGE_WITH_ERRORS)]
    final public function store(Request $request, Community $community, Program $program): JsonResponse
    {
        $user = self::user($request);
        $cohort = app(CreatesCohorts::class)->create($user, $program, $request->only([...CohortInputRules::FIELDS, CohortHosts::FIELD]));

        return self::created(self::read($user, $cohort), 'Cohort created');
    }

    /**
     * Read one cohort, with the fields of the list.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, 'A token without the ability `programs:read`', type: self::MESSAGE)]
    final public function show(Request $request, Community $community, Program $program, Cohort $cohort): JsonResponse
    {
        return self::success('Cohort', null, self::read(self::user($request), $cohort));
    }

    /**
     * Change some fields of a cohort, in every state: for its hosts and for the people who write the programs. A field that is absent stays. The
     * hosts have a route of their own. When the plan of the community has no cohorts, a cohort that was opened gets no later last day and no more
     * days in all: it goes on to the last day that it has.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('title', description: self::TITLE, required: false, type: 'string', example: 'Spring 2027')]
    #[BodyParameter('starts_on', description: self::STARTS_ON, required: false, type: 'string', example: '2027-03-08')]
    #[BodyParameter('ends_on', description: self::ENDS_ON, required: false, type: 'string', example: '2027-04-18')]
    #[BodyParameter('time_zone', description: self::TIME_ZONE, required: false, type: 'string', example: 'Europe/Brussels')]
    #[BodyParameter('entry', description: self::ENTRY, required: false, type: '"named"|"door"', example: 'door')]
    #[BodyParameter('entry_until', description: self::ENTRY_UNTIL, required: false, type: 'string|null', example: '2027-03-15')]
    #[BodyParameter('places', description: self::PLACES, required: false, type: 'int|null', example: 25)]
    #[BodyParameter('version_at', description: self::VERSION_AT, required: false, type: 'string', example: '2027-02-01T10:00:00.000000Z')]
    #[OpenApiResponse(400, self::WRONG_FIELD, type: self::MESSAGE_WITH_ERRORS)]
    #[OpenApiResponse(403, self::RUNNERS_ONLY.self::NOT_IN_THE_PLAN, type: self::PLAN_REASON)]
    #[OpenApiResponse(409, 'Somebody changed the cohort since `version_at` (`metadata.reason` is `cohort_changed`), or it is one by the door that opens a space that you cannot open (`cohort_spaces`): `data` holds the cohort of now', type: 'array{message: string, metadata: array{reason: "cohort_changed"|"cohort_spaces"}, data: '.CohortResource::class.'}')]
    #[OpenApiResponse(422, 'The days do not fit together (`errors.ends_on`, `errors.entry_until`), or there are fewer places than people and kept places (`errors.places`)', type: self::MESSAGE_WITH_ERRORS)]
    final public function update(Request $request, Community $community, Program $program, Cohort $cohort): JsonResponse
    {
        $user = self::user($request);
        try {
            $saved = app(UpdatesCohorts::class)->update($user, $cohort, $request->only([...CohortInputRules::FIELDS, CohortInputRules::FIELD_VERSION_AT]));
        } catch (ConflictException $e) {
            return self::conflictIssue($e->getMessage(), metadata: $e->getMetadata(), data: self::read($user, Cohort::query()->findOrFail($cohort->id)));
        }

        return self::success('Cohort saved', null, self::read($user, $saved));
    }

    /**
     * Delete a cohort in any state, with the access that it gave: for the people who write the programs. What the people did in the program
     * stays. There is no undo.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, self::WRITERS_ONLY, type: self::MESSAGE)]
    final public function destroy(Request $request, Community $community, Program $program, Cohort $cohort): Response
    {
        app(DeletesCohorts::class)->delete(self::user($request), $cohort);

        return self::deleted();
    }

    /**
     * Open a cohort: a draft, or one that is closed. For its hosts and for the people who write the programs. Each person with a kept place gets one
     * message now, and an email. A second request changes nothing.
     * A cohort that is open goes on to the last day that it has, also when the plan of the community has no cohorts any more.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, self::RUNNERS_ONLY.self::NOT_IN_THE_PLAN, type: self::PLAN_REASON)]
    #[OpenApiResponse(409, 'The state refuses it. `metadata.reason` says why: `cohort_ended` (the last day is over), `program_not_published`, `cohort_no_host` or `cohort_spaces` (it opens a space that you cannot open)', type: self::REFUSAL)]
    final public function open(Request $request, Community $community, Program $program, Cohort $cohort): JsonResponse
    {
        $user = self::user($request);

        return self::success('Cohort opened', null, self::read($user, app(OpensCohorts::class)->open($user, $cohort)));
    }

    /**
     * Close a cohort: nobody new can enter, and the people who are in it stay. For its hosts and for the people who write the programs. A second
     * request changes nothing.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, self::RUNNERS_ONLY, type: self::MESSAGE)]
    #[OpenApiResponse(409, 'The cohort is a draft (`metadata.reason` is `cohort_draft`)', type: self::REFUSAL)]
    final public function close(Request $request, Community $community, Program $program, Cohort $cohort): JsonResponse
    {
        $user = self::user($request);

        return self::success('Cohort closed', null, self::read($user, app(ClosesCohorts::class)->close($user, $cohort)));
    }

    /**
     * Name the hosts of a cohort: the whole list. For the people who write the programs, so a host names nobody. A person who is not in the list
     * any more has no right on the cohort from now on. The people who are in it get a message with the name of each new host, one time in 14 days
     * for the same host.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(409, 'The cohort opens a space that you cannot open, so you name no new host (`metadata.reason` is `cohort_spaces`)', type: self::REFUSAL)]
    #[BodyParameter('hosts', description: self::HOSTS, required: true, type: 'list<string>', example: ['tz4a98xxat96iws9zmbrgj3a'])]
    #[OpenApiResponse(400, 'The list is empty or too long, or one of the people is not a member of the community (`errors.hosts`)', type: self::MESSAGE_WITH_ERRORS)]
    #[OpenApiResponse(403, self::WRITERS_ONLY, type: self::MESSAGE)]
    final public function setHosts(Request $request, Community $community, Program $program, Cohort $cohort): JsonResponse
    {
        $saved = app(SetsCohortHosts::class)->set(self::user($request), $cohort, $request->only([CohortHosts::FIELD]));

        return self::success('Hosts saved', null, AuthorResource::collection($saved->hosts));
    }

    private static function read(User $user, Cohort $cohort): CohortResource
    {
        CohortAccess::load($user, $cohort->program, new Collection([$cohort]));

        return $cohort->toResource();
    }

    /**
     * @throws AuthenticationException
     */
    private static function user(Request $request): User
    {
        return $request->user() ?? throw new AuthenticationException;
    }
}
