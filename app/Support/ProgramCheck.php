<?php

namespace App\Support;

use App\Enums\KnowiiEventState;
use App\Enums\KnowiiProgramCheckCode;
use App\Enums\KnowiiProgramDoor;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStep;
use App\Models\Quiz;
use App\Models\Space;
use App\Models\User;
use App\Policies\PagePolicy;
use Illuminate\Database\Eloquent\Collection;

/**
 * What the managers should know before people start a program (#1867, ADR 0085, design 6.5): for whom its steps are closed, and
 * what its members do not see. It stops nothing.
 *
 * It reads the path as the person who asks reads it. A required step that this person cannot open, or whose kind their token
 * does not read, is in the line of the unknown steps with its number, and in nothing else: no other line, no count and no question
 * depends on it.
 */
final readonly class ProgramCheck
{
    /**
     * The minutes of a first step that most people begin
     */
    private const int SHORT_FIRST_STEP = 30;

    /**
     * The steps that the editor offers to make free together. WARNING: aligned with FIRST_FREE_STEPS (use-free-previews.ts)
     */
    private const int FIRST_STEPS = 3;

    /**
     * @param  list<AccessGroup|null>  $starters  Who can start: the groups of the door, or null for a member without any group
     * @param  list<ProgramStep>  $steps  Every step that the person who asks can read
     * @param  array<string, int>  $numbers  The number of each step that counts, by its cuid, as the pages give it
     */
    private function __construct(private Program $program, private array $starters, private array $steps, private array $numbers) {}

    /**
     * The lines of the program as it is stored. The caller checks that the person writes the programs
     *
     * @return list<ProgramCheckLine>
     */
    public static function of(User $reader, Program $program): array
    {
        ProgramPaths::load($reader, new Collection([$program]), true);
        if ($program->hasDoorWithoutGroup()) {
            return [new ProgramCheckLine(KnowiiProgramCheckCode::NoGroup, 'No group can start this program. Choose one, or open it to every member.')];
        }

        $known = [];
        $unknown = [];
        $numbers = [];
        foreach ($program->stages as $stage) {
            foreach ($stage->steps as $step) {
                if (ProgramCounts::countsStep($step)) {
                    $numbers[$step->cuid] = count($numbers) + 1;
                }
                if ($step->view?->isOpen === true && $step->readerReadsKind) {
                    $known[] = $step;
                } elseif (isset($numbers[$step->cuid])) {
                    $unknown[] = $step;
                }
            }
        }
        $check = new self($program, $program->door === KnowiiProgramDoor::Members ? [null] : array_values($program->accessGroups->all()), $known, $numbers);

        return [...$check->ofTheDoor(), ...$check->ofTheTry(), ...$check->ofTheUnknown($unknown), ...$check->ofTheTargets(), ...$check->ofTheTime()];
    }

    /**
     * Whether a step is open for the people of a group, or without a group for every member
     */
    public static function isOpenFor(?AccessGroup $group, ProgramStep $step): bool
    {
        return self::isTargetOpenFor($group, $step->view?->target);
    }

    /**
     * The same for what a step points at. The one place that knows it: a space is open when it is public or for the members, or
     * when the group opens it, by itself or by its space group. A web address (null) is always open, a free lesson is open for
     * every group (ADR 0086), and a draft of an event is open for no group
     */
    public static function isTargetOpenFor(?AccessGroup $group, Page|Space|Event|CommunityResource|null $target): bool
    {
        if ($target === null || ($target instanceof Event && $target->isDraft())) {
            return $target === null;
        }
        $space = $target instanceof Space ? $target : $target->space;

        return ($target instanceof Page && $target->free_preview) || $space->visibility === KnowiiSpaceVisibility::Public || $space->visibility === KnowiiSpaceVisibility::Members
            || ($group !== null && in_array($group->id, $space->openingAccessGroupIds(), true));
    }

    /**
     * For whom the required steps are closed. When nobody who starts by one of the groups can do them all, that is one line,
     * and what it says is in no other one
     *
     * @return list<ProgramCheckLine>
     */
    private function ofTheDoor(): array
    {
        $isForGroups = $this->program->door === KnowiiProgramDoor::Groups;
        $steps = array_values(array_filter($this->steps, fn (ProgramStep $step): bool => isset($this->numbers[$step->cuid]) && ! self::isLost($step)));
        /** @var list<list<ProgramStep>> $closedFor In the order of the groups */
        $closedFor = array_map(static fn (?AccessGroup $group): array => array_values(array_filter($steps, static fn (ProgramStep $step): bool => ! self::isOpenFor($group, $step))), $this->starters);
        $closedForAll = array_values(array_filter($closedFor[0] ?? [], fn (ProgramStep $step): bool => $this->closedStarters($step) === $this->starters));

        $lines = [];
        $asks = $isForGroups && ! in_array([], $closedFor, true);
        if ($asks) {
            $first = $closedForAll[0] ?? $closedFor[0][0];
            $lines[] = new ProgramCheckLine(KnowiiProgramCheckCode::NobodyCompletes, $this->nobodyCompletes($closedFor, $closedForAll), $first->cuid);
        }

        // One line for the steps of one space that are closed for the same people, at the place of the first one
        $runs = [];
        foreach ($steps as $step) {
            $closed = $this->closedStarters($step);
            if ($closed === [] || ($asks && ($closedForAll === [] || $closed === $this->starters))) {
                continue;
            }
            $space = self::spaceOf($step);
            $key = $space?->id.':'.implode(',', array_map(static fn (?AccessGroup $group): int => $group->id ?? 0, $closed));
            $runs[$key] ??= ['closed' => $closed, 'space' => $space, 'steps' => []];
            $runs[$key]['steps'][] = $step;
        }
        foreach ($runs as ['closed' => $closed, 'space' => $space, 'steps' => $some]) {
            $isOne = count($some) === 1;
            $lines[] = new ProgramCheckLine(KnowiiProgramCheckCode::Closed, ucfirst($this->named($some)).($isOne ? ' is' : ' are').' not open for '
                .($isForGroups ? 'the people of '.self::listOf(self::namesOf($closed)) : 'every member').': '.($isOne ? 'it is' : 'they are').' in '.$space?->name
                .', a space for '.($isForGroups ? 'other' : 'some').' groups.', $some[0]->cuid);
        }

        return $lines;
    }

    /**
     * @param  list<list<ProgramStep>>  $closedFor
     * @param  list<ProgramStep>  $closedForAll
     */
    private function nobodyCompletes(array $closedFor, array $closedForAll): string
    {
        if ($closedForAll !== []) {
            return 'Nobody who starts by '.(count($this->starters) === 1 ? 'this group' : 'these groups').' can complete this program: '.$this->areClosedFor($closedForAll).'them.';
        }
        $names = self::namesOf($this->starters);
        $parts = array_map(fn (array $steps, string $name): string => $this->areClosedFor($steps).$name, $closedFor, $names);

        return 'Nobody who is in only one of these groups can complete this program: '.implode(', ', array_slice($parts, 0, -1)).', and '.$parts[count($parts) - 1].'.';
    }

    /**
     * "step 2 is closed for ", "steps 3 to 5 are closed for "
     *
     * @param  list<ProgramStep>  $steps
     */
    private function areClosedFor(array $steps): string
    {
        return $this->named($steps).(count($steps) === 1 ? ' is' : ' are').' closed for ';
    }

    /**
     * What a person whom the door does not let in can try, and the quizzes that a free lesson does not give (#1881, design
     * free-preview.md, 9.2). A step that the person who asks cannot open is not free, so nothing here speaks of it
     *
     * @return list<ProgramCheckLine>
     */
    private function ofTheTry(): array
    {
        $counting = array_values(array_filter($this->steps, fn (ProgramStep $step): bool => isset($this->numbers[$step->cuid])));
        $lines = [];
        // With a door for every member, nobody tries: they start
        if ($this->program->door === KnowiiProgramDoor::Groups) {
            $first = $counting[0] ?? null;
            $firstFree = array_find($counting, self::isFree(...));
            if (! array_any($this->steps, static fn (ProgramStep $step): bool => $step->view?->page() !== null && self::isOpenFor(null, $step))) {
                if (array_any($counting, fn (ProgramStep $step): bool => $this->numbers[$step->cuid] <= self::FIRST_STEPS && self::canBecomeFree($step))) {
                    $lines[] = new ProgramCheckLine(KnowiiProgramCheckCode::NothingToTry, 'A person without access cannot try any lesson of this program.');
                }
            } elseif ($first !== null && $firstFree !== null && $this->numbers[$first->cuid] === 1 && self::canBecomeFree($first)) {
                $lines[] = new ProgramCheckLine(KnowiiProgramCheckCode::ClosedStart, 'Step 1 is closed for a person without access, and step '.$this->numbers[$firstFree->cuid].' is free. Make step 1 free too, so they start at the beginning.', $first->cuid);
            }
        }

        return [...$lines, ...$this->ofTheQuizzes()];
    }

    /**
     * One line for the steps with a number, and one for each optional step, by its title
     *
     * @return list<ProgramCheckLine>
     */
    private function ofTheQuizzes(): array
    {
        $free = array_filter($this->steps, self::isFree(...));
        if ($free === []) {
            return [];
        }
        $withQuiz = Quiz::query()->whereIn('page_id', array_map(static fn (ProgramStep $step): ?int => $step->page_id, $free))->pluck('page_id')->all();
        $some = array_values(array_filter($free, static fn (ProgramStep $step): bool => in_array($step->page_id, $withQuiz, true)));
        $numbered = array_values(array_filter($some, fn (ProgramStep $step): bool => isset($this->numbers[$step->cuid])));
        $isOne = count($numbered) === 1;

        return [
            ...($numbered === [] ? [] : [new ProgramCheckLine(KnowiiProgramCheckCode::QuizNotFree, ucfirst($this->named($numbered)).($isOne ? ' has a quiz. The quiz is' : ' have a quiz. The quizzes are').' not in the free preview.', $numbered[0]->cuid)]),
            ...array_map(static fn (ProgramStep $step): ProgramCheckLine => new ProgramCheckLine(KnowiiProgramCheckCode::QuizNotFree, 'The optional step "'.($step->title ?? $step->view?->page()?->title).'" has a quiz. The quiz is not in the free preview.', $step->cuid),
                array_values(array_filter($some, fn (ProgramStep $step): bool => ! isset($this->numbers[$step->cuid])))),
        ];
    }

    /**
     * Only its free preview opens it for a member in no group
     */
    private static function isFree(ProgramStep $step): bool
    {
        return $step->view?->page()?->space->visibility === KnowiiSpaceVisibility::Groups && self::isOpenFor(null, $step);
    }

    /**
     * A closed lesson or page that the person who asks can make a free preview: they read its space
     */
    private static function canBecomeFree(ProgramStep $step): bool
    {
        $page = $step->view?->page();

        return $page !== null && ! self::isOpenFor(null, $step) && PagePolicy::canHoldPreviews($page->space);
    }

    /**
     * @param  list<ProgramStep>  $unknown
     * @return list<ProgramCheckLine>
     */
    private function ofTheUnknown(array $unknown): array
    {
        return $unknown === [] ? [] : [new ProgramCheckLine(KnowiiProgramCheckCode::Unknown,
            'You cannot open '.$this->named($unknown).', so this check says nothing about '.(count($unknown) === 1 ? 'it.' : 'them.'), $unknown[0]->cuid)];
    }

    /**
     * The steps, optional ones too, that a member does not see or cannot do now (design 3.6). They have no number, so each has
     * its title
     *
     * @return list<ProgramCheckLine>
     */
    private function ofTheTargets(): array
    {
        $lines = [];
        foreach ($this->steps as $step) {
            $view = $step->view;
            $event = $view?->event();
            [$code, $kind, $says] = match (true) {
                $view?->isDraft() === true => [KnowiiProgramCheckCode::DraftEvent, 'event', 'is a draft: members do not see this step.'],
                $view?->isLostEvent() === true => $event?->state === KnowiiEventState::Cancelled
                    ? [KnowiiProgramCheckCode::CancelledEvent, 'event', 'is cancelled, so this step does not count.']
                    : [KnowiiProgramCheckCode::PastEvent, 'event', 'is over and has no replay, so this step does not count.'],
                self::isEmptyCourse($step) => [KnowiiProgramCheckCode::EmptyCourse, 'course', 'has no lesson, so this step does not count.'],
                default => [null, '', ''],
            };
            if ($code !== null) {
                $lines[] = new ProgramCheckLine($code, 'The '.$kind.' "'.($step->title ?? $event->title ?? $view?->course()?->name).'" '.$says, $step->cuid);
            }
        }

        return $lines;
    }

    /**
     * @return list<ProgramCheckLine>
     */
    private function ofTheTime(): array
    {
        $lines = [];
        $counting = array_values(array_filter($this->steps, fn (ProgramStep $step): bool => isset($this->numbers[$step->cuid])));
        $withoutTime = array_values(array_filter($counting, static fn (ProgramStep $step): bool => $step->minutes === null));
        if ($withoutTime !== []) {
            $lines[] = new ProgramCheckLine(KnowiiProgramCheckCode::NoMinutes, (count($withoutTime) === 1 ? '1 step has' : count($withoutTime).' steps have').' no minutes, so the page shows no total.', $withoutTime[0]->cuid);
        }
        $first = $counting[0] ?? null;
        if ($first !== null && $this->numbers[$first->cuid] === 1 && $first->minutes > self::SHORT_FIRST_STEP) {
            $lines[] = new ProgramCheckLine(KnowiiProgramCheckCode::LongStart, 'The first step takes '.$first->minutes.' min. A first step of '.self::SHORT_FIRST_STEP.' min or less gets more people going.', $first->cuid);
        }

        return $lines;
    }

    /**
     * The people who can start and for whom the step is closed, in the order of the door
     *
     * @return list<AccessGroup|null>
     */
    private function closedStarters(ProgramStep $step): array
    {
        return array_values(array_filter($this->starters, static fn (?AccessGroup $group): bool => ! self::isOpenFor($group, $step)));
    }

    /**
     * "step 8", "steps 5, 6, and 8 to 10": three numbers or more that follow each other are a range
     *
     * @param  list<ProgramStep>  $steps
     */
    private function named(array $steps): string
    {
        $ranges = [];
        foreach ($steps as $step) {
            $number = $this->numbers[$step->cuid];
            $last = count($ranges) - 1;
            if ($last >= 0 && $ranges[$last][1] === $number - 1) {
                $ranges[$last][1] = $number;
            } else {
                $ranges[] = [$number, $number];
            }
        }
        $words = [];
        foreach ($ranges as [$from, $to]) {
            array_push($words, ...($to - $from > 1 ? [$from.' to '.$to] : array_map(strval(...), range($from, $to))));
        }

        return (count($steps) === 1 ? 'step ' : 'steps ').self::listOf($words);
    }

    /**
     * @param  list<AccessGroup|null>  $groups
     * @return list<string>
     */
    private static function namesOf(array $groups): array
    {
        return array_map(static fn (?AccessGroup $group): string => $group->name ?? '', $groups);
    }

    /**
     * "Gold", "Gold and Silver", "Bronze, Gold, and Silver"
     *
     * @param  list<string>  $words
     */
    private static function listOf(array $words): string
    {
        return count($words) > 2 ? implode(', ', array_slice($words, 0, -1)).', and '.$words[count($words) - 1] : implode(' and ', $words);
    }

    /**
     * Nobody can do the step now, whatever the person who asks did with it
     */
    private static function isLost(ProgramStep $step): bool
    {
        return $step->view?->isLostEvent() === true || self::isEmptyCourse($step);
    }

    private static function isEmptyCourse(ProgramStep $step): bool
    {
        return $step->course?->lessons === 0;
    }

    /**
     * The space that decides who opens the step. Null for a web address
     */
    private static function spaceOf(ProgramStep $step): ?Space
    {
        $target = $step->view?->target;

        return $target instanceof Space || $target === null ? $target : $target->space;
    }
}
