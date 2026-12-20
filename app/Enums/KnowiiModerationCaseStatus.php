<?php

namespace App\Enums;

/**
 * The state of a moderation case (#1394, ADR 0081): open until a person decides (`decided`), until its item goes
 * (`gone`), or until it closes because nobody may decide on it or it waited too long (`not_decided`, slice R2b).
 * WARNING: aligned with MODERATION_CASE_STATUSES (report.schema.ts) and the check of the table `moderation_cases`
 */
enum KnowiiModerationCaseStatus: string
{
    case Open = 'open';
    case Decided = 'decided';
    case Gone = 'gone';
    case NotDecided = 'not_decided';

    /**
     * @return list<string>
     */
    public static function toStringArray(): array
    {
        return array_column(self::cases(), 'value');
    }
}
