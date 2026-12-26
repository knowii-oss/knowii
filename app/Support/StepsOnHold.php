<?php

namespace App\Support;

use App\Enums\KnowiiSpaceType;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\Event;
use App\Models\Program;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\Gate;
use stdClass;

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
    private static function holding(string $steps): string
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
    private static function bindings(User $reader): array
    {
        return [now(), $reader->id];
    }

    /**
     * The required steps of these programs that are on hold for the reader. One query for the events and the courses with their
     * spaces and the groups of these, whatever the number of programs. With such a step, at most two more: the role of the
     * reader and the groups of the reader. The state of a target never changes the number of queries
     *
     * @param  Collection<int, Program>  $programs  A caller that knows their community sets it before
     * @param  bool  $manages  Whether the reader writes the programs: then also the steps of the drafts that they can see
     * @return list<int> The ids of the steps
     */
    public static function among(User $reader, Collection $programs, bool $manages): array
    {
        $rows = self::read($reader, $manages, ProgramStep::query()->toBase()->whereIn('program_steps.program_id', $programs->modelKeys())->where('program_steps.required', true));
        if ($rows->isEmpty()) {
            return [];
        }
        $communities = [];
        foreach ($programs->loadMissing('community') as $program) {
            $communities[$program->community_id] = $program->community;
        }

        return self::openOf($reader, $communities, $rows);
    }

    /**
     * The ones of these steps that are on hold for the reader
     *
     * @param  Community  $community  The one of the steps
     * @param  list<int>  $ids  Steps to an event or to a space
     * @return list<int> The ids of the steps
     */
    public static function of(User $reader, Community $community, array $ids): array
    {
        return $ids === [] ? [] : self::openOf($reader, [$community->id => $community], self::read($reader, false, ProgramStep::query()->toBase()->whereIn('program_steps.id', $ids)));
    }

    /**
     * The events and the courses among these steps, on hold or not (`on_hold`), with what the policies read of them, in one
     * query: the event, the space, and the access groups that open the space
     *
     * @param  bool  $withDrafts  A draft is on hold too
     * @param  Builder  $steps  Over `program_steps`
     * @return BaseCollection<int, stdClass>
     */
    private static function read(User $reader, bool $withDrafts, Builder $steps): BaseCollection
    {
        return $steps
            ->leftJoin('events', 'events.id', '=', 'program_steps.event_id')
            ->join('spaces', static fn (JoinClause $on) => $on->whereRaw('spaces.id = coalesce(program_steps.space_id, events.space_id)'))
            ->where(static fn (Builder $step) => $step->whereNotNull('program_steps.event_id')->orWhere('spaces.type', KnowiiSpaceType::Course))
            ->select(['program_steps.id AS step_id', 'program_steps.event_id', 'events.host_id', 'events.state', 'spaces.id', 'spaces.community_id', 'spaces.space_group_id', 'spaces.visibility', 'spaces.type'])
            ->selectRaw('('.self::holding('program_steps').($withDrafts ? " OR events.state = 'draft'" : '').') AS on_hold', self::bindings($reader))
            ->selectRaw('ARRAY(SELECT access_group_id FROM access_group_space WHERE access_group_space.space_id = spaces.id) AS access_groups')
            ->selectRaw('ARRAY(SELECT access_group_id FROM access_group_space_group WHERE access_group_space_group.space_group_id = spaces.space_group_id) AS group_access_groups')
            ->get();
    }

    /**
     * The rows on hold that the reader can open. The policies decide, over what the one query brought. They decide on every
     * row: what they read of the reader is then the same, whatever the state of the targets
     *
     * @param  array<int, Community>  $communities  The communities of the steps, by id
     * @param  BaseCollection<int, stdClass>  $rows  As `read` gives them
     * @return list<int> The ids of the steps
     */
    private static function openOf(User $reader, array $communities, BaseCollection $rows): array
    {
        $gate = Gate::forUser($reader);
        $canOpen = static function (stdClass $row) use ($gate, $communities): bool {
            $space = self::spaceOf($row, $communities);
            if (! is_numeric($row->event_id)) {
                return $gate->allows('view', $space);
            }
            $event = (new Event)->newFromBuilder(['id' => $row->event_id, 'community_id' => $row->community_id, 'space_id' => $row->id, 'host_id' => $row->host_id, 'state' => $row->state])
                ->setRelation('community', $space->community)->setRelation('space', $space);

            // The rule of an event holds the one of its space (EventPolicy)
            return $gate->allows('view', $event);
        };
        // The owner needs no role: nothing is read for them
        $notOwned = array_filter($communities, static fn (Community $community): bool => ! $reader->ownsCommunity($community));

        return CommunityRoles::withKnownAdminsIn($notOwned, [$reader->id], static function () use ($rows, $canOpen): array {
            $onHold = [];
            foreach ($rows as $row) {
                $id = $row->step_id;
                if ($canOpen($row) && $row->on_hold === true && is_numeric($id)) {
                    $onHold[] = (int) $id;
                }
            }

            return $onHold;
        });
    }

    /**
     * The space of a row, with what SpacePolicy::view reads of it and nothing more: a rule that asks for another field fails in
     * the tests (`Model::shouldBeStrict`)
     *
     * @param  array<int, Community>  $communities
     */
    private static function spaceOf(stdClass $row, array $communities): Space
    {
        $groups = static function (string $list): Collection {
            $ids = array_filter(explode(',', trim($list, '{}')), is_numeric(...));

            return new Collection(array_map(static fn (string $id): AccessGroup => (new AccessGroup)->newFromBuilder(['id' => (int) $id]), array_values($ids)));
        };
        $space = (new Space)->newFromBuilder(['id' => $row->id, 'community_id' => $row->community_id, 'space_group_id' => $row->space_group_id, 'visibility' => $row->visibility, 'type' => $row->type]);

        return $space
            ->setRelation('community', $communities[$space->community_id])
            ->setRelation('accessGroups', $groups(is_string($row->access_groups) ? $row->access_groups : ''))
            ->setRelation('spaceGroup', (new SpaceGroup)->newFromBuilder(['id' => $row->space_group_id])
                ->setRelation('accessGroups', $groups(is_string($row->group_access_groups) ? $row->group_access_groups : '')));
    }
}
