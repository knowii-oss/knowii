<?php

namespace App\Support;

use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The locks of a start, of a mark, of "Continue" and of a leave of a program (#1864), always in this order: the community, the
 * person, the programs in the order of the id, then the spaces and the pages of the items in the order of the id. The managers
 * take the community and the program first too, and a member who leaves the community takes the community and the membership.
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
     * The programs that the person started and that hold one of these items: their paths stay as they are until the commit
     *
     * @param  list<int>  $pageIds
     * @param  list<int>  $stepIds
     * @return list<int> The ids of the programs
     */
    public static function startedWith(User $user, array $pageIds, array $stepIds): array
    {
        return array_values(Program::query()
            ->whereIn('id', ProgramEnrolment::query()->where('user_id', $user->id)->select('program_id'))
            ->whereIn('id', ProgramStep::query()->where(static fn (Builder $step): Builder => $step->whereIn('page_id', $pageIds)->orWhereIn('id', $stepIds))->select('program_id'))
            ->orderBy('id')->lock('for share')->pluck('id')->map(static fn ($id): int => is_numeric($id) ? (int) $id : 0)->all());
    }

    /**
     * The pages that are still there. They stay until the commit: a delete of a page, or of its space, waits
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public static function pages(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        // The spaces first: a delete of a space takes its pages in no order
        Space::query()->whereIn('id', Page::query()->whereKey($ids)->select('space_id'))->orderBy('id')->lock('for key share')->get(['id']);

        return array_values(Page::query()->whereKey($ids)->orderBy('id')->lock('for key share')->pluck('id')->map(static fn ($id): int => is_numeric($id) ? (int) $id : 0)->all());
    }
}
