<?php

namespace App\Http\Controllers\Inertia;

use App\Contracts\Programs\FollowsPrograms;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiNoAccessKind;
use App\Enums\KnowiiPlanGate;
use App\Enums\KnowiiProgramState;
use App\Http\Resources\CohortResource;
use App\Http\Resources\ProgramResource;
use App\Models\Cohort;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\User;
use App\Support\CohortPages;
use App\Support\CommunityRoles;
use App\Support\Features;
use App\Support\NextPrograms;
use App\Support\NoAccess;
use App\Support\PlanGate;
use App\Support\ProgramAccess;
use App\Support\ProgramCompletion;
use App\Support\ProgramPaths;
use App\Support\ProgramProgress;
use App\Support\ProgramTargets;
use App\Support\ProgramWayIn;
use App\Support\SpaceTree;
use App\Support\Visit;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Response as InertiaResponse;
use Laravel\Jetstream\Jetstream;

/**
 * The pages of the programs (#1862, ADR 0085): the catalog of a community, the page of one program, and the editor for the
 * people who write the programs (#1863). A person who
 * is not a member gets the answer of the member directory, but for the page of one program (#1883). A member gets a missing page for a draft, for a program that does
 * not exist and in a personal community.
 *
 * Every prop is a closure: a reload after a live event builds only the props that it asks for.
 */
class ProgramController extends Controller
{
    // WARNING: aligned with PROGRAM_WORDS.programGone (program-words.ts)
    private const string PROGRAM_GONE = 'This program is not here now.';

    /**
     * The published programs, in the order of the managers, with their numbers and without their steps. The people who write
     * the programs get the drafts and the archived ones too.
     */
    public function index(Request $request, string $communitySlug): InertiaResponse
    {
        [$community, $reader] = self::open($request, $communitySlug);
        ProgramAccess::ensureListIsVisible($reader, $community);
        // Two props ask for it, and a reload can ask for one of them: the role is read when the first one asks
        $known = null;
        $isEmpty = false;
        $canManage = static function () use (&$known, $reader, $community): bool {
            return $known ??= self::manages($reader, $community);
        };

        // WARNING: aligned with the props of Pages/Programs/Index.tsx
        return Jetstream::inertia()->render($request, 'Programs/Index', [
            ...self::shell($request, $community),
            'programs' => static function () use ($community, $reader, $canManage, &$isEmpty): ResourceCollection {
                $manages = $canManage();
                $programs = $community->programs()->unless($manages, static fn (Builder $all): Builder => $all->where('state', KnowiiProgramState::Published))->orderBy('position')->orderBy('id')->get();
                $isEmpty = $programs->isEmpty();
                $programs->each(static fn (Program $program) => $program->setRelation('community', $community));
                ProgramPaths::counts($reader, $programs, $manages);
                ProgramProgress::dates($reader, $programs);
                ProgramWayIn::loadList($reader, $community, $programs);
                $programs->each(static function (Program $program) use ($manages): void {
                    $program->readerManages = $manages;
                });

                return $programs->toResourceCollection();
            },
            'canManage' => $canManage,
            // For the empty catalog only, after `programs`: the way to a first program from a course
            'course' => static function () use ($community, $reader, $canManage, &$isEmpty): ?array {
                return $isEmpty && $canManage() ? ProgramTargets::courseForProgram($reader, $community) : null;
            },
            ...PlanGate::closed($community, $reader, KnowiiPlanGate::Programs),
        ]);
    }

    /**
     * One program with its path, as this reader gets it: a closed step gives nothing of its target. A person who is not a member
     * of an open community gets "Join" (#1883), before the program is read.
     */
    public function show(Request $request, string $communitySlug, string $programSlug): InertiaResponse
    {
        [$community, $reader] = self::open($request, $communitySlug, KnowiiNoAccessKind::Program);
        [$manages, $program] = self::find($reader, $community, $programSlug);

        return self::page($request, $community, $reader, $program, $manages);
    }

