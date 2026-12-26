<?php

namespace App\Support;

use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The locks of a start, of a mark, of "Continue" and of a leave of a program (#1864), always in this order: the community, the
 * person, the programs in the order of the id, then the spaces, the pages, the events and the resources of the items, each in
 * the order of the id. The managers take the community and the program first too, and a member who leaves the community takes
 * the community and the membership.
 *
 * Every method runs inside a transaction. The one that is outside the others starts again after a deadlock (`ATTEMPTS`): the
 * end of an account and the delete of a space take their rows in another order.
 */
final class ProgramLocks
{
    public const int ATTEMPTS = 3;

    /**
     * The changes of one person come one after the other, so each one sees the marks and the starts of the one before it. And
     * the person stays a member until the commit: a member who leaves waits, and then takes these rows too
     * (Community::removeUser). The owner has no membership: the row of their account holds in its place, after the community,
     * as in TransferCommunityOwnership.
     *
     * @throws ModelNotFoundException
     */
    public static function member(User $user, int $communityId): void
    {
        $community = Community::query()->whereKey($communityId)->lock('for key share')->firstOrFail(['id', 'owner_id']);
        $person = $community->owner_id === $user->id
            ? User::query()->whereKey($user->id)
            : CommunityMember::query()->where('community_id', $communityId)->where('user_id', $user->id);
        // Not `for update`: a row that points at the person or at the membership does not have to wait
        $person->lock('for no key update')->firstOrFail(['id']);
    }

    /**
     * The program as it is stored now. A manager who changes it, takes it back or deletes it waits
     *
     * @throws ModelNotFoundException<Program>
     */
    public static function program(Program $program): Program
    {
        return Program::query()->whereKey($program->id)->lock('for share')->firstOrFail()->setRelation('community', $program->community);
    }

    /**
     * The programs that the person started and that hold one of these items: their paths stay as they are until the commit. A
     * program with a whole course holds each of its lessons. The result of a stage is no step: it completes nothing
     *
     * @return list<int> The ids of the programs
     */
    public static function startedWith(User $user, DoableItems $items): array
    {
        return self::idsOf(Program::query()
            ->whereIn('id', ProgramEnrolment::query()->where('user_id', $user->id)->select('program_id'))
            ->whereIn('id', ProgramStep::query()->where(static function (Builder $step) use ($items): void {
                $step->whereIn('page_id', [...$items->lessons, ...$items->of('page_id')])->orWhereIn('id', $items->of('program_step_id'));
                foreach (['space_id', 'event_id', 'community_resource_id'] as $column) {
                    if ($items->of($column) !== []) {
                        $step->orWhereIn($column, $items->of($column));
                    }
                }
                if ($items->lessons !== []) {
                    $step->orWhereIn('space_id', Page::query()->whereKey($items->lessons)->select('space_id'));
                }
            })->select('program_id'))
            ->orderBy('id')->lock('for share'));
    }

    /**
     * The items that are still there. They stay until the commit: a delete of an item, or of its space, waits
     *
     * @return array{DoableItems, array<int, int>} The items, and the space of each lesson by the id of the lesson
     */
    public static function items(DoableItems $items): array
    {
        $pages = [...$items->lessons, ...$items->of('page_id')];
        // The spaces first: a delete of a space takes its pages, its events and its resources in no order
        $inSpaces = array_filter([
            [Page::class, $pages],
            [Event::class, $items->of('event_id')],
            [CommunityResource::class, $items->of('community_resource_id')],
        ], static fn (array $of): bool => $of[1] !== []);
        $spaces = [];
        if ($inSpaces !== [] || $items->of('space_id') !== []) {
            $spaces = self::idsOf(Space::query()->where(static function (Builder $space) use ($inSpaces, $items): void {
                $space->whereIn('id', $items->of('space_id'));
                foreach ($inSpaces as [$model, $ids]) {
                    $space->orWhereIn('id', $model::query()->whereKey($ids)->select('space_id'));
                }
            })->orderBy('id')->lock('for key share'));
        }

        $spaceOfPage = [];
        foreach ($pages === [] ? [] : Page::query()->whereKey($pages)->orderBy('id')->lock('for key share')->get(['id', 'space_id']) as $page) {
            $spaceOfPage[$page->id] = $page->space_id;
        }
        $left = [
            'page_id' => array_values(array_filter($items->of('page_id'), static fn (int $id): bool => isset($spaceOfPage[$id]))),
            'space_id' => array_values(array_intersect($items->of('space_id'), $spaces)),
            // The caller holds their programs
            'program_step_id' => $items->of('program_step_id'),
            'program_stage_id' => $items->of('program_stage_id'),
        ];
        foreach (['event_id' => Event::class, 'community_resource_id' => CommunityResource::class] as $column => $model) {
            $ids = $items->of($column);
            $left[$column] = $ids === [] ? [] : self::idsOf($model::query()->whereKey($ids)->orderBy('id')->lock('for key share'));
        }

        return [
            new DoableItems(array_values(array_filter($items->lessons, static fn (int $id): bool => isset($spaceOfPage[$id]))), array_filter($left, static fn (array $ids): bool => $ids !== [])),
            $spaceOfPage,
        ];
    }

    /**
     * @param  Builder<covariant Model>  $rows
     * @return list<int>
     */
    private static function idsOf(Builder $rows): array
    {
        return array_values($rows->pluck('id')->map(static fn ($id): int => is_numeric($id) ? (int) $id : 0)->all());
    }
}
