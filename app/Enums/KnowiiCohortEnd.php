<?php

namespace App\Enums;

/**
 * Why a person is not in a cohort any more (#2063, ADR 0108). Its hosts read it
 *
 * WARNING: aligned with cohortEndSchema (cohort.schema.ts)
 */
enum KnowiiCohortEnd: string
{
    case Left = 'left';
    /** The person cannot enter again by themself: a host keeps a place for them first */
    case TakenOut = 'taken_out';
}
