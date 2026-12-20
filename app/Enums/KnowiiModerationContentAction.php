<?php

namespace App\Enums;

/**
 * What the team did with the content of a decided case (#1394, ADR 0081, slice R2b): kept it, removed it, or removed it
 * with the replies or the comments of other people under it (ADR 0050). Null while the case is open.
 * WARNING: aligned with MODERATION_CONTENT_ACTIONS (report.schema.ts) and the check of the table `moderation_cases`
 */
enum KnowiiModerationContentAction: string
{
    case Kept = 'kept';
    case Removed = 'removed';
    case RemovedWithReplies = 'removed_with_replies';

    public function removes(): bool
    {
        return $this !== self::Kept;
    }

    /**
     * @return list<string>
     */
    public static function toStringArray(): array
    {
        return array_column(self::cases(), 'value');
    }
}
