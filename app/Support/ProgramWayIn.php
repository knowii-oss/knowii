<?php

namespace App\Support;

use App\Enums\KnowiiProgramDoor;
use App\Http\Resources\LockedSpaceResource;
use App\Models\Community;
use App\Models\Program;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * How a person whom the door does not let in gets access (#1867, design 6.2): the link of the managers, else the lock screen
 * of the first closed step whose space shows itself locked to them, else the team. It names no group. The page of the program
 * and the end of a free lesson (design free-preview.md, 9.5) use the same object.
 */
final readonly class ProgramWayIn
{
    private function __construct(
        // The link of the managers: its words and an http or https address
        private ?string $name = null,
        private ?string $url = null,
        private ?Space $lockedSpace = null,
    ) {}

    /**
     * After ProgramPaths and ProgramProgress gave the path to this reader. Null for a person who does not try
     * (ProgramContext::tries)
     */
    public static function of(User $reader, Program $program): ?self
    {
        if (! ProgramContext::tries($reader, $program, $program->progress?->startedAt !== null)) {
            return null;
        }

        return self::linkOf($program) ?? new self(lockedSpace: self::firstLockedSpace($program));
    }

    /**
     * For the programs of a list, which have no steps: whether the reader can start each one, and the link. Never a space or
     * the team: the page of the program has them. The roles are read once for the whole list
     *
     * @param  Collection<int, Program>  $programs  After ProgramProgress::dates
     */
    public static function loadList(User $reader, Community $community, Collection $programs): void
    {
        ProgramPaths::loadDoors($programs);
        $read = static function () use ($reader, $programs): void {
            foreach ($programs as $program) {
                $program->canStart = $reader->can('start', $program);
                $program->wayIn = ProgramContext::tries($reader, $program, $program->progress?->startedAt !== null) ? self::linkOf($program) : null;
            }
        };
        // The door for every member asks for no role
        $programs->contains('door', KnowiiProgramDoor::Groups) ? CommunityRoles::withKnownReader($reader, $community, $read) : $read();
    }

    /**
     * WARNING: aligned with programWayInSchema (program.schema.ts)
     *
     * @return array{type: 'link', name: string, url: string}|array{type: 'locked_space', space: LockedSpaceResource}|array{type: 'team'}
     */
    public function toArray(): array
    {
        return match (true) {
            $this->name !== null && $this->url !== null => ['type' => 'link', 'name' => $this->name, 'url' => $this->url],
            $this->lockedSpace !== null => ['type' => 'locked_space', 'space' => $this->lockedSpace->toResource(LockedSpaceResource::class)],
            default => ['type' => 'team'],
        };
    }

    private static function linkOf(Program $program): ?self
    {
        return $program->way_in_name === null || $program->way_in_url === null ? null : new self($program->way_in_name, $program->way_in_url);
    }

    private static function firstLockedSpace(Program $program): ?Space
    {
        foreach ($program->stages as $stage) {
            $step = $stage->steps->first(static fn (ProgramStep $step): bool => $step->required && $step->readerReadsKind && $step->view?->lockedSpace !== null);
            if ($step !== null) {
                return $step->view?->lockedSpace;
            }
        }

        return null;
    }
}
