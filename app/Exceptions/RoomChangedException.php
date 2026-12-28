<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * The sign-in or the room changed while a place was asked for (#1931): the person asks again. It goes to no log, as
 * RoomRefusedException
 */
final class RoomChangedException extends ConflictException implements ShouldntReport {}
