<?php

namespace App\Enums;

use App\Exceptions\ConflictException;

/**
 * Why the state of a cohort refuses an act (#2062, ADR 0108), with the words for the person: a 409 with the value in
 * `metadata.reason`.
 *
 * WARNING: aligned with COHORT_REFUSALS (cohort.schema.ts)
 */
enum KnowiiCohortRefusal: string
{
    case Group = 'cohort_group';
    case Ended = 'cohort_ended';
    case Draft = 'cohort_draft';
    case NoHost = 'cohort_no_host';
    case Changed = 'cohort_changed';
    case ProgramNotPublished = 'program_not_published';
    case ProgramHasCohorts = 'program_has_cohorts';

    public function words(): string
    {
        return match ($this) {
            self::Group => 'This access group belongs to a cohort. Only the cohort changes it.',
            self::Ended => 'The last day of this cohort is over. Choose a later last day first.',
            self::Draft => 'This cohort is a draft, so nobody can enter it yet.',
            self::NoHost => 'This cohort has no host. Name one first.',
            self::Changed => 'Another person changed this cohort in the meantime. Nothing was saved.',
            self::ProgramNotPublished => 'The program has to be published first.',
            self::ProgramHasCohorts => 'This program has cohorts, so it cannot be deleted or go back to a draft. You can archive it.',
        };
    }

    public function exception(): ConflictException
    {
        return new ConflictException($this->words(), metadata: ['reason' => $this->value]);
    }
}
