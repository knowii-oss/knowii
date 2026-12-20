<?php

namespace App\Enums;

/**
 * What started a moderation case (#1394, ADR 0081): the report of a member, or the team itself through a direct delete or
 * removal (slice R5). WARNING: aligned with MODERATION_SOURCES (report.schema.ts) and the check of the table
 * `moderation_cases`
 */
enum KnowiiModerationSource: string
{
    case Report = 'report';
    case Team = 'team';

    /**
     * @return list<string>
     */
    public static function toStringArray(): array
    {
        return array_column(self::cases(), 'value');
    }
}
