<?php

use App\Support\Plans\PlansFile;
use App\Support\StorageLimits;

/*
 * The plans of the communities (#1910, ADR 0090, SELF_HOSTING.md, "Plans"): a JSON file of the instance. No file means no plans, and
 * then every community has everything that is on. A file with a mistake stops here, so the start of the instance stops with a text
 * that names each problem. Only App\Support\Plans\Plans reads this.
 */

$named = env('PLANS_FILE');

return PlansFile::settings(
    is_scalar($named) ? (string) $named : '',
    storage_path('app/instance/plans.json'),
    StorageLimits::bytes('COMMUNITY_STORAGE_GB', env('COMMUNITY_STORAGE_GB')),
);
