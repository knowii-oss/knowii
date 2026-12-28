<?php

use App\Support\Rooms\RoomsSettings;

/*
 * The media server of the live rooms (#1930, ADR 0092, SELF_HOSTING.md, "Live rooms"). All four are empty on an instance without
 * live rooms. A part of them, or a wrong value, stops here, so the start of the instance stops with a text that names the setting.
 */

return RoomsSettings::read([
    'ROOMS_URL' => env('ROOMS_URL'),
    'ROOMS_API_URL' => env('ROOMS_API_URL'),
    'ROOMS_API_KEY' => env('ROOMS_API_KEY'),
    'ROOMS_API_SECRET' => env('ROOMS_API_SECRET'),
]);
