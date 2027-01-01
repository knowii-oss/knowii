<?php

namespace App\Enums;

/**
 * Why a person is in an access group (#1452, ADR 0088). A new value goes in the check of `access_group_grants` too.
 */
enum KnowiiAccessReasonKind: string
{
    case Manual = 'manual';
    case Invitation = 'invitation';
    case InviteLink = 'invite_link';
    case NewMember = 'new_member';
    case Rule = 'rule';
    // Only in the group of a cohort (ADR 0108): the cohort gives it and ends it
    case Cohort = 'cohort';

    /**
     * The reasons that people of the community gave: "Remove from the group" ends these, and no other one
     *
     * @return list<self>
     */
    public static function givenByPeople(): array
    {
        return [self::Manual, self::Invitation, self::InviteLink, self::NewMember];
    }

    /**
     * @return list<string>
     */
    public static function toStringArray(): array
    {
        return array_column(self::cases(), 'value');
    }
}
