<?php

namespace App\Support;

use App\Enums\KnowiiCohortRefusal;
use App\Enums\KnowiiSpaceVisibility;
use App\Exceptions\ConflictException;
use App\Models\Cohort;
use App\Models\Event;
use App\Models\Program;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * The spaces that a cohort opens for its people (#2064, ADR 0108, design 6.3): App\Actions\Cohorts\OpenCohortSpaces adds them, and who lets a
 * person into the cohort gives no more than what they can open themself.
 */
final class CohortSpaces
{
    /**
     * Whether this person can open each space that the cohort opens. The owner and the admins can, and so does a host of it
     */
    public static function canGive(User $user, Cohort $cohort): bool
    {
        $spaces = self::openedBy($cohort);

        return ReadableSpaces::among($user, $spaces)->count() === $spaces->count();
    }

    /**
     * Before the person lets somebody in: a host, a kept place, a cohort that opens, a door. Inside the transaction that holds the cohort
     *
     * @throws ConflictException
     */
    public static function ensureCanGive(User $user, Cohort $cohort): void
    {
        if (! self::canGive(RightOfNow::person($user), $cohort)) {
            throw KnowiiCohortRefusal::Spaces->exception();
        }
    }

    /**
     * @return Collection<int, Space>
     */
    public static function openedBy(Cohort $cohort): Collection
    {
        return $cohort->accessGroup->spaces()->orderByRaw('lower(spaces.name)')->orderBy('spaces.id')->get();
    }

    /**
     * The spaces for some groups that the program points at and that this person can open, by cuid
     *
     * @return array<string, Space>
     */
    public static function ofTheProgram(User $reader, Program $program): array
    {
        ProgramPaths::load($reader, new Collection([$program]), true);
        $spaces = [];
        foreach ($program->stages as $stage) {
            foreach ($stage->steps as $step) {
                $space = $step->readerReadsKind ? self::ofStep($step) : null;
                if ($space?->visibility === KnowiiSpaceVisibility::Groups) {
                    $spaces[$space->cuid] = $space;
                }
            }
        }

        return $spaces;
    }

    /**
     * The space that decides who opens an open step. Null for a web address and for a closed step
     */
    public static function ofStep(ProgramStep $step): ?Space
    {
        $target = $step->view?->target;

        return $target instanceof Space || $target === null ? $target : $target->space;
    }

    /**
     * An event that is a draft is open for no group: no space opens it
     */
    public static function isDraft(ProgramStep $step): bool
    {
        $target = $step->view?->target;

        return $target instanceof Event && $target->isDraft();
    }
}
