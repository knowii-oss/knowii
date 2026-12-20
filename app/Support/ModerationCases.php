<?php

namespace App\Support;

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiReportItemKind;
use App\Models\Community;
use App\Models\ModerationCase;
use App\Models\User;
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
