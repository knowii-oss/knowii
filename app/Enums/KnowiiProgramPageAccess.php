<?php

namespace App\Enums;

/**
 * What a member in no access group gets of what a step points at (#1881, ADR 0086, design free-preview.md, 10).
 * WARNING: aligned with programPageAccessSchema (program.schema.ts)
 */
enum KnowiiProgramPageAccess: string
{
    // Its space opens it, as for every member
    case Members = 'members';
    // Only its free preview opens it
    case Free = 'free';
    // It is closed, and they see the name of its space with a lock
    case Locked = 'locked';
    // It is closed, and nothing says where it is
    case Hidden = 'hidden';
}
