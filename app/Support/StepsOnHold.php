<?php

namespace App\Support;

use App\Enums\KnowiiEventState;
use App\Models\Community;
use App\Models\Event;
use App\Models\Program;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The steps that do not count for one person because nobody can do them now (#1865, design 4.2), for an answer that has no
 * path: a list of programs, and the line of a page. ProgramStep::isOnHold is the same rule for a path that is loaded, and the
 * same table of cases tests both.
 *
 * Only a step that the person can open is on hold: a closed one counts, whatever happens to its target.
 */
final class StepsOnHold
{
    /**
     * A step is shown to a member: its target is there, and it is no draft. ProgramCounts::countsStep says the same for a path
     *
     * @param  literal-string  $steps  The table or the alias of the steps
     * @return literal-string
     */
    public static function shown(string $steps): string
    {
        return '('.$steps.".kind = 'link' OR num_nonnulls(".$steps.'.page_id, '.$steps.'.space_id, '.$steps.'.community_resource_id) = 1'
            .' OR EXISTS (SELECT 1 FROM events WHERE events.id = '.$steps.".event_id AND events.state <> 'draft'))";
    }

    /**
     * Nobody can do the step now, and the person did not do it. It has the bindings of `bindings`
     *
     * @param  literal-string  $steps  The table or the alias of the steps
     * @return literal-string
     */
    public static function holding(string $steps): string
    {
        return '((EXISTS (SELECT 1 FROM events WHERE events.id = '.$steps.'.event_id'
            ." AND (events.state = 'cancelled' OR (events.state = 'published' AND events.ends_at < ? AND events.replay_url IS NULL)))"
            .' AND NOT EXISTS (SELECT 1 FROM program_marks WHERE program_marks.event_id = '.$steps.'.event_id AND program_marks.user_id = ?))'
            .' OR EXISTS (SELECT 1 FROM spaces WHERE spaces.id = '.$steps.".space_id AND spaces.type = 'course'"
            ." AND NOT EXISTS (SELECT 1 FROM pages WHERE pages.space_id = spaces.id AND pages.kind = 'page')))";
    }

    /**
     * The target of the step is there. A person who writes the program sees the step of a draft too: a closed one when the
     * draft is not theirs to see, so it counts for them as every closed step
     *
     * @param  literal-string  $steps  The table or the alias of the steps
     * @return literal-string
     */
    public static function there(string $steps): string
    {
        return '('.$steps.".kind = 'link' OR num_nonnulls(".$steps.'.page_id, '.$steps.'.space_id, '.$steps.'.event_id, '.$steps.'.community_resource_id) = 1)';
    }

    /**
     * A list of ids as one binding: `program_steps.id = ANY(?)`
     *
     * @param  list<int>  $ids
     */
    public static function arrayOf(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }

    /**
     * @return array{Carbon, int}
     */
    public static function bindings(User $reader): array
    {
        return [now(), $reader->id];
    }

    /**
     * The required steps of these programs that are on hold for the reader. One query when there is none, whatever the number
     * of programs and of steps; with one, the queries of ReadableSpaces too
     *
     * @param  Collection<int, Program>  $programs
     * @param  bool  $manages  Whether the reader writes the programs: then also the steps of the drafts that they can see
     * @return list<int> The ids of the steps
     */
    public static function among(User $reader, Collection $programs, bool $manages): array
    {
        $steps = ProgramStep::query()->whereIn('program_id', $programs->modelKeys())->where('required', true)
            ->where(static function (Builder $step) use ($reader, $manages): void {
                $step->whereRaw(self::holding('program_steps'), self::bindings($reader));
                if ($manages) {
                    $step->orWhereIn('event_id', Event::query()->where('state', KnowiiEventState::Draft)->select('id'));
                }
            });

        return self::open($reader, $steps->get(['id', 'space_id', 'event_id']));
    }

    /**
     * The ones that the reader can open
     *
     * @param  Collection<int, ProgramStep>  $steps  Steps that nobody can do now
     * @return list<int> The ids of the steps
     */
    public static function open(User $reader, Collection $steps): array
    {
        if ($steps->isEmpty()) {
            return [];
        }
        $steps->load(['event:id,community_id,space_id,host_id,state']);
        $spaceOf = static fn (ProgramStep $step): int => $step->space_id ?? $step->event->space_id ?? 0;
        $spaces = Space::query()->with('community')->whereKey($steps->map($spaceOf)->unique()->all())->get();
        $communities = $spaces->map(static fn (Space $space): Community => $space->community)->keyBy('id')->all();

        // One read of the role for the spaces and for the drafts
        return CommunityRoles::withKnownAdminsIn($communities, [$reader->id], static function () use ($reader, $steps, $spaces, $spaceOf): array {
            $readable = ReadableSpaces::among($reader, $spaces);
            $gate = Gate::forUser($reader);
            $open = $steps->filter(static function (ProgramStep $step) use ($gate, $readable, $spaceOf): bool {
                $space = $readable->get($spaceOf($step));

                return $space !== null && ($step->event === null || $gate->allows('view', $step->event->setRelation('space', $space)->setRelation('community', $space->community)));
            });

            return array_values($open->map(static fn (ProgramStep $step): int => $step->id)->all());
        });
    }
}
