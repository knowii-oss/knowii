<?php

namespace App\Enums;

/**
 * What the film maker says about a film (#1939). The values are its words
 */
enum KnowiiFilmPhase: string
{
    case Making = 'making';
    case Done = 'done';
    case Failed = 'failed';
}
