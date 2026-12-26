<?php

namespace App\Support;

use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiProgramStepType;
use App\Enums\KnowiiSpaceType;
use App\Models\Community;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use stdClass;

/**
 * The paths of programs, as one reader gets them (#1861, ADR 0085). It is the only class that reads the steps for a reader:
 * a program opens nothing, so each step follows the reading rule of its target, for the managers too.
 *
 * The number of queries does not grow with the steps or with the programs.
 */
final class ProgramPaths
{
    /**
     * Loads the stages and the steps of the programs, and puts on each step what the reader gets of it (`ProgramStep::$view`).
     * The page of a closed step is not on its model. A step that lost its target stays for the managers only. The progress of
     * the reader comes with the path (ProgramProgress).
     *
     * @param  Collection<int, Program>  $programs
     * @param  bool  $manages  Whether the reader writes the programs (`ProgramPolicy::manage`) of these communities
     */
    public static function load(User $reader, Collection $programs, bool $manages): void
    {
        $programs->load('stages.steps');
        $programs->loadMissing('community');

        $communities = [];
        $stages = [];
        $pageIds = [];
        foreach ($programs as $program) {
            $program->readerManages = $manages;
            $communities[$program->community_id] = $program->community;
            foreach ($program->stages as $stage) {
                $stages[] = $stage;
                foreach ($stage->steps as $step) {
                    if ($step->page_id !== null) {
                        $pageIds[$step->page_id] = $step->page_id;
                    }
                }
            }
        }

        // One read of the role for every space: the reading rule and the locked shape ask for it
        CommunityRoles::withKnownAdminsIn($communities, [$reader->id], static function () use ($reader, $stages, $pageIds, $communities, $manages): void {
            $views = self::viewsOfPages($reader, array_values($pageIds), $communities);
            foreach ($stages as $stage) {
                self::show($stage, $views, $manages);
            }
        });

        foreach ($programs as $program) {
            $program->counts = ProgramCounts::ofPath($program);
        }
        ProgramProgress::load($reader, $programs);
    }

    /**
     * Puts the numbers of a list on its programs (`Program::$counts`), with one query and without a target: a list does not
     * say what a person can open. They are the numbers that `load` gives for the same programs.
     *
     * @param  Collection<int, Program>  $programs
     */
    public static function counts(Collection $programs): void
    {
        // A step that lost its target does not count (ProgramStep::hasLostItsTarget)
        $counts = 'program_steps.required AND NOT (program_steps.kind = ? AND program_steps.page_id IS NULL)';
        $page = KnowiiProgramStepKind::Page->value;
        $rows = ProgramStage::query()->toBase()
            ->leftJoin('program_steps', 'program_steps.program_stage_id', '=', 'program_stages.id')
            ->whereIn('program_stages.program_id', $programs->modelKeys())
            ->groupBy('program_stages.program_id')
            ->select('program_stages.program_id')
            ->selectRaw('count(DISTINCT program_stages.id) AS stages')
            ->selectRaw('count(*) FILTER (WHERE '.$counts.') AS steps', [$page])
            // Null when one step has no time
            ->selectRaw('CASE WHEN bool_and(program_steps.minutes IS NOT NULL) FILTER (WHERE '.$counts.') THEN sum(program_steps.minutes) FILTER (WHERE '.$counts.') END AS minutes', [$page, $page])
            ->get()->keyBy('program_id');

        $number = static fn (?stdClass $row, string $column): ?int => is_numeric($row?->{$column}) ? (int) $row->{$column} : null;
        foreach ($programs as $program) {
            $row = $rows->get($program->id);
            $program->counts = new ProgramCounts($number($row, 'stages') ?? 0, $number($row, 'steps') ?? 0, $number($row, 'minutes'));
        }
    }

    /**
     * What the reader gets of each page, by the id of the page
     *
     * @param  list<int>  $pageIds
     * @param  array<int, Community>  $communities  By id
     * @return array<int, ProgramStepView>
     */
    private static function viewsOfPages(User $reader, array $pageIds, array $communities): array
    {
        if ($pageIds === []) {
            return [];
        }

        $pages = Page::query()->select(Page::LIST_COLUMNS)->whereKey($pageIds)->get();
        $spaces = Space::query()->whereKey($pages->pluck('space_id')->unique()->all())->get()->keyBy('id');
        $spaces->each(static fn (Space $space) => $space->setRelation('community', $communities[$space->community_id]));
        $readable = ReadableSpaces::among($reader, $spaces);
        $gate = Gate::forUser($reader);
        $locked = $spaces->diffKeys($readable)->filter(static fn (Space $space): bool => $gate->allows('viewLocked', $space));

        $views = [];
        foreach ($pages as $page) {
            // The space can go between the two reads, with this page
            $space = $spaces->get($page->space_id);
            if ($space === null) {
                continue;
            }
            $type = $space->type === KnowiiSpaceType::Course ? KnowiiProgramStepType::Lesson : KnowiiProgramStepType::Page;
            $views[$page->id] = $readable->has($page->space_id)
                ? ProgramStepView::openPage($type, $page->setRelation('space', $space))
                : ProgramStepView::closed($type, $locked->get($page->space_id));
        }

        return $views;
    }

    /**
     * @param  array<int, ProgramStepView>  $views  By the id of the page
     */
    private static function show(ProgramStage $stage, array $views, bool $manages): void
    {
        foreach ($stage->steps as $step) {
            $step->readerManages = $manages;
            $step->view = match (true) {
                $step->kind === KnowiiProgramStepKind::Link => ProgramStepView::link(),
                // The page can go between the read of the step and the read of the page
                default => $views[$step->page_id ?? 0] ?? ProgramStepView::gone(),
            };
            $step->setRelation('page', $step->view->page);
        }

        if (! $manages) {
            $stage->setRelation('steps', $stage->steps->reject(static fn (ProgramStep $step): bool => $step->view?->isGone === true)->values());
        }
    }
}
