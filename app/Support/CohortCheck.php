<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiCommunityMemberRole;
use App\Models\Cohort;
use App\Models\CommunityMember;
use App\Models\Event;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * What a host should know before people enter a cohort (#2064, design 4.1 and 6.3): the steps of the program that the cohort does not open,
 * and who can open them. A cohort that is not made yet opens nothing. It stops nothing.
 *
 * It reads the path as the person who asks reads it. A step that this person cannot open, or whose kind their token does not read, is in
 * `unknown` with its number only, and nothing else in the answer depends on it (as in ProgramCheck).
 */
final readonly class CohortCheck
{
    /**
     * @param  int  $steps  The steps that count
     * @param  list<array{space: Space, steps: list<array{cuid: string, number: ?int, title: ?string}>}>  $closed
     * @param  list<array{cuid: string, number: ?int, title: ?string}>  $drafts  The events that are a draft: no space opens them
     * @param  list<array{cuid: string, number: int}>  $unknown
     * @param  Collection<int, Space>  $opened  What the cohort opens, and the person can open too
     * @param  Collection<int, User>  $openers  The owner, then the admins
     */
    private function __construct(
        public int $steps,
        public array $closed,
        public array $drafts,
        public array $unknown,
        public Collection $opened,
        public Collection $openers,
        public bool $canOpenSpaces,
        public bool $canLetPeopleIn,
    ) {}

    /**
     * The caller checks that the person writes the programs, or runs this cohort
     */
    public static function of(User $reader, Program $program, ?Cohort $cohort): self
    {
        $group = $cohort?->accessGroup;
        ProgramPaths::load($reader, new Collection([$program]), true);
        $number = 0;
        $closed = [];
        $drafts = [];
        $unknown = [];
        foreach ($program->stages as $stage) {
            foreach ($stage->steps as $step) {
                $counts = ProgramCounts::countsStep($step);
                $number += $counts ? 1 : 0;
                if ($step->view?->isOpen !== true || ! $step->readerReadsKind) {
                    if ($counts) {
                        $unknown[] = ['cuid' => $step->cuid, 'number' => $number];
                    }

                    continue;
                }
                $line = ['cuid' => $step->cuid, 'number' => $counts ? $number : null, 'title' => self::titleOf($step)];
                $space = CohortSpaces::ofStep($step);
                if (CohortSpaces::isDraft($step)) {
                    $drafts[] = $line;
                } elseif ($space !== null && ! $step->view->isLostEvent() && ! ProgramCheck::isOpenFor($group, $step)) {
                    $closed[$space->id] ??= ['space' => $space, 'steps' => []];
                    $closed[$space->id]['steps'][] = $line;
                }
            }
        }
        $opened = $cohort === null ? new Collection : ReadableSpaces::among($reader, CohortSpaces::openedBy($cohort))->values();

        return new self($number, array_values($closed), $drafts, $unknown, $opened, self::openersOf($program), Gate::forUser($reader)->allows('manageAccessGroups', $program->community),
            $cohort === null || CohortSpaces::canGive($reader, $cohort));
    }

    private static function titleOf(ProgramStep $step): ?string
    {
        $target = $step->view?->target;

        return $step->title ?? ($target instanceof Page || $target instanceof Event ? $target->title : $target?->name);
    }

    /**
     * @return Collection<int, User>
     */
    private static function openersOf(Program $program): Collection
    {
        $community = $program->community;
        $admins = CommunityMember::query()->where('community_id', $community->id)->where('role', KnowiiCommunityMemberRole::Admin)->select('user_id');

        return User::query()->whereKey($community->owner_id)->orWhereIn('id', $admins)
            ->orderByRaw('id = ? DESC, lower(name), id', [$community->owner_id])->limit(Constants::MAX_OPENERS_NAMED)->get();
    }
}