    /**
     * The address of a cohort (#2063, design 3.1): for a person who is in it, the page of the program with this cohort, so one of before
     * stays in reach. For everybody else who knows of it, the page with the notice. Nobody else learns that it exists.
     */
    public function cohort(Request $request, string $communitySlug, string $programSlug, string $cohortSlug): InertiaResponse
    {
        [$community, $reader] = self::open($request, $communitySlug);
        [$manages, $program] = self::find($reader, $community, $programSlug);
        $cohort = CommunityRoles::withKnownReader($reader, $community, static fn (): Cohort => CohortPages::findBySlug($reader, $program, $cohortSlug));
        if ($cohort->seat?->isIn() === true) {
            return self::page($request, $community, $reader, $program, $manages, $cohort);
        }

        return self::cohortPage($request, $community, $reader, $program, $manages, $cohort);
    }

    /**
     * The page of the hosts (#2064) at an address of its own: a person who is in the cohort and writes the programs gets the page of the program at
     * the other one
     */
    public function cohortHost(Request $request, string $communitySlug, string $programSlug, string $cohortSlug): InertiaResponse
    {
        [$community, $reader] = self::open($request, $communitySlug);
        [$manages, $program] = self::find($reader, $community, $programSlug);
        $cohort = CommunityRoles::withKnownReader($reader, $community, static fn (): Cohort => CohortPages::findBySlug($reader, $program, $cohortSlug));
        Gate::forUser($reader)->authorize('change', $cohort);

        return self::cohortPage($request, $community, $reader, $program, $manages, $cohort);
    }

    private static function cohortPage(Request $request, Community $community, User $reader, Program $program, bool $manages, Cohort $cohort): InertiaResponse
    {
        // WARNING: aligned with the props of Pages/Programs/Cohort.tsx
        return Jetstream::inertia()->render($request, 'Programs/Cohort', [
            ...self::shell($request, $community),
            'program' => self::withoutSteps($reader, $community, $program, $manages),
            'cohort' => static fn (): JsonResource => $cohort->toResource(),
            // Who names the hosts and deletes it (#2064): a host who does not write the programs does not
            'canManage' => $manages,
        ]);
    }

    /**
     * "New cohort" (#2064, design 4.1): the form with nothing in it, for the people who write the programs. Nothing is stored before "Make the
     * cohort", which is the API. Only a published program has one.
     */
    public function createCohort(Request $request, string $communitySlug, string $programSlug): InertiaResponse|RedirectResponse
    {
        [$community, $reader] = self::open($request, $communitySlug);
        [$manages, $program] = self::find($reader, $community, $programSlug);
        Gate::forUser($reader)->authorize('manage', [Program::class, $community]);
        if ($program->state !== KnowiiProgramState::Published) {
            return redirect()->route('programs.show', ['communitySlug' => $community->slug, 'programSlug' => $program->slug], Response::HTTP_SEE_OTHER);
        }

        return self::cohortForm($request, $community, self::withoutSteps($reader, $community, $program, $manages), null, PlanGate::closed($community, $reader, KnowiiPlanGate::Cohorts));
    }

    /**
     * The settings of a cohort in the same form, for its hosts and the people who write the programs
     */
    public function editCohort(Request $request, string $communitySlug, string $programSlug, string $cohortSlug): InertiaResponse
    {
        [$community, $reader] = self::open($request, $communitySlug);
        [$manages, $program] = self::find($reader, $community, $programSlug);
        $cohort = CommunityRoles::withKnownReader($reader, $community, static fn (): Cohort => CohortPages::findBySlug($reader, $program, $cohortSlug));
        Gate::forUser($reader)->authorize('change', $cohort);

        return self::cohortForm($request, $community, self::withoutSteps($reader, $community, $program, $manages), $cohort);
    }

    /**
     * @param  Closure(): ProgramResource  $program
     * @param  array{closed_gates?: Closure}  $closed  What the plan of the community does not give (#1910)
     */
    private static function cohortForm(Request $request, Community $community, Closure $program, ?Cohort $cohort, array $closed = []): InertiaResponse
    {
        // WARNING: aligned with the props of Pages/Programs/CohortForm.tsx
        return Jetstream::inertia()->render($request, 'Programs/CohortForm', [...self::shell($request, $community), ...$closed, 'program' => $program, 'cohort' => static fn (): ?JsonResource => $cohort?->toResource()]);
    }

