<?php

use App\Support\Rooms\RecorderSettings;

/*
 * The recorder of the live rooms (#1938, ADR 0094, SELF_HOSTING.md, "Recordings of live rooms"). Without RECORDER_URL and MEDIA_SECRET
 * the instance has no recordings. One of them alone, or a wrong value, stops the start with a text that names the setting.
 */

return RecorderSettings::read([
    'RECORDER_URL' => env('RECORDER_URL'),
    'MEDIA_SECRET' => env('MEDIA_SECRET'),
    'MEDIA_MIN_FREE_GB' => env('MEDIA_MIN_FREE_GB'),
    'ROOMS_URL' => env('ROOMS_URL'),
]);
