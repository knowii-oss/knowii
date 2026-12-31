<?php

use App\Support\Films\FilmSettings;

/*
 * The film maker (#1939, SELF_HOSTING.md, "Recordings of live rooms"). It makes the film of a recorded session. An instance has it together
 * with the recorder (config/recorder.php), or has none of the two.
 */

return FilmSettings::read([
    'FILMS_URL' => env('FILMS_URL'),
    'FILMS_SECRET' => env('FILMS_SECRET'),
    'RECORDER_URL' => env('RECORDER_URL'),
]);
