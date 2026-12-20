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

    /**
     * The word of the result on the screens. WARNING: aligned with REPORT_RESULT_LABELS (report.schema.ts)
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
