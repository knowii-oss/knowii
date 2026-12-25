<?php

namespace App\Enums;

/**
 * The word for a step of a program that a person reads (#1861, ADR 0085, point 3). It comes from the kind of the step and
 * from the type of the space of its page. WARNING: aligned with programStepTypeSchema (program.schema.ts)
 */
enum KnowiiProgramStepType: string
{
    case Lesson = 'lesson';
    case Page = 'page';
    case Link = 'link';
}
