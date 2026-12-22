<?php

namespace App\Enums;

/**
 * What the reporter reads about their report (#1394, ADR 0081, decision 13 of the reports design): the result for the
 * item, never the rule, the note, who decided or who else reported. WARNING: aligned with REPORT_RESULTS (report.schema.ts)
 */
enum KnowiiReportResult: string
{
    case Open = 'open';
    case Removed = 'removed';
    case Kept = 'kept';
    // The item went before a decision: "No longer there"
    case Gone = 'gone';
    case NotDecided = 'not_decided';
    // A profile case that removed the member from the community
    case RemovedFromCommunity = 'removed_from_community';
    // The team kept the item and removed its author from the community
    case KeptMemberRemoved = 'kept_member_removed';
    // A report that its reporter withdrew from a case that the operator holds: in the export of the reporter only
    case Withdrawn = 'withdrawn';

    /**
     * The words of the result on the screens, the one source: the API sends them, and no client keeps a copy
     */
    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Removed => 'Removed',
            self::Kept => 'Kept',
            self::Gone => 'No longer there',
            self::NotDecided => 'Not decided',
            self::RemovedFromCommunity => 'Removed from the community',
            self::KeptMemberRemoved => 'Kept, and the author was removed from the community',
            self::Withdrawn => 'Withdrawn',
        };
    }

    /**
     * @return list<string>
     */
    public static function toStringArray(): array
    {
        return array_column(self::cases(), 'value');
    }
}
