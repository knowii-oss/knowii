<?php

namespace App\Support;

use App\Enums\KnowiiProgramDoor;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiProgramStepType;
use App\Enums\KnowiiSpaceType;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\User;
use App\Support\Rooms\RoomSessions;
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
     * What a step and its reading rule need of a target
     */
    private const array OF_AN_EVENT = ['id', 'cuid', 'community_id', 'space_id', 'host_id', 'slug', 'title', 'starts_at', 'ends_at', 'state', 'has_room', 'replay_expected'];

    private const array OF_A_RESOURCE = ['id', 'cuid', 'community_id', 'space_id', 'slug', 'name', 'type'];

    /**
     * The relation of a step for the column of each target
     */
    private const array RELATIONS = ['page_id' => 'page', 'space_id' => 'space', 'event_id' => 'event', 'community_resource_id' => 'communityResource'];

    /**
     * Loads the stages and the steps of the programs, and puts on each step what the reader gets of it (`ProgramStep::$view`).
     * The page of a closed step is not on its model. A step that lost its target stays for the managers only, and so does a
     * stage without a step to show, when the program has several. The progress of the reader comes with the path
     * (ProgramProgress).
     *
     * @param  Collection<int, Program>  $programs
     * @param  bool  $manages  Whether the reader writes the programs (`ProgramPolicy::manage`) of these communities
     * @param  Collection<int, ProgramEnrolment>|null  $enrolments  The starts of the reader in these programs, when the caller read them
     */
    public static function load(User $reader, Collection $programs, bool $manages, ?Collection $enrolments = null): void
    {
        $programs->load('stages.steps');
        $programs->loadMissing('community');
        self::loadDoors($programs);

        $communities = [];
        $stages = [];
        $ids = array_fill_keys(KnowiiProgramStepKind::columns(), []);
        foreach ($programs as $program) {
            $program->readerManages = $manages;
            $communities[$program->community_id] = $program->community;
            foreach ($program->stages as $stage) {
                $stages[] = $stage;
                foreach ($stage->steps as $step) {
                    $column = $step->kind->column();
                    $id = $step->targetId();
                    if ($column !== null && $id !== null) {
                        $ids[$column][$id] = $id;
                    }
                }
            }
        }

        // One read of the role for every space and every door: the reading rule, the locked shape and the start ask for it
        CommunityRoles::withKnownAdminsIn($communities, [$reader->id], static function () use ($reader, $programs, $stages, $ids, $communities, $manages, $enrolments): void {
            $views = self::viewsOf($reader, $ids, $communities, $manages);
            foreach ($stages as $stage) {
                self::show($reader, $stage, $views, $manages);
            }
            foreach ($manages ? [] : $programs as $program) {
                if ($program->stages->count() > 1) {
                    $program->setRelation('stages', $program->stages->filter(static fn (ProgramStage $stage): bool => $stage->steps->isNotEmpty())->values());
                }
            }

            ProgramProgress::load($reader, $programs, $enrolments);
            foreach ($programs as $program) {
                $program->wayIn = ProgramWayIn::of($reader, $program);
            }
        });
    }

    /**
     * Puts the numbers of a list on its programs (`Program::$counts`), without the steps. They are the numbers that `load`
     * gives to the same reader, but for how many steps are closed. One query for the numbers and one for the steps on hold,
     * and the rights of the reader when a step is an event or a course (StepsOnHold)
     *
     * @param  Collection<int, Program>  $programs
     * @param  bool  $manages  As for `load`
     */
    public static function counts(User $reader, Collection $programs, bool $manages = false): void
    {
        $onHold = StepsOnHold::arrayOf(StepsOnHold::among($reader, $programs));
        // As ProgramCounts::countsStep
        $counts = 'program_steps.required AND '.StepsOnHold::there('program_steps').' AND program_steps.id <> ALL(?)';
        $rows = ProgramStage::query()->toBase()
            ->leftJoin('program_steps', 'program_steps.program_stage_id', '=', 'program_stages.id')
            ->whereIn('program_stages.program_id', $programs->modelKeys())
            ->groupBy('program_stages.program_id')
            ->select('program_stages.program_id')
            ->selectRaw('count(DISTINCT program_stages.id) AS stages')
            // The ones with a step to show to a member, as `load` keeps them
            ->selectRaw('count(DISTINCT program_stages.id) FILTER (WHERE '.StepsOnHold::there('program_steps')
                ." AND NOT EXISTS (SELECT 1 FROM events WHERE events.id = program_steps.event_id AND events.state = 'draft')) AS shown_stages")
            ->selectRaw('count(*) FILTER (WHERE '.$counts.') AS steps', [$onHold])
            // Null when one step has no time
            ->selectRaw('CASE WHEN bool_and(program_steps.minutes IS NOT NULL) FILTER (WHERE '.$counts.') THEN sum(program_steps.minutes) FILTER (WHERE '.$counts.') END AS minutes', [$onHold, $onHold])
            ->get()->keyBy('program_id');

        $number = static fn (?stdClass $row, string $column): ?int => is_numeric($row?->{$column}) ? (int) $row->{$column} : null;
        foreach ($programs as $program) {
            $row = $rows->get($program->id);
            $stages = $number($row, 'stages') ?? 0;
            $program->counts = new ProgramCounts($manages || $stages < 2 ? $stages : $number($row, 'shown_stages') ?? 0, $number($row, 'steps') ?? 0, $number($row, 'minutes'));
        }
    }

    /**
     * The groups of the doors (#1867): one query, and none while every program is for every member. ProgramPolicy::start reads
     * them, and the answer gives them to the people who write the programs only
     *
     * @param  Collection<int, Program>  $programs
     */
    public static function loadDoors(Collection $programs): void
    {
        $programs->filter(static fn (Program $program): bool => $program->door === KnowiiProgramDoor::Groups)->loadMissing('accessGroups');
    }

    /**
     * What the reader gets of each target, by the column and the id of the target. Nothing for a member of an event that is a
     * draft: its step is not there for them. A person who writes the programs and cannot see the draft has a closed step, also
     * where they follow the program as a member: their count, "Continue" and the completion say what the page says
     *
     * @param  array<string, array<int, int>>  $ids  By the column of the target
     * @param  array<int, Community>  $communities  By id
     * @return array<string, array<int, ProgramStepView>>
     */
    private static function viewsOf(User $reader, array $ids, array $communities, bool $manages): array
    {
        /** @var Collection<int, Page> $pages */
        $pages = $ids['page_id'] === [] ? new Collection : Page::query()->select(Page::LIST_COLUMNS)->whereKey($ids['page_id'])->get();
        /** @var Collection<int, Event> $events */
        $events = $ids['event_id'] === [] ? new Collection : Event::query()->select(self::OF_AN_EVENT)->with('replay')->whereKey($ids['event_id'])->get();
        RoomSessions::preload($events);
        /** @var Collection<int, CommunityResource> $resources */
        $resources = $ids['community_resource_id'] === [] ? new Collection : CommunityResource::query()->select(self::OF_A_RESOURCE)->whereKey($ids['community_resource_id'])->get();
        $spaceIds = $ids['space_id'];
        foreach ([...$pages, ...$events, ...$resources] as $target) {
            $spaceIds[$target->space_id] = $target->space_id;
        }
        if ($spaceIds === []) {
            return [];
        }

        $spaces = Space::query()->whereKey(array_values($spaceIds))->get()->keyBy('id');
        $spaces->each(static fn (Space $space) => $space->setRelation('community', $communities[$space->community_id]));
        $readable = ReadableSpaces::among($reader, $spaces);
        $gate = Gate::forUser($reader);
        $locked = $spaces->diffKeys($readable)->filter(static fn (Space $space): bool => $gate->allows('viewLocked', $space));

        $views = [];
        foreach ($ids['space_id'] as $id) {
            $space = $spaces->get($id);
            if ($space !== null) {
                $type = $space->type === KnowiiSpaceType::Course ? KnowiiProgramStepType::Course : KnowiiProgramStepType::Space;
                $views['space_id'][$id] = $readable->has($id) ? ProgramStepView::open($type, $space) : ProgramStepView::closed($type, $locked->get($id));
            }
        }
        foreach (['page_id' => $pages, 'event_id' => $events, 'community_resource_id' => $resources] as $column => $targets) {
            foreach ($targets as $target) {
                // The space can go between the two reads, with this target
                $space = $spaces->get($target->space_id);
                if ($space === null) {
                    continue;
                }
                $type = match (true) {
                    $target instanceof Event => KnowiiProgramStepType::Event,
                    $target instanceof CommunityResource => KnowiiProgramStepType::Resource,
                    $space->type === KnowiiSpaceType::Course => KnowiiProgramStepType::Lesson,
                    default => KnowiiProgramStepType::Page,
                };
                $target->setRelation('space', $space);
                // The rule of an event holds the one of its space, and more: a draft is for few people. A page has a rule of its own
                // too: a free preview is open for every member (#1881, ADR 0086)
                $canOpen = match (true) {
                    $target instanceof Event => $gate->allows('view', $target->setRelation('community', $space->community)),
                    $target instanceof Page => $gate->allows('view', $target),
                    default => $readable->has($space->id),
                };
                if (! $manages && $target instanceof Event && $target->isDraft() && ($canOpen || ! $gate->allows('manage', [Program::class, $space->community]))) {
                    continue;
                }
                $isSpaceHidden = ! $readable->has($space->id) && ! $locked->has($space->id);
                $views[$column][$target->id] = $canOpen ? ProgramStepView::open($type, $target, $isSpaceHidden, isFreePreview: $target instanceof Page && ! $readable->has($space->id)) : ProgramStepView::closed($type, $locked->get($space->id));
            }
        }

        return $views;
    }

    /**
     * @param  array<string, array<int, ProgramStepView>>  $views  By the column and the id of the target
     */
    private static function show(User $reader, ProgramStage $stage, array $views, bool $manages): void
    {
        foreach ($stage->steps as $step) {
            $step->readerManages = $manages;
            $column = $step->kind->column();
            $step->view = $column === null
                ? ProgramStepView::link()
                // The target can go between the read of the step and the read of the target
                : $views[$column][$step->targetId() ?? 0] ?? ProgramStepView::gone($step->kind);
            $step->readerReadsKind = ProgramTargets::canRead($reader, $step->view->type);
            // Nothing of a closed target stays on the model
            $target = $step->view->target;
            foreach (self::RELATIONS as $relationColumn => $relation) {
                $step->setRelation($relation, $relationColumn === $column ? $target : null);
            }
        }

        if (! $manages) {
            $stage->setRelation('steps', $stage->steps->reject(static fn (ProgramStep $step): bool => $step->view?->isGone === true)->values());
        }
    }
}
