<?php

namespace App\Enums;

/**
 * Where a cohort is today, in its own time zone (#2062, ADR 0108). No row holds it and no job writes it: Cohort::phase().
 *
 * WARNING: aligned with cohortPhaseSchema (cohort.schema.ts)
 */
enum KnowiiCohortPhase: string
{
    case Coming = 'coming';
    case Running = 'running';
    // The last day is over
    case Ended = 'ended';
}
