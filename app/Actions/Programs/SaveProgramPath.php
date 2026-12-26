<?php

namespace App\Actions\Programs;

use App\Contracts\Programs\SavesProgramPaths;
use App\Enums\KnowiiPageKind;
use App\Enums\KnowiiProgramStepKind;
use App\Events\Programs\ProgramsChanged;
use App\Exceptions\BusinessException;
use App\Exceptions\ConflictException;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\User;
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
 * 4. A target in the body is always one that the person can read, also when the step holds it already: a page that does not
 *    exist, a page of another community and a page that the person cannot read get one answer. An entry without a target
 *    keeps its own, so a person can move and remove a step that they cannot open.
 *
 * The locks, in this order: the community (`FOR KEY SHARE`), the program, the pages of the targets in the order of the id,
 * then the rows of the steps. A delete of a page takes the page before its steps too.
 *
 * @phpstan-import-type StageEntry from ProgramPathInputRules
 * @phpstan-import-type StepEntry from ProgramPathInputRules
 *
 * @phpstan-type PlannedStep array{place: string, stage: int, position: int, entry: StepEntry, stored: ProgramStep|null, page: Page|null}
 */
class SaveProgramPath implements SavesProgramPaths
{
    // A save can meet a delete of a page of the path: it starts again
    public const int ATTEMPTS = 3;

    public const string NOTHING_SAVED = 'The path was not saved';

    public const string NO_SUCH_PAGE = 'No page that you can open matches';

    public const string SECTION_HEADING = 'A section heading cannot be a step: choose a page or a lesson';

    public const string TWICE_IN_THE_PROGRAM = 'This page is already a step of the program';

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
            $stored = ProgramInputRules::lock($program, $path['expected_version']);
            $changed = self::write($user, $stored, $path['stages']);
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
     * @return bool Whether something changed
     *
     * @throws BusinessException
     */
    public static function write(User $user, Program $stored, array $entries): bool
    {
        $stages = ProgramStage::query()->where('program_id', $stored->id)->get()->keyBy('cuid');
        $steps = ProgramStep::query()->where('program_id', $stored->id)->get()->keyBy('cuid');

        self::ensureStagesExist($entries, $stages);
        $plan = self::plan($user, $stored, $entries, $steps);

        // The rows that go make room first: two steps can then exchange their pages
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
     * Each entry with the row that it keeps and the page that it asks for, after every rule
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
        $pageCuids = [];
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
                    $pageCuids[] = $entry['target']['cuid'];
                }
                $plan[] = ['place' => $place, 'stage' => $stageIndex, 'position' => $position, 'entry' => $entry, 'stored' => $cuid === null ? null : $steps->get($cuid), 'page' => null];
            }
        }

        // First every page that the person asks for: the rules below then speak of pages that they can read
        $pages = self::readablePages($user, $program, $pageCuids);
        foreach ($plan as $index => $planned) {
            $cuid = $planned['entry']['target']['cuid'] ?? null;
            if ($cuid !== null) {
                self::ensure($pages->has($cuid), $planned['place'].'.target', self::NO_SUCH_PAGE);
                $plan[$index]['page'] = $pages->get($cuid);
            }
        }

        $used = [];
        foreach ($plan as $index => $planned) {
            $page = $planned['page'];
            self::ensure($page?->kind !== KnowiiPageKind::Section, $planned['place'].'.target', self::SECTION_HEADING);
            if (self::hasNewTarget($planned['entry'], $planned['stored'], $page)) {
                $plan[$index]['stored'] = null;
            }

            $pageId = $page !== null ? $page->id : $plan[$index]['stored']?->page_id;
            if ($pageId !== null) {
                self::ensure(! isset($used[$pageId]), $planned['place'].'.target', self::TWICE_IN_THE_PROGRAM);
                $used[$pageId] = true;
            }
        }

        return $plan;
    }

    /**
     * The pages of the community that the person can read, by cuid. Their rows are locked against a delete until the steps
     * are written
     *
     * @param  list<string>  $cuids
     * @return Collection<string, Page>
     */
    private static function readablePages(User $user, Program $program, array $cuids): Collection
    {
        if ($cuids === []) {
            return new Collection;
        }

        $readable = ProgramTargets::spaces($user, $program->community);

        return Page::query()->select(Page::LIST_COLUMNS)->where('community_id', $program->community_id)->whereIn('space_id', $readable->modelKeys())->whereIn('cuid', $cuids)
            ->orderBy('id')->lock('for key share')->get()->keyBy('cuid');
    }

    /**
     * Whether the entry asks for another target than the one of its row. A web address in place of another one is the same
     * target, corrected
     *
     * @param  StepEntry  $entry
     */
    private static function hasNewTarget(array $entry, ?ProgramStep $stored, ?Page $page): bool
    {
        return isset($entry['target']) && $stored !== null
            && ($page === null ? $stored->kind !== KnowiiProgramStepKind::Link : $stored->page_id !== $page->id);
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
        foreach ($plan as ['place' => $place, 'stage' => $stage, 'position' => $position, 'entry' => $entry, 'stored' => $stored, 'page' => $page]) {
            $step = $stored ?? new ProgramStep([
                'community_id' => $program->community_id,
                'program_id' => $program->id,
                'kind' => $page === null ? KnowiiProgramStepKind::Link : KnowiiProgramStepKind::Page,
                'page_id' => $page?->id,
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
