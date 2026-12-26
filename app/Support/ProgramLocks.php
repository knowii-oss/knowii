<?php

namespace App\Support;

use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramStep;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The locks of a start, of a mark and of a leave of a program (#1864), always in this order: the community, the membership,
 * the programs in the order of the id, the enrolments of the person in the order of the id, then the item. The managers take
 * the community and the program first too, and a member who leaves the community takes the community and the membership.
 *
 * Every method runs inside a transaction.
 */
final class ProgramLocks
{
    /**
     * The person stays a member until the commit: a member who leaves waits, and then takes these rows too
     * (Community::removeUser). The owner has no membership: the row of the community holds for them.
     *
     * @throws ModelNotFoundException
     */
    public static function member(User $user, int $communityId): void
    {
        $community = Community::query()->whereKey($communityId)->lock('for key share')->firstOrFail(['id', 'owner_id']);
        if ($community->owner_id !== $user->id) {
            CommunityMember::query()->where('community_id', $communityId)->where('user_id', $user->id)->lock('for key share')->firstOrFail(['id']);
        }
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
     * The programs that the person started and that hold one of these items, with their enrolments locked: two marks of one
     * person come one after the other, so the last one sees that the program is complete
     *
     * @param  list<int>  $pageIds
     * @param  list<int>  $stepIds
     * @return list<int> The ids of the programs
     */
    public static function startedWith(User $user, array $pageIds, array $stepIds): array
    {
        $ids = Program::query()
            ->whereIn('id', ProgramEnrolment::query()->where('user_id', $user->id)->select('program_id'))
            ->whereIn('id', ProgramStep::query()->where(static fn (Builder $step): Builder => $step->whereIn('page_id', $pageIds)->orWhereIn('id', $stepIds))->select('program_id'))
            ->orderBy('id')->lock('for share')->pluck('id')->map(static fn ($id): int => is_numeric($id) ? (int) $id : 0)->all();
        if ($ids !== []) {
            ProgramEnrolment::query()->where('user_id', $user->id)->whereIn('program_id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
        }

        return array_values($ids);
    }
}
