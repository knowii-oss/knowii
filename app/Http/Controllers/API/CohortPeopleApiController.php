<?php

namespace App\Http\Controllers\API;

use App\Actions\Cohorts\EnterCohort;
use App\Actions\Cohorts\KeepCohortPlaces;
use App\Constants;
use App\Contracts\Cohorts\EntersCohorts;
use App\Contracts\Cohorts\KeepsCohortPlaces;
use App\Exceptions\ConflictException;
use App\Http\Controllers\Controller;
use App\Http\Resources\CohortResource;
use App\Http\Resources\UserCohortResource;
use App\Models\Cohort;
use App\Models\CohortMember;
use App\Models\CohortPlace;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\Program;
use App\Models\User;
use App\Support\CohortAccess;
use App\Support\Pagination;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The people of a cohort (#2063, ADR 0108): a person enters it, leaves it or says "No, thank you"; its hosts and the people who write the
 * programs keep places and take people out. Nobody enters for another person.
 *
 * A cohort that the caller does not know of answers as one that does not exist: the binding of `{cohort}` (CohortAccess::bindRoute). Changes
 * are delegated to the actions (ADR 0006).
 */
class CohortPeopleApiController extends Controller
{
    use ApiResponses;

    private const string MESSAGE = 'array{message: string}';

    private const string MESSAGE_WITH_ERRORS = 'array{message: string, errors: array<string, list<string>>}';

    private const string NO_WRITE = 'A token without the ability `programs:write`';

    private const string RUNNERS_ONLY = 'A member who is not a host of the cohort and has no right to write the programs, or a token without the ability `programs:write`';

    private const string LIST_IN = 'in';

    private const string LIST_KEPT = 'kept';

    private const string LIST_ENDED = 'ended';

    /**
     * List your cohorts, in all your communities: the ones that you are in, the ones that you host, and the open ones with a kept place for you
     * that you did not answer. The ones that are over come last, and in each part the one that starts first.
     *
     * Each one has the fields of `GET .../cohorts/{cohort}`, with its `program` and its `community`. The fields for who runs a cohort are there
     * for its hosts only.
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('limit', description: 'Number of cohorts (default 20, maximum 100)', type: 'int', example: 20)]
    #[QueryParameter('offset', description: 'Number of cohorts to skip (default 0)', type: 'int', example: 0)]
    #[OpenApiResponse(403, 'A token without the ability `programs:read`', type: self::MESSAGE)]
    final public function mine(Request $request): JsonResponse
    {
        $user = self::user($request);
        $page = Pagination::fromRequest($request, CohortAccess::PER_PAGE)->apply(CohortAccess::ofPerson($user));
        CohortAccess::loadForPerson($user, $page['items']);

        return self::success('Your cohorts', $page['metadata'], $page['items']->toResourceCollection(UserCohortResource::class));
    }

    /**
     * Enter a cohort: yes, I take my place. You send back the `notice.key` of `GET .../cohorts/{cohort}`, the word of the text "Who sees what you
     * do" that you read. From then on its hosts can see which steps of the program you did. The answer is the cohort, with the date of your
     * yes and the number of that text in `mine`. The entry also starts the program, when you did not start it. A second yes changes nothing.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter(EnterCohort::FIELD_NOTICE_KEY, description: 'The `notice.key` of the cohort that you read', required: true, type: 'string', example: '1-5f2b8c0d9e1a4b7c6d3e2f1a0b9c8d7e')]
    #[OpenApiResponse(400, 'The word of the notice is missing (`errors.notice_key`)', type: self::MESSAGE_WITH_ERRORS)]
    #[OpenApiResponse(403, self::NO_WRITE, type: self::MESSAGE)]
    #[OpenApiResponse(409, 'You cannot enter now. `data` holds the cohort of now, and `metadata.reason` says why: `cohort_full`, `cohort_closed`, `cohort_ended`, `cohort_draft`, `cohort_entry_over`, `cohort_named` (only for people with a kept place), `taken_out` (only a host lets you in again), `program_door` (you cannot start the program), `is_host`, or `notice_changed` (the hosts, the days or the text changed since you read it: read `data.notice` and send its key)', type: 'array{message: string, metadata: array{reason: string}, data: '.CohortResource::class.'}')]
    final public function enter(Request $request, Community $community, Program $program, Cohort $cohort): JsonResponse
    {
        $user = self::user($request);
        try {
            $entered = app(EntersCohorts::class)->enter($user, $cohort, $request->only([EnterCohort::FIELD_NOTICE_KEY]));
        } catch (ConflictException $e) {
            return self::conflictIssue($e->getMessage(), metadata: $e->getMetadata(), data: self::read($user, $program, Cohort::query()->findOrFail($cohort->id)));
        }

        return self::success('You are in this cohort', null, self::read($user, $program, $entered));
    }

    /**
     * Leave a cohort. You lose its spaces, and its hosts read nothing of your steps from now on, only that you left. Your program goes on with
     * what you did. To come back, you enter again, when the cohort lets you in. For a person who is not in it, nothing changes.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, self::NO_WRITE, type: self::MESSAGE)]
    final public function leave(Request $request, Community $community, Program $program, Cohort $cohort): Response
    {
        app(EntersCohorts::class)->leave(self::user($request), $cohort);

        return self::deleted();
    }

    /**
     * Say "No, thank you" to the place that a host keeps for you: it is free again, and the hosts read it. A host can keep a place for you again:
     * you read it in the cohort and in the same line of your notifications, and you get at most one email about a place in this cohort in 14 days.
     * Without a kept place, nothing changes.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, self::NO_WRITE, type: self::MESSAGE)]
    final public function decline(Request $request, Community $community, Program $program, Cohort $cohort): Response
    {
        app(EntersCohorts::class)->decline(self::user($request), $cohort);

        return self::deleted();
    }

    /**
     * List the people of a cohort, by name. `state` says which ones: `in` (the default) for its people, its hosts and who writes the programs;
     * `kept` for its hosts and who writes the programs, with the "No, thank you" in `declined_at`; `ended`, who left and who was taken out, for its
     * hosts only, with the day and the reason of the end. With `people`, only who of them is in that list. Never what a person did in the program.
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('state', description: 'Which people: `in`, `kept` or `ended`', type: '"in"|"kept"|"ended"', example: 'in')]
    #[QueryParameter('people', description: 'Only these members: their cuids, comma separated, '.Constants::PAGINATION_MAX_LIMIT.' at most', type: 'string', example: 'tz4a98xxat96iws9zmbrgj3a')]
    #[QueryParameter('limit', description: 'Number of people (default 20, maximum 100)', type: 'int', example: 20)]
    #[QueryParameter('offset', description: 'Number of people to skip (default 0)', type: 'int', example: 0)]
    #[OpenApiResponse(400, 'A `state` that does not exist (`errors.state`), or more than '.Constants::PAGINATION_MAX_LIMIT.' people (`errors.people`)', type: self::MESSAGE_WITH_ERRORS)]
    #[OpenApiResponse(403, 'You may not read this list, or the token has no ability `programs:read`', type: self::MESSAGE)]
    final public function index(Request $request, Community $community, Program $program, Cohort $cohort): JsonResponse
    {
        $user = self::user($request);
        $asked = $request->query('people');
        /** @var array{state?: string, people?: list<string>} $query */
        $query = Validator::make([...$request->query(), ...(is_string($asked) ? ['people' => explode(',', $asked)] : [])], [
            'state' => ['sometimes', 'string', Rule::in([self::LIST_IN, self::LIST_KEPT, self::LIST_ENDED])],
            'people' => ['sometimes', 'array', 'list', 'max:'.Constants::PAGINATION_MAX_LIMIT],
            'people.*' => ['string'],
        ])->validate();
        $list = $query['state'] ?? self::LIST_IN;
        Gate::forUser($user)->authorize(match ($list) {
            self::LIST_KEPT => 'change',
            self::LIST_ENDED => 'lead',
            default => 'seePeople',
        }, $cohort);

        $pagination = Pagination::fromRequest($request, CohortAccess::PER_PAGE);
        $only = $query['people'] ?? null;
        $among = static fn (Builder $all): Builder => $all->whereIn('user_id', User::query()->whereIn('cuid', $only ?? [])->select('id'));
        $page = $list === self::LIST_KEPT
            ? $pagination->apply(CohortPlace::query()->where('cohort_id', $cohort->id)->when($only !== null, $among)->with('user')->orderBy(self::nameOf('cohort_places'))->orderBy('user_id'))
            : $pagination->apply(CohortMember::query()->where('cohort_id', $cohort->id)->when($only !== null, $among)->with('user')->orderBy(self::nameOf('cohort_members'))->orderBy('user_id')
                ->when($list === self::LIST_IN, static fn (Builder $in): Builder => $in->whereNull('ended_at'))
                // Who was taken out and left the community is not named. The owner has no row as a member
                ->when($list === self::LIST_ENDED, static fn (Builder $ended): Builder => $ended->whereNotNull('ended_at')
                    ->where(static fn (Builder $here): Builder => $here->where('user_id', $community->owner_id)->orWhereIn('user_id', CommunityMember::query()->where('community_id', $community->id)->select('user_id')))));

        return self::success('People of the cohort', $page['metadata'], $page['items']->toResourceCollection());
    }

    /**
     * Keep a place for members of the community: for all of them, or for nobody when one cannot have it. A kept place counts as a place until the
     * person answers. Each of them gets one message: in an open cohort now, in a draft when it opens, and at most one line and one email
     * in 14 days for the same cohort. A person who said "No, thank you", who left or who was taken out can
     * have a place again. One who is in the cohort, or who has a place, keeps what they have. The answer is the cohort.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter(KeepCohortPlaces::FIELD_PEOPLE, description: 'The cuids of the members, 1 to '.Constants::MAX_COHORT_PLACES_AT_ONCE, required: true, type: 'list<string>', example: ['tz4a98xxat96iws9zmbrgj3a'])]
    #[OpenApiResponse(400, 'The list is empty or too long, or one of the people is not a member of the community (`errors.people`)', type: self::MESSAGE_WITH_ERRORS)]
    #[OpenApiResponse(403, self::RUNNERS_ONLY, type: self::MESSAGE)]
    #[OpenApiResponse(409, 'Nobody got a place. `metadata.reason` says why: `cohort_full`, `cohort_ended` or `is_host` (one of them is a host), or `cohort_spaces` (the cohort opens a space that you cannot open)', type: 'array{message: string, metadata: array{reason: string}}')]
    final public function keep(Request $request, Community $community, Program $program, Cohort $cohort): JsonResponse
    {
        $user = self::user($request);

        return self::success('Places kept', null, self::read($user, $program, app(KeepsCohortPlaces::class)->keep($user, $cohort, $request->only([KeepCohortPlaces::FIELD_PEOPLE]))));
    }

    /**
     * Take a kept place back, also one with a "No, thank you". The person gets no message. For a person without one, nothing changes.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, self::RUNNERS_ONLY, type: self::MESSAGE)]
    final public function takeBack(Request $request, Community $community, Program $program, Cohort $cohort, string $userCuid): Response
    {
        app(KeepsCohortPlaces::class)->takeBack(self::user($request), $cohort, $userCuid);

        return self::deleted();
    }

    /**
     * Take a person out of a cohort: they lose its spaces at once, and keep their program. They can enter again only when a host keeps a place for
     * them, and they get one message without a reason.
     *
     * @throws AuthenticationException
     */
    #[OpenApiResponse(403, self::RUNNERS_ONLY, type: self::MESSAGE)]
    #[OpenApiResponse(409, 'The person is not in the cohort now, for example because they left it a moment ago: nothing changed (`metadata.reason`: `not_in_cohort`)', type: 'array{message: string, metadata: array{reason: string}}')]
    final public function takeOut(Request $request, Community $community, Program $program, Cohort $cohort, string $userCuid): Response
    {
        app(KeepsCohortPlaces::class)->takeOut(self::user($request), $cohort, $userCuid);

        return self::deleted();
    }

    /**
     * @return Builder<User>
     */
    private static function nameOf(string $table): Builder
    {
        return User::query()->selectRaw('lower(name)')->whereColumn('users.id', "{$table}.user_id");
    }

    private static function read(User $user, Program $program, Cohort $cohort): CohortResource
    {
        CohortAccess::load($user, $program, new Collection([$cohort]));

        return CohortResource::make($cohort);
    }

    /**
     * @throws AuthenticationException
     */
    private static function user(Request $request): User
    {
        return $request->user() ?? throw new AuthenticationException;
    }
}
