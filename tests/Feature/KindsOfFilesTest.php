<?php

use App\Enums\KnowiiFileKind;

/*
 * Each kind of file has its place and its form of a path (#1943, ADR 0100). Images and private files never share a place.
 */

const FILE_COMMUNITY = 'acorngarden0000000000001';

test('each kind of file is at one place of today, and each place is a disk of this server', function () {
    $places = config('filesystems.places');

    expect($places)->toBe(['public' => ['images', 'pictures'], 'local' => ['course_files'], 'replays' => ['films']])
        ->and(array_merge(...array_values($places)))->toEqualCanonicalizing(array_column(KnowiiFileKind::cases(), 'value'));
    foreach (array_keys($places) as $place) {
        expect(config("filesystems.disks.{$place}.driver"))->toBe('local');
    }
});

test('no place holds files that ask for a right together with images or pictures', function () {
    foreach (config('filesystems.places') as $kinds) {
        expect(array_unique(array_map(static fn (string $kind): bool => KnowiiFileKind::from($kind)->isPrivate(), $kinds)))->toHaveCount(1);
    }
    expect(KnowiiFileKind::CourseFiles->isPrivate())->toBeTrue()->and(KnowiiFileKind::Films->isPrivate())->toBeTrue()
        ->and(KnowiiFileKind::Images->isPrivate())->toBeFalse()->and(KnowiiFileKind::Pictures->isPrivate())->toBeFalse()
        // The web server sends the files of this place by itself
        ->and(array_filter(config('filesystems.places.public'), static fn (string $kind): bool => KnowiiFileKind::from($kind)->isPrivate()))->toBe([]);
});

/**
 * A path of each form, for the community above
 *
 * @return array<string, array{KnowiiFileKind, string}>
 */
function goodPaths(): array
{
    $c = FILE_COMMUNITY;

    return [
        'an image' => [KnowiiFileKind::Images, "uploads/{$c}/2026/12/abc123.webp"],
        'a smaller image' => [KnowiiFileKind::Images, "uploads/{$c}/2026/12/abc123-1280.webp"],
        'an image of an article' => [KnowiiFileKind::Images, 'community-resources/article1/images/abc123.png'],
        'a file of a course' => [KnowiiFileKind::CourseFiles, "course-materials/{$c}/material1/cheat-sheet-2.pdf"],
        'a film' => [KnowiiFileKind::Films, "films/{$c}/AbC123xyz.mp4"],
        'a picture of an account' => [KnowiiFileKind::Pictures, 'avatars/person1/abc123.webp'],
        'a cover' => [KnowiiFileKind::Pictures, 'resources/page1/cover-abc123.webp'],
        'an icon' => [KnowiiFileKind::Pictures, 'resources/page1/favicon-abc123.webp'],
    ];
}

test('a kind takes the paths of its own files, and never the ones of another kind', function () {
    foreach (goodPaths() as [$kind, $path]) {
        foreach (KnowiiFileKind::cases() as $other) {
            expect($other->takes($path, FILE_COMMUNITY))->toBe($other === $kind, "{$other->value} takes {$path}");
        }
    }
});

test('a new file is in the folder of its community, and its path has nothing strange', function (Closure $change) {
    foreach (goodPaths() as [$kind, $path]) {
        $changed = $change($path);
        if ($changed !== $path) {
            expect($kind->takes($changed, FILE_COMMUNITY))->toBeFalse($changed);
        }
    }
})->with([
    'the folder of another community' => [static fn (string $path): string => str_replace(FILE_COMMUNITY, 'willowgarden000000000002', $path)],
    'up and into another community' => [static fn (string $path): string => str_replace(FILE_COMMUNITY, FILE_COMMUNITY.'/../willowgarden000000000002', $path)],
    'up' => [static fn (string $path): string => '../'.$path],
    'up, encoded' => [static fn (string $path): string => '%2e%2e/'.$path],
    'the root of the server' => [static fn (string $path): string => '/'.$path],
    'two slashes' => [static fn (string $path): string => str_replace('/', '//', $path)],
    'a backslash' => [static fn (string $path): string => str_replace('/', '\\', $path)],
    'a zero byte' => [static fn (string $path): string => $path."\0"],
    'a new line' => [static fn (string $path): string => $path."\n"],
    'one more folder' => [static fn (string $path): string => dirname($path).'/more/'.basename($path)],
    'a folder less' => [static fn (string $path): string => dirname($path, 2).'/'.basename($path)],
    'a hidden file' => [static fn (string $path): string => dirname($path).'/.'.basename($path)],
    'two extensions' => [static fn (string $path): string => $path.'.php'],
    'no extension' => [static fn (string $path): string => (string) strstr($path, '.', true)],
    'nothing' => [static fn (string $path): string => ''],
]);

test('without a community, only a picture has a path', function (?string $community) {
    foreach (goodPaths() as [$kind, $path]) {
        expect($kind->takes(str_replace(FILE_COMMUNITY, '', $path), $community))->toBe($kind === KnowiiFileKind::Pictures);
    }
})->with([null, '']);

test('the identifier of a community is a name and never a pattern', function () {
    expect(KnowiiFileKind::Films->takes('films/anything/a.mp4', '.*'))->toBeFalse();
});
