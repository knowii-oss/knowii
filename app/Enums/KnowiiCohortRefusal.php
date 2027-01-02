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
    case Closed = 'cohort_closed';
    case EntryOver = 'cohort_entry_over';
    case Full = 'cohort_full';
    case Named = 'cohort_named';
    case TakenOut = 'taken_out';
    case ProgramDoor = 'program_door';
    case IsHost = 'is_host';
    case NoticeChanged = 'notice_changed';
    case Spaces = 'cohort_spaces';
    case NotInCohort = 'not_in_cohort';

    public function words(): string
    {
        return match ($this) {
            self::Group => 'This access group belongs to a cohort. Only the cohort changes it.',
            self::Ended => 'The last day of this cohort is over.',
            self::Draft => 'This cohort is a draft, so nobody can enter it yet.',
            self::NoHost => 'This cohort has no host. Name one first.',
            self::Changed => 'Another person changed this cohort in the meantime. Nothing was saved.',
            self::ProgramNotPublished => 'The program has to be published first.',
            self::ProgramHasCohorts => 'This program has cohorts, so it cannot be deleted or go back to a draft. You can archive it.',
            self::Closed => 'This cohort is closed, so nobody new can enter it.',
            self::EntryOver => 'The last day to enter this cohort is over.',
            self::Full => 'All places are taken.',
            self::Named => 'Only a person for whom a host keeps a place can enter this cohort.',
            self::TakenOut => 'A host took you out of this cohort. You can enter it again when a host keeps a place for you.',
            self::ProgramDoor => 'You cannot start the program of this cohort, so you cannot enter it by yourself. A host can keep a place for you.',
            self::IsHost => 'A host of this cohort takes no place in it.',
            self::NoticeChanged => 'The hosts, the days or the text about who sees what you do changed since you opened this page. Read it again, then say yes.',
            self::Spaces => 'This cohort opens a space that you cannot open, so you cannot let people in. Ask the owner or an admin of the community to do it.',
            self::NotInCohort => 'This person is not in the cohort now, so you took nobody out.',
        };
    }

    /**
     * @param  ?string  $words  Other words, when the act is not the one of the person themself
     */
    public function exception(?string $words = null): ConflictException
    {
        return new ConflictException($words ?? $this->words(), metadata: ['reason' => $this->value]);
    }
}
