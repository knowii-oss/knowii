<?php

use App\Support\ByteSizes;

/*
 * Sizes in words (#1909). WARNING: the same cases as in byte-sizes.spec.ts
 */

test('a size has one digit after the point below 100', function (int $bytes, string $words) {
    expect(ByteSizes::inWords($bytes))->toBe($words);
})->with([
    [0, '0 KB'],
    [1, '1 KB'],
    [655_360, '640 KB'],
    [50_541_363, '48.2 MB'],
    [125_829_120, '120 MB'],
    [3_221_225_472, '3.0 GB'],
    [161_061_273_600, '150 GB'],
]);

test('a limit of a whole number of gigabytes has no digit after the point', function (int $bytes, string $words) {
    expect(ByteSizes::limitInWords($bytes))->toBe($words);
})->with([
    [10_737_418_240, '10 GB'],
    [1_610_612_736, '1.5 GB'],
    [536_870_912, '512 MB'],
]);
