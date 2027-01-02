<?php

use App\Constants;

/*
 * The limits of the programs (#1861, ADR 0085) are written twice: in App\Constants for the server and in constants.ts for
 * the client. The two must hold the same numbers.
 */

test('the client and the server hold the same limits of the programs', function () {
    $source = (string) file_get_contents(dirname(__DIR__, 2).'/libs/common/src/lib/constants.ts');
    // The cohorts are a part of them (#2062), without the days after the last one: only the server uses these, in the text of the notice (#2063)
    $names = array_values(array_filter(array_keys((new ReflectionClass(Constants::class))->getConstants()), static fn (string $name): bool => $name !== 'COHORT_DAYS_AFTER_THE_END' && preg_match('/(^|_)(PROGRAMS?|COHORT)(_|$)/', $name) === 1));
    expect($names)->toHaveCount(29);

    foreach ($names as $name) {
        expect(preg_match('/^export const '.$name.' = (\d+);$/m', $source, $match))->toBe(1, $name)
            ->and((int) $match[1])->toBe(constant(Constants::class.'::'.$name), $name);
    }
});
