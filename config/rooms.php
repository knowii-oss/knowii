<?php

use App\Support\Rooms\RoomsSettings;

/*
 * The media server of the live rooms (#1930, ADR 0092, SELF_HOSTING.md, "Live rooms"). All four are empty on an instance without
 * live rooms. A part of them, or a wrong value, stops here, so the start of the instance stops with a text that names the setting.
 */

return [
    ...RoomsSettings::read([
        'ROOMS_URL' => env('ROOMS_URL'),
        'ROOMS_API_URL' => env('ROOMS_API_URL'),
        'ROOMS_API_KEY' => env('ROOMS_API_KEY'),
        'ROOMS_API_SECRET' => env('ROOMS_API_SECRET'),
    ]),
    // The size of a room, its cameras (#1933), the longest session (#1931), and the booking of the rooms (#1932)
    ...RoomsSettings::limits([
        'ROOMS_MAX_PEOPLE' => env('ROOMS_MAX_PEOPLE'),
        'ROOMS_MAX_CAMERAS' => env('ROOMS_MAX_CAMERAS'),
        'ROOMS_MAX_MINUTES' => env('ROOMS_MAX_MINUTES'),
        'ROOMS_MAX_SESSIONS' => env('ROOMS_MAX_SESSIONS'),
        'ROOMS_MAX_BOOKED' => env('ROOMS_MAX_BOOKED'),
    ]),
];
