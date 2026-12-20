<?php

namespace App\Support;

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiReportItemKind;
use App\Models\Community;
use App\Models\ModerationCase;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * What other parts of the application may ask about the moderation cases (#1394, ADR 0081)
 */
final class ModerationCases
{
    /**
     * The cases that one query of decidersOfAny() names at most
     */
    private const int CASES_PER_QUERY = 500;

    /**
     * The queue of the team as the person reads it (slice R2a): the cases of the community that they may decide on, with
     * what a line shows. `open` (the default): the open cases, oldest first. `closed`: the decided cases and the cases that
     * closed without a decision, the latest close first. The API and the page of the queue read the same list.
     *
     * @return Builder<ModerationCase>
     */
    public static function queue(User $user, Community $community, ?string $status, ?string $itemKind = null): Builder
    {
        $query = ModerationCase::query()->decidableBy($user, $community)
            ->with(['author', 'space', 'decider', 'reports:id,moderation_case_id,reason'])
            ->withCount('reports');
        if ($status === 'closed') {
            $query->where('status', '!=', KnowiiModerationCaseStatus::Open->value)->orderByDesc('closed_at')->orderByDesc('id');
        } else {
            $query->where('status', KnowiiModerationCaseStatus::Open->value)->orderBy('created_at')->orderBy('id');
        }
        if ($itemKind !== null) {
            $query->where('item_kind', $itemKind);
        }

        return $query;
    }

    /**
     * The person may remove the author of the case from the community (the box "Also remove <name> from the community"):
     * the right "manage members", a rank above the author, and an author who is still a member. DecideModerationCase checks
     * the same before it changes anything. A token also needs `communities:write`, the ability of the removal of a member.
     */
    public static function mayRemoveAuthor(User $user, ModerationCase $case): bool
    {
        $community = $case->community;
        $author = $case->author;
        $membership = $author !== null ? $community->getMemberById($author->id) : null;

        return $membership !== null
            && InvitationGrants::tokenAllows($user, 'communities:write')
            && Gate::forUser($user)->allows('removeCommunityMember', $community)
            && CommunityRoles::canActOn($user, $community, $membership->role);
    }

    /**
     * The oldest open case of the community that the person may decide on, other than the given one: "Next open report"
     */
    public static function nextOpenCase(User $user, ModerationCase $case): ?string
    {
        $cuid = ModerationCase::query()->decidableBy($user, $case->community)
            ->where('status', KnowiiModerationCaseStatus::Open->value)
            ->whereKeyNot($case->id)
            ->orderBy('created_at')->orderBy('id')
            ->value('cuid');

        return is_string($cuid) ? $cuid : null;
    }

    /**
     * The number of open cases of the community that the person may decide on: the number of the community menu
     */
    public static function openCount(User $user, Community $community): int
    {
        return ModerationCase::query()->decidableBy($user, $community)->where('status', KnowiiModerationCaseStatus::Open->value)->count();
    }

    /**
     * Whether an item is under an open report: the mail layer holds the mails about it while a case is open (the
     * notification design, rules 6.2 point 5 and 6.8 point 8). It changes nothing on the screens.
     */
    public static function hasOpenCase(Community $community, KnowiiReportItemKind $kind, string $itemCuid): bool
    {
        return ModerationCase::query()
            ->where('community_id', $community->id)
            ->where('item_kind', $kind->value)
            ->where('item_cuid', $itemCuid)
            ->where('status', KnowiiModerationCaseStatus::Open->value)
            ->exists();
    }

    /**
     * The people who may decide on the case now (slice R2a of the reports design): the owner, the admins and, when the
     * community gives them "delete content", the moderators, each through ModerationCasePolicy::view (the rank of the
     * author and the space of the item).
     *
     * @return list<User>
     */
    public static function decidersOf(ModerationCase $case): array
    {
        return array_values(self::teamOf($case->community)->filter(static fn (User $user): bool => Gate::forUser($user)->allows('view', $case))->all());
    }

    /**
     * The people who may decide now on at least one of these cases of the community: the live update of the queue goes to
     * them. The team is read once, then one query per person with the database form of the same rule
     * (ModerationCase::scopeDecidableBy) for each part of 500 cases, so the cost follows the size of the team, not the
     * number of cases. The cases must still exist.
     *
     * @param  list<int>  $caseIds
     * @return list<User>
     */
    public static function decidersOfAny(Community $community, array $caseIds): array
    {
        if ($caseIds === []) {
            return [];
        }
        $parts = array_chunk($caseIds, self::CASES_PER_QUERY);

        return array_values(self::teamOf($community)
            ->filter(static function (User $user) use ($community, $parts): bool {
                foreach ($parts as $part) {
                    if (ModerationCase::query()->decidableBy($user, $community)->whereKey($part)->exists()) {
                        return true;
                    }
                }

                return false;
            })
            ->all());
    }

    /**
     * The people of the team who may hold "delete content": the owner, the admins and, when the community gives them the
     * right, the moderators. Each one still passes the rule of a case or not.
     *
     * @return Collection<int, User>
     */
    private static function teamOf(Community $community): Collection
    {
        $roles = [KnowiiCommunityMemberRole::Admin->value];
        if ($community->moderatorsCan(KnowiiModeratorPermission::DeleteContent)) {
            $roles[] = KnowiiCommunityMemberRole::Moderator->value;
        }

        // The rule reads the communities and the access groups of each person
        return $community->users()->wherePivotIn('role', $roles)->with(['communities', 'accessGroups'])->orderBy('users.id')->get()
            ->prepend($community->owner)
            ->unique('id')
            ->values();
    }
}
