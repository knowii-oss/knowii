<?php

use App\Support\Files\PlaceSettings;

/*
 * The settings of more places (#1943, ADR 0100): each wrong value closes its place, and none of them throws
 */

/**
 * @param  array<string, string|bool|null>  $env
 */
function placeSettings(array $env): PlaceSettings
{
    return PlaceSettings::read(static fn (string $name): string|bool|null => $env[$name] ?? null);
}

test('without a setting there is no place, no disk and no problem', function (string|bool|null $value) {
    $settings = placeSettings(['STORAGE_PLACES' => $value]);

    expect($settings->places)->toBe([])->and($settings->problems)->toBe([])->and($settings->disks('/places'))->toBe([])->and($settings->kinds())->toBe([]);
})->with([null, '', ' ', ',', ' , ,']);

test('another disk of the server holds files of courses and films', function (?string $holds) {
    $settings = placeSettings(['STORAGE_PLACES' => ' disk2 ,, vault9x,disk2', 'STORAGE_DISK2_TYPE' => 'local', 'STORAGE_DISK2_HOLDS' => $holds, 'STORAGE_VAULT9X_TYPE' => ' local ']);

    expect($settings->places)->toBe(['disk2' => ['holds' => 'private-files', 'problem' => null], 'vault9x' => ['holds' => 'private-files', 'problem' => null]])
        ->and($settings->problems)->toBe([])
        ->and($settings->kinds()['disk2'])->toBe(['course_files', 'films'])
        ->and($settings->disks('/places')['disk2'])->toBe(['driver' => 'local', 'root' => '/places/disk2', 'throw' => false, 'lazy_root_creation' => true, 'links' => 'skip']);
})->with([null, '', 'private-files']);

test('a name that can be no place is a problem and no place', function (string|bool $name, string $said) {
    $settings = placeSettings(['STORAGE_PLACES' => $name, 'STORAGE_PUBLIC_TYPE' => 'local']);

    expect($settings->places)->toBe([])->and($settings->disks('/places'))->toBe([])->and($settings->problems)->toHaveCount(1)
        ->and($settings->problems[0])->toContain($said);
})->with([
    'only digits' => ['2', 'STORAGE_PLACES has the name "2". A name has small letters and digits, one letter at least'],
    'a capital letter' => ['Disk2', 'has the name "Disk2"'],
    'a space' => ['disk 2', 'has the name "disk 2"'],
    'a path' => ['../disk2', 'has the name "../disk2"'],
    'a sign of a list' => ['media-work', 'has the name "media-work"'],
    'a new line' => ["disk2\nx", 'has the name "disk2\nx"'],
    'too long' => [str_repeat('a', 33), 'has the name "aaa'],
    'another alphabet' => ['disqué', 'has the name "disqué"'],
    'the place of the images' => ['public', 'the name "public", which the instance uses itself'],
    'the place of the courses' => ['local', 'the name "local", which'],
    'the place of the films' => ['replays', 'the name "replays", which'],
    'the disk of the framework' => ['s3', 'the name "s3", which'],
    'the word of a command' => ['server', 'the name "server", which'],
]);

test('names of digits never take the folder of another place', function () {
    $settings = placeSettings(['STORAGE_PLACES' => '1,0,a1', 'STORAGE_1_TYPE' => 'local', 'STORAGE_0_TYPE' => 'local', 'STORAGE_A1_TYPE' => 'local']);

    expect(array_keys($settings->places))->toBe(['a1'])->and($settings->problems)->toHaveCount(2)
        ->and(array_map(static fn (array $disk): string => basename($disk['root']), $settings->disks('/places')))->toBe(['a1' => 'a1']);
});

test('a wrong value closes its own place, and says its setting', function (array $env, string $said) {
    $settings = placeSettings(['STORAGE_PLACES' => 'disk2,good', 'STORAGE_GOOD_TYPE' => 'local', 'STORAGE_DISK2_TYPE' => 'local', ...$env]);

    expect($settings->places['disk2']['problem'])->toStartWith($said)
        ->and(array_keys($settings->disks('/places')))->toBe(['good'])
        ->and(array_keys($settings->kinds()))->toBe(['disk2', 'good'])
        ->and($settings->places['good']['problem'])->toBeNull();
})->with([
    'no type' => [['STORAGE_DISK2_TYPE' => null], 'STORAGE_DISK2_TYPE is empty.'],
    'a type that is a word' => [['STORAGE_DISK2_TYPE' => true], 'STORAGE_DISK2_TYPE is "true".'],
    'a type that does not exist' => [['STORAGE_DISK2_TYPE' => 'nfs'], 'STORAGE_DISK2_TYPE is "nfs". In this version it is "local"'],
    'a capital letter' => [['STORAGE_DISK2_TYPE' => 'Local'], 'STORAGE_DISK2_TYPE is "Local".'],
    'a storage service' => [['STORAGE_DISK2_TYPE' => 's3'], 'STORAGE_DISK2_TYPE is "s3". This version does not have a storage service yet'],
    'images' => [['STORAGE_DISK2_HOLDS' => 'images'], 'STORAGE_DISK2_HOLDS is "images". In this version, images stay in storage/app/public'],
    'another group' => [['STORAGE_DISK2_HOLDS' => 'films'], 'STORAGE_DISK2_HOLDS is "films". In this version it is "private-files"'],
    'a group that is a word' => [['STORAGE_DISK2_HOLDS' => false], 'STORAGE_DISK2_HOLDS is "false".'],
]);

test('no place holds both groups', function () {
    $kinds = placeSettings(['STORAGE_PLACES' => 'a,b', 'STORAGE_A_TYPE' => 'local', 'STORAGE_B_TYPE' => 'local', 'STORAGE_B_HOLDS' => 'images'])->kinds();

    expect($kinds)->toBe(['a' => ['course_files', 'films'], 'b' => ['images', 'pictures']]);
});
