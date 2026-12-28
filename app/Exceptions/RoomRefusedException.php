<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * No place in a live room now: it is not open, or it is full (#1931). It goes to no log: the line of an error names the account of
 * the request, and who comes to a room is written nowhere (design, section 15, rule 16)
 */
final class RoomRefusedException extends BusinessException implements ShouldntReport {}
