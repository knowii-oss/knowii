<?php

namespace App\Support;

use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiReportItemKind;
use App\Models\Community;
use App\Models\ModerationCase;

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
}
