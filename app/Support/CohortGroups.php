<?php

namespace App\Support;

use App\Enums\KnowiiCohortRefusal;
use App\Exceptions\ConflictException;
use App\Models\AccessGroup;
use App\Models\Community;

/**
 * The group of a cohort in the hands of somebody else than the cohort (#2062, ADR 0108). Every reader of groups leaves it out
 * (AccessGroup::ofPeople()), so no answer names it. Every writer that takes a group refuses it here, after the right of the person.
 */
final class CohortGroups
{
    /**
     * @throws ConflictException
     */
    public static function refuse(AccessGroup $group): void
    {
        if ($group->isOfCohort()) {
            throw KnowiiCohortRefusal::Group->exception();
        }
    }

    /**
     * For a list of groups in a request, when one of them is not a group that people manage: the words that are true
     *
     * @param  array<string>  $cuids
     *
     * @throws ConflictException
     */
    public static function refuseIn(Community $community, array $cuids): void
    {
        if (AccessGroup::query()->where('community_id', $community->id)->whereIn('cuid', $cuids)->whereNotNull('cohort_id')->exists()) {
            throw KnowiiCohortRefusal::Group->exception();
        }
    }
}
