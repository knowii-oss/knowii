<?php

namespace App\Support;

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiReportItemKind;
use App\Models\Community;
use App\Models\ModerationCase;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * What other parts of the application may ask about the moderation cases (#1394, ADR 0081)
 */
final class ModerationCases
{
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
     * author and the space of the item). The live update of the queue goes to them.
     *
     * @return list<User>
     */
    public static function decidersOf(ModerationCase $case): array
    {
        $community = $case->community;
        $roles = [KnowiiCommunityMemberRole::Admin->value];
        if ($community->moderatorsCan(KnowiiModeratorPermission::DeleteContent)) {
            $roles[] = KnowiiCommunityMemberRole::Moderator->value;
        }

        // The policy reads the communities and the access groups of each person
        $candidates = $community->users()->wherePivotIn('role', $roles)->with(['communities', 'accessGroups'])->orderBy('users.id')->get()->prepend($community->owner);

        return array_values($candidates->unique('id')->filter(static fn (User $user): bool => Gate::forUser($user)->allows('view', $case))->all());
    }
}
