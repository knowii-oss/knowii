<?php

/*
 * Course spaces: the supplementary materials of courses and lessons (#1336, ADR 0037).
 */
return [
    // Maximum size of a material file, in megabytes. The upload limits of PHP and of the web server must allow it.
    'materials_max_megabytes' => (int) env('COURSE_MATERIALS_MAX_MB', 50),
];