    /**
     * The program with its numbers and the dates of the reader, for a page that does not show the path
     *
     * @return Closure(): ProgramResource
     */
    private static function withoutSteps(User $reader, Community $community, Program $program, bool $manages): Closure
    {
        return static fn (): ProgramResource => CommunityRoles::withKnownReader($reader, $community, static function () use ($reader, $community, $program, $manages): ProgramResource {
            $programs = new Collection([$program]);
            ProgramPaths::counts($reader, $programs, $manages);
            ProgramProgress::dates($reader, $programs);
            ProgramWayIn::loadList($reader, $community, $programs);

            return $program->toResource();
        });
    }

    private static function page(Request $request, Community $community, User $reader, Program $program, bool $manages, ?Cohort $cohort = null): InertiaResponse
    {
        // WARNING: aligned with the props of Pages/Programs/Show.tsx
        return Jetstream::inertia()->render($request, 'Programs/Show', [
            ...self::shell($request, $community),
            'program' => static fn (): ProgramResource => CommunityRoles::withKnownReader($reader, $community, static function () use ($request, $reader, $program, $manages): ProgramResource {
                $programs = new Collection([$program]);
                ProgramPaths::load($reader, $programs, $manages);
                // The managers can take the last open step out: the program is then complete without a mark (#1864)
                $progress = $program->progress;
                if (Visit::isMade($request) && $progress?->startedAt !== null && $progress->completedAt === null && $progress->isComplete($program)) {
                    ProgramCompletion::settleNow($reader, $program);
                    ProgramProgress::load($reader, $programs);
                }
                NextPrograms::load($reader, $program, $manages);

                return $program->toResource();
            }),
            // The cohorts that the page shows, in its order (#2063): the one of the reader first
            'cohorts' => static fn (): ResourceCollection => CommunityRoles::withKnownReader($reader, $community, static fn (): ResourceCollection => CohortPages::ofProgram($reader, $program, $manages, $cohort)->toResourceCollection(CohortResource::class)),
            // The ones that are over (#2064), for who runs them
            'cohortsOver' => static fn (): ResourceCollection => CommunityRoles::withKnownReader($reader, $community, static fn (): ResourceCollection => CohortPages::over($reader, $program, $manages)->toResourceCollection(CohortResource::class)),
            // "New cohort" (#2064): the plan of the community can still close it, and says so
            'canMakeCohort' => $manages && $program->state === KnowiiProgramState::Published && Features::exists(KnowiiFeature::Cohorts),
            ...($manages && Features::exists(KnowiiFeature::Cohorts) ? PlanGate::closed($community, $reader, KnowiiPlanGate::Cohorts) : []),
        ]);
    }

    /**
     * The editor with nothing in it. Nothing is stored before the first save, which is the API (`POST .../programs`)
     */
    public function create(Request $request, string $communitySlug): InertiaResponse
    {
        [$community, $reader] = self::open($request, $communitySlug);
        ProgramAccess::ensureListIsVisible($reader, $community);
        Gate::forUser($reader)->authorize('manage', [Program::class, $community]);

        return self::editor($request, $community, PlanGate::closed($community, $reader, KnowiiPlanGate::Programs), static fn (): ?ProgramResource => null, static fn (): ?array => ProgramTargets::courseForProgram($reader, $community));
    }

    /**
     * The editor of one program: a member who does not write the programs gets the missing page of a draft, and 403 for a
     * program that they can read. A step that this person cannot open is closed here too
     */
    public function edit(Request $request, string $communitySlug, string $programSlug): InertiaResponse
    {
        [$community, $reader] = self::open($request, $communitySlug);
        [, $program] = self::find($reader, $community, $programSlug);
        Gate::forUser($reader)->authorize('manage', [Program::class, $community]);

        return self::editor($request, $community, PlanGate::closed($community, $reader, KnowiiPlanGate::Steps), static function () use ($reader, $program): ProgramResource {
            ProgramPaths::load($reader, new Collection([$program]), true);
            NextPrograms::load($reader, $program, true);

            return $program->toResource();
        });
    }

    /**
     * The program of the address, and whether this reader writes the programs. The role is read once, and before the program:
     * the same for each address
     *
     * @return array{bool, Program}
     */
    private static function find(User $reader, Community $community, string $slug): array
    {
        return CommunityRoles::withKnownReader($reader, $community, static fn (): array => [
            self::manages($reader, $community),
            ProgramAccess::findBySlug($reader, $community, $slug),
        ]);
    }

