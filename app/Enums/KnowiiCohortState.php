<?php

namespace App\Enums;

/**
 * The stored state of a cohort (#2062, ADR 0108). Whether it runs or ended comes from its dates (KnowiiCohortPhase).
 *
 * WARNING: aligned with cohortStateSchema (cohort.schema.ts)
 */
enum KnowiiCohortState: string
{
    // Only its hosts and the people who write the programs know of it
    case Draft = 'draft';
    // People can enter
    case Open = 'open';
    // Nobody new
    case Closed = 'closed';
}
