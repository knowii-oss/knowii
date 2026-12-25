<?php

namespace App\Enums;

/**
 * The state of a program (#1861, ADR 0085). WARNING: aligned with programStateSchema (program.schema.ts)
 */
enum KnowiiProgramState: string
{
    // For the people who write the programs only
    case Draft = 'draft';
    case Published = 'published';
    // Not kept up to date any more: it leaves the list of the members, and its page still answers
    case Archived = 'archived';
}
