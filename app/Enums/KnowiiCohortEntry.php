<?php

namespace App\Enums;

/**
 * Who can enter a cohort (#2062, ADR 0108).
 *
 * WARNING: aligned with cohortEntrySchema (cohort.schema.ts)
 */
enum KnowiiCohortEntry: string
{
    // The people with a kept place. Nobody else knows of the cohort
    case Named = 'named';
    // Also each person who can start the program. Every member reads its name, its dates and its hosts
    case Door = 'door';
}
