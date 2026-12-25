<?php

namespace App\Enums;

/**
 * What a step of a program points at (#1861, ADR 0085): one kind for each column of a target. The kind of a step never
 * changes. The answers give the finer word (KnowiiProgramStepType).
 */
enum KnowiiProgramStepKind: string
{
    // A page of a page space, or a lesson: a page of a course
    case Page = 'page';
    // A web address
    case Link = 'link';
}
