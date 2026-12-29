<?php

namespace App\Enums;

/**
 * What the home of a community offers first to a person who can do it (#1575). WARNING: aligned with CommunityNextStep
 * in community.schema.ts (libs/common)
 */
enum KnowiiCommunityNextStep: string
{
    /** The community has no space yet, and the person manages the spaces */
    case FirstSpace = 'first_space';
    /** The person is alone in a shared community, and nobody can come in yet: no invitation waits, no invite link is open */
    case Invite = 'invite';
}