    /**
     * @param  array{closed_gates?: Closure}  $closed  What the plan of the community does not give (#1910)
     * @param  Closure(): (ProgramResource|null)  $program
     * @param  (Closure(): (array{count: int, name: string, slug: string}|null))|null  $course  For a new program: the way that starts at a course
     */
    private static function editor(Request $request, Community $community, array $closed, Closure $program, ?Closure $course = null): InertiaResponse
    {
        // WARNING: aligned with the props of Pages/Programs/Edit.tsx
        return Jetstream::inertia()->render($request, 'Programs/Edit', [...self::shell($request, $community), ...$closed, 'program' => $program, 'course' => $course]);
    }

    /**
     * "Continue" (#1864, design 4.3): the server computes the step at the click, so a page that is open since yesterday and a
     * bookmark lead to the right one, with the program beside it (#1866). A step to a web address leads to its row on the page of the program: this route never
     * leaves the application. Without a start, or with nothing left to open, it leads to the page of the program. A page that is
     * open since yesterday can name a program that is a draft again or that is deleted: the member goes to the catalog and reads
     * the same words for each reason, also for a program that never was there.
     */
    public function continue(Request $request, string $communitySlug, string $programSlug): RedirectResponse
    {
        [$community, $reader] = self::open($request, $communitySlug);
        $noStore = ['Cache-Control' => 'no-store, private'];
        try {
            $program = ProgramAccess::findBySlug($reader, $community, $programSlug);
        } catch (ModelNotFoundException) {
            // A personal community has no catalog
            ProgramAccess::ensureListIsVisible($reader, $community);
            $catalog = redirect()->route('programs.index', ['communitySlug' => $community->slug], Response::HTTP_SEE_OTHER, $noStore);

            return Visit::isMade($request) ? $catalog->with('flash', ['banner' => self::PROGRAM_GONE, 'bannerStyle' => 'info']) : $catalog;
        }
        $step = app(FollowsPrograms::class)->next($reader, $program, Visit::isMade($request));

        $address = $step === null ? null : self::addressOf($step, ['communitySlug' => $community->slug, 'program' => $program->slug]);
        $address ??= route('programs.show', ['communitySlug' => $community->slug, 'programSlug' => $program->slug]).($step === null ? '' : '#step-'.$step->cuid);

        return redirect()->to($address, Response::HTTP_SEE_OTHER, $noStore);
    }

    /**
     * The page of a step, with its program beside it. In a course, the lesson that the person goes on with (#1865). Null for a
     * web address: it has no page here
     *
     * @param  array{communitySlug: string, program: string}  $of
     */
    private static function addressOf(ProgramStep $step, array $of): ?string
    {
        $target = $step->view?->target;

        return match (true) {
            $target instanceof Page => route('pages.show', [...$of, 'spaceSlug' => $target->space->slug, 'pageSlug' => $target->slug]),
            $target instanceof Event => route('events.show', [...$of, 'spaceSlug' => $target->space->slug, 'eventSlug' => $target->slug]),
            $target instanceof CommunityResource => route('resources.show', [...$of, 'spaceSlug' => $target->space->slug, 'resourceSlug' => $target->slug]),
            $target instanceof Space && $step->course?->next !== null => route('pages.show', [...$of, 'spaceSlug' => $target->slug, 'pageSlug' => $step->course->next['slug']]),
            $target instanceof Space => route('spaces.show', [...$of, 'spaceSlug' => $target->slug]),
            default => null,
        };
    }

    /**
     * The community of the address and its reader, after the check that every page of a community makes
     *
     * @return array{Community, User}
     */
    private static function open(Request $request, string $communitySlug, KnowiiNoAccessKind $kind = KnowiiNoAccessKind::Community): array
    {
        $community = Community::where('slug', $communitySlug)->firstOrFail();
        NoAccess::authorizeView($request, $community, $community, $kind);
        /** @var User $reader The route needs an account */
        $reader = $request->user();
        JsonResource::withoutWrapping();

        return [$community, $reader];
    }

    /**
     * @return array<string, Closure>
     */
    private static function shell(Request $request, Community $community): array
    {
        return [
            'community' => static fn () => $community->toResource()->withLargeFields(),
            'spaceGroups' => static fn () => SpaceTree::forNavigation($community, $request->user(), $request),
        ];
    }

    private static function manages(User $reader, Community $community): bool
    {
        return Gate::forUser($reader)->allows('manage', [Program::class, $community]);
    }
}
