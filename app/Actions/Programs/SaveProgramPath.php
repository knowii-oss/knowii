<?php

namespace App\Actions\Programs;

use App\Constants;
use App\Contracts\Programs\SavesProgramPaths;
use App\Enums\KnowiiPageKind;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiSpaceType;
use App\Events\Programs\ProgramsChanged;
use App\Exceptions\BusinessException;
use App\Exceptions\ConflictException;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\User;
use App\Support\PlanGate;
use App\Support\ProgramTargets;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * Replaces the path of a program (#1861, ADR 0085): its stages and their steps, in the order of the body.
 *
 * 1. An entry with its cuid keeps its row. A field that is not in the entry keeps its value, and null clears it.
 * 2. An entry with a new target is a new row, with the words of the request only: `created_at` says when the content of the
 *    step arrived. A new address of a link is a correction and keeps the row.
 * 3. A stage or a step that is not in the body goes.
 * 4. A target in the body is always one that the person can read, also when the step holds it already: one that does not exist,
 *    one of another community and one that the person cannot read get one answer. An entry without a target keeps its own, so
 *    a person can move and remove a step that they cannot open.
 * 5. A target is a step of a program once, and a lesson is not beside its whole course: it would count twice (#1865).
 * 6. A step that goes to another stage keeps its row, also when its old stage goes. A path with one stage has no stage title:
 *    the last stage that is left loses its own.
 *
 * 7. A program that has more steps than before needs a plan with programs (#1910). A repair, a step in the place of another one
 *    and fewer steps never do.
 *
 * The locks, in this order: the community (`FOR KEY SHARE`, or the one of PlanGate), the program, the targets (ProgramTargets::named), then the rows of
 * the steps. A delete of a target takes the target before its steps too.
 *
 * @phpstan-import-type StageEntry from ProgramPathInputRules
 * @phpstan-import-type StepEntry from ProgramPathInputRules
 *
 * @phpstan-type PlannedStep array{place: string, stage: int, position: int, entry: StepEntry, stored: ProgramStep|null, target: Page|Space|Event|CommunityResource|null}
 */
class SaveProgramPath implements SavesProgramPaths
{
    // A save can meet a delete of a target of the path: it starts again
    public const int ATTEMPTS = 3;

    public const string NOTHING_SAVED = 'The path was not saved';

    public const string NO_SUCH_TARGET = 'Nothing that you can open matches';

    public const string SECTION_HEADING = 'A section heading cannot be a step: choose a page or a lesson';

    public const string TWICE_IN_THE_PROGRAM = 'This is already a step of the program';

    public const string LESSON_OF_A_STEP = 'The whole course of this lesson is a step of the program: the lesson is in it';

    public const string COURSE_OF_A_STEP = 'A lesson of this course is a step of the program already: remove it to add the whole course';

    public const string NO_SUCH_STAGE = 'This stage is not in the program';

    public const string NO_SUCH_STEP = 'This step is not in the program';

    public const string ENTRY_TWICE = 'It is in the path twice';

    public const string TITLE_OF_ONE_STAGE = 'A program with one stage has no stage title';

    public const string LINK_WITHOUT_TITLE = 'Write a title for this link';

    public const string ONLY_IF_OF_REQUIRED_STEP = 'Only an optional step can have an "only if" line';

    /**
     * @throws BusinessException
     * @throws ConflictException
     */
    final public function save(User $user, Program $program, array $input): Program
    {
        Gate::forUser($user)->authorize('manage', [Program::class, $program->community]);

        $path = ProgramPathInputRules::validate($input);

        $saved = DB::transaction(static function () use ($user, $program, $path): Program {
            [$stored, $gate] = ProgramInputRules::lockWithGate($user, $program, $path['expected_version']);
            $changed = self::write($user, $stored, $path['stages'], $gate);
            ProgramPublication::ensureStaysPublished($stored);
            // The same path again is no change: another person keeps the version that they read
            if ($changed) {
                $stored->version++;
                $stored->save();
            }

            return $stored;
        }, self::ATTEMPTS);

        Log::info('Path of a program saved', ['program' => $saved->cuid, 'version' => $saved->version]);
        if ($saved->wasChanged('version')) {
            ProgramsChanged::announce($saved);
        }

        return $saved;
    }

    /**
     * Writes the path of a program that the caller holds locked, in the transaction of the caller: a refusal undoes the words
     * of the same save too. The caller checked the right, and raises the version
     *
     * @param  list<StageEntry>  $entries  From ProgramPathInputRules::validate
     * @param  PlanGate  $gate  The lock of the community, taken before the one of the program
     * @return bool Whether something changed
     *
     * @throws BusinessException
     */
    public static function write(User $user, Program $stored, array $entries, PlanGate $gate): bool
    {
        $stages = ProgramStage::query()->where('program_id', $stored->id)->get()->keyBy('cuid');
        $steps = ProgramStep::query()->where('program_id', $stored->id)->get()->keyBy('cuid');

        self::ensureStagesExist($entries, $stages);
        $plan = self::plan($user, $stored, $entries, $steps);
        if (count($plan) > $steps->count()) {
            $gate->steps($user);
        }

        // The rows that go make room first: two steps can then exchange their targets
        $kept = array_filter(array_map(static fn (array $planned): ?int => $planned['stored']?->id, $plan));
        ProgramStep::query()->where('program_id', $stored->id)->whereKeyNot(array_values($kept))->delete();
        $writtenStages = self::writeStages($stored, $entries, $stages);
        $stageIds = array_map(static fn (ProgramStage $stage): int => $stage->id, $writtenStages);
        $writtenSteps = self::writeSteps($stored, $plan, $stageIds);
        // Last: a step can move out of a stage that goes
        ProgramStage::query()->where('program_id', $stored->id)->whereKeyNot($stageIds)->delete();

        return $steps->whereNotIn('id', $kept)->isNotEmpty() || $stages->whereNotIn('id', $stageIds)->isNotEmpty()
            || array_any([...$writtenStages, ...$writtenSteps], static fn (ProgramStage|ProgramStep $row): bool => $row->wasRecentlyCreated || $row->wasChanged());
    }

    /**
     * @param  list<StageEntry>  $entries
     * @param  Collection<string, ProgramStage>  $stages  By cuid
     *
     * @throws BusinessException
     */
    private static function ensureStagesExist(array $entries, Collection $stages): void
    {
        $seen = [];
        foreach ($entries as $index => $entry) {
            $place = 'stages.'.$index;
            $cuid = $entry['cuid'] ?? null;
            if ($cuid !== null) {
                self::ensure($stages->has($cuid), $place.'.cuid', self::NO_SUCH_STAGE);
                self::ensure(! isset($seen[$cuid]), $place.'.cuid', self::ENTRY_TWICE);
                $seen[$cuid] = true;
            }
            self::ensure(count($entries) > 1 || ($entry['title'] ?? null) === null, $place.'.title', self::TITLE_OF_ONE_STAGE);
        }
    }

    /**
     * Each entry with the row that it keeps and the target that it asks for, after every rule
     *
     * @param  list<StageEntry>  $entries
     * @param  Collection<string, ProgramStep>  $steps  By cuid
     * @return list<PlannedStep>
     *
     * @throws BusinessException
     */
    private static function plan(User $user, Program $program, array $entries, Collection $steps): array
    {
        $plan = [];
        $seen = [];
        $cuids = [];
        foreach ($entries as $stageIndex => $stage) {
            foreach ($stage['steps'] as $position => $entry) {
                $place = 'stages.'.$stageIndex.'.steps.'.$position;
                $cuid = $entry['cuid'] ?? null;
                if ($cuid !== null) {
                    self::ensure($steps->has($cuid), $place.'.cuid', self::NO_SUCH_STEP);
                    self::ensure(! isset($seen[$cuid]), $place.'.cuid', self::ENTRY_TWICE);
                    $seen[$cuid] = true;
                }
                if (isset($entry['target']['cuid'])) {
                    $cuids[$entry['target']['type']][] = $entry['target']['cuid'];
                }
                $plan[] = ['place' => $place, 'stage' => $stageIndex, 'position' => $position, 'entry' => $entry, 'stored' => $cuid === null ? null : $steps->get($cuid), 'target' => null];
            }
        }

        // First everything that the person asks for: the rules below then speak of what they can read
        $found = ProgramTargets::named($user, $program->community, $cuids);
        foreach ($plan as $index => $planned) {
            $asked = $planned['entry']['target'] ?? null;
            if (isset($asked['cuid'])) {
                $target = ($found[$asked['type']] ?? null)?->get($asked['cuid']);
                self::ensure($target !== null, $planned['place'].'.target', self::NO_SUCH_TARGET);
                $plan[$index]['target'] = $target;
            }
        }

        $used = [];
        foreach ($plan as $index => $planned) {
            $target = $planned['target'];
            self::ensure(! $target instanceof Page || $target->kind !== KnowiiPageKind::Section, $planned['place'].'.target', self::SECTION_HEADING);
            if (self::hasNewTarget($planned['entry'], $planned['stored'], $target)) {
                $plan[$index]['stored'] = null;
            }

            [$kind, $id] = self::itemOf($plan[$index]);
            if ($id !== null) {
                self::ensure(! isset($used[$kind->value][$id]), $planned['place'].'.target', self::TWICE_IN_THE_PROGRAM);
                $used[$kind->value][$id] = true;
            }
        }
        self::ensureCoursesAreWhole($plan);

        return $plan;
    }

    /**
     * What the step holds after the save: the target of the entry, else its own
     *
     * @param  PlannedStep  $planned
     * @return array{KnowiiProgramStepKind, int|null}
     */
    private static function itemOf(array $planned): array
    {
        return match (true) {
            $planned['target'] !== null => [self::kindOf($planned['target']), $planned['target']->id],
            $planned['stored'] !== null => [$planned['stored']->kind, $planned['stored']->targetId()],
            default => [KnowiiProgramStepKind::Link, null],
        };
    }

    private static function kindOf(Page|Space|Event|CommunityResource|null $target): KnowiiProgramStepKind
    {
        return match (true) {
            $target === null => KnowiiProgramStepKind::Link,
            $target instanceof Page => KnowiiProgramStepKind::Page,
            $target instanceof Space => KnowiiProgramStepKind::Space,
            $target instanceof Event => KnowiiProgramStepKind::Event,
            $target instanceof CommunityResource => KnowiiProgramStepKind::Resource,
        };
    }

    /**
     * No lesson is beside its whole course, and the courses are not too many. A person who reads the one reads the other, so
     * the refusal says nothing new. The steps that keep their target count too
     *
     * @param  list<PlannedStep>  $plan
     *
     * @throws BusinessException
     */
    private static function ensureCoursesAreWhole(array $plan): void
    {
        $spaces = [];
        $pages = [];
        foreach ($plan as $index => $planned) {
            [$kind, $id] = self::itemOf($planned);
            if ($id !== null && $kind === KnowiiProgramStepKind::Space) {
                $spaces[$id] = $index;
            } elseif ($id !== null && $kind === KnowiiProgramStepKind::Page) {
                $pages[$id] = $index;
            }
        }
        if ($spaces === []) {
            return;
        }

        $courses = Space::query()->whereKey(array_keys($spaces))->where('type', KnowiiSpaceType::Course)->pluck('id')->flip();
        $tooMany = 'A program can have at most '.Constants::MAX_COURSES_PER_PROGRAM.' whole courses';
        self::ensure($courses->count() <= Constants::MAX_COURSES_PER_PROGRAM, 'stages', $tooMany);
        foreach (Page::query()->whereKey(array_keys($pages))->whereIn('space_id', $courses->keys())->orderBy('id')->get(['id', 'space_id']) as $lesson) {
            [$lessonAt, $courseAt] = [$pages[$lesson->id], $spaces[$lesson->space_id]];
            // The line is at the one that the entry adds, else at the lower one
            $atLesson = $plan[$courseAt]['stored'] !== null || ($plan[$lessonAt]['stored'] === null && $lessonAt > $courseAt);
            self::ensure(false, $plan[$atLesson ? $lessonAt : $courseAt]['place'].'.target', $atLesson ? self::LESSON_OF_A_STEP : self::COURSE_OF_A_STEP);
        }
    }

    /**
     * Whether the entry asks for another target than the one of its row. A web address in place of another one is the same
     * target, corrected
     *
     * @param  StepEntry  $entry
     */
    private static function hasNewTarget(array $entry, ?ProgramStep $stored, Page|Space|Event|CommunityResource|null $target): bool
    {
        return isset($entry['target']) && $stored !== null
            && ($stored->kind !== self::kindOf($target) || ($target !== null && $stored->targetId() !== $target->id));
    }

    /**
     * @param  list<StageEntry>  $entries
     * @param  Collection<string, ProgramStage>  $stages  By cuid
     * @return list<ProgramStage> In the order of the entries
     */
    private static function writeStages(Program $program, array $entries, Collection $stages): array
    {
        $written = [];
        foreach ($entries as $position => $entry) {
            $stage = $stages->get($entry['cuid'] ?? '') ?? new ProgramStage(['community_id' => $program->community_id, 'program_id' => $program->id]);
            $stage->position = $position;
            foreach (['title', 'text', 'result'] as $field) {
                if (array_key_exists($field, $entry)) {
                    $stage->setAttribute($field, $entry[$field]);
                }
            }
            $stage->title = count($entries) > 1 ? $stage->title : null;
            $stage->save();
            $written[] = $stage;
        }

        return $written;
    }

    /**
     * @param  list<PlannedStep>  $plan
     * @param  list<int>  $stageIds
     * @return list<ProgramStep>
     *
     * @throws BusinessException
     */
    private static function writeSteps(Program $program, array $plan, array $stageIds): array
    {
        $written = [];
        foreach ($plan as ['place' => $place, 'stage' => $stage, 'position' => $position, 'entry' => $entry, 'stored' => $stored, 'target' => $target]) {
            $kind = self::kindOf($target);
            $step = $stored ?? new ProgramStep([
                'community_id' => $program->community_id,
                'program_id' => $program->id,
                'kind' => $kind,
                ...array_fill_keys(KnowiiProgramStepKind::columns(), null),
                ...($kind->column() === null ? [] : [$kind->column() => $target?->id]),
                'url' => null,
                'title' => null,
                'minutes' => null,
                'required' => true,
                'only_if' => null,
            ]);
            $step->program_stage_id = $stageIds[$stage];
            $step->position = $position;
            $step->url = $entry['target']['url'] ?? $step->url;
            $step->required = $entry['required'] ?? $step->required;
            if (array_key_exists('title', $entry)) {
                $step->title = $entry['title'];
            }
            if (array_key_exists('minutes', $entry)) {
                $step->minutes = $entry['minutes'] === null ? null : (int) $entry['minutes'];
            }
            // A step that becomes required loses its line; a line that comes with a required step is a mistake
            $line = array_key_exists('only_if', $entry) ? $entry['only_if'] : ($step->required ? null : $step->only_if);
            self::ensure($line === null || ! $step->required, $place.'.only_if', self::ONLY_IF_OF_REQUIRED_STEP);
            $step->only_if = $line;
            self::ensure($step->kind !== KnowiiProgramStepKind::Link || $step->title !== null, $place.'.title', self::LINK_WITHOUT_TITLE);

            $step->save();
            $written[] = $step;
        }

        return $written;
    }

    /**
     * @throws BusinessException
     */
    private static function ensure(bool $holds, string $place, string $message): void
    {
        if (! $holds) {
            throw new BusinessException(self::NOTHING_SAVED, errors: [$place => [$message]]);
        }
    }
}
