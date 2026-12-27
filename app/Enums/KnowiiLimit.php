<?php

namespace App\Enums;

/**
 * What a community can have a limit on (#1909, ADR 0087). One class says how much, as for the features
 */
enum KnowiiLimit: string
{
    case Storage = 'storage';
}
