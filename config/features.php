<?php

use App\Support\Features;

/*
 * The features that this instance switches off (#1908, ADR 0087, SELF_HOSTING.md, "Features"). Only App\Support\Features reads
 * this file. A wrong name stops here, so the start of the instance stops with it: the image caches the configuration first.
 */

$off = env('FEATURES_OFF');

return [
    'off' => Features::namesOff(is_scalar($off) ? (string) $off : ''),
];
