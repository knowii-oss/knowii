<?php

use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiLimit;
use App\Models\Community;
use App\Support\ByteSizes;
use App\Support\Features;
use App\Support\StorageLimits;
use App\Support\StorageMessages;
use Tests\TestCase;

/*
 * The two settings of the storage of a community (#1909, ADR 0089)
 */

uses(TestCase::class);

test('without a value there is no limit', function (?string $setting) {
    expect(StorageLimits::bytes('COMMUNITY_STORAGE_GB', $setting))->toBeNull();
})->with([null, '', '  ']);

test('a number of gigabytes gives bytes, also with a decimal point', function (string $setting, int $bytes) {
    expect(StorageLimits::bytes('COMMUNITY_STORAGE_GB', $setting))->toBe($bytes);
})->with([
    ['10', 10 * ByteSizes::GB],
    [' 0.5 ', 512 * ByteSizes::MB],
    ['1.25', 1280 * ByteSizes::MB],
    ['999999999', 999_999_999 * ByteSizes::GB],
]);

test('any other value stops the start, with a text that names the setting', function (string|bool $setting) {
    expect(static fn () => StorageLimits::bytes('PERSONAL_STORAGE_GB', $setting))->toThrow(InvalidArgumentException::class, 'PERSONAL_STORAGE_GB must be a number of gigabytes above 0');
})->with(['0', '0.000', '-1', '10 GB', '1,5', '1e3', 'none', '1234567890', true, false]);

test('the configuration file reads both settings', function () {
    $file = config_path('communities.php');
    $names = ['COMMUNITY_STORAGE_GB', 'PERSONAL_STORAGE_GB'];
    $before = array_map(static fn (string $name): array => [$_SERVER[$name] ?? null, $_ENV[$name] ?? null], $names);
    try {
        $_SERVER['COMMUNITY_STORAGE_GB'] = $_ENV['COMMUNITY_STORAGE_GB'] = '10';
        $_SERVER['PERSONAL_STORAGE_GB'] = $_ENV['PERSONAL_STORAGE_GB'] = '2';
        expect(require $file)->toMatchArray(['storage_bytes' => 10 * ByteSizes::GB, 'personal_storage_bytes' => 2 * ByteSizes::GB]);

        $_SERVER['PERSONAL_STORAGE_GB'] = $_ENV['PERSONAL_STORAGE_GB'] = '0';
        expect(static fn () => require $file)->toThrow(InvalidArgumentException::class, 'PERSONAL_STORAGE_GB');
    } finally {
        foreach ($names as $index => $name) {
            [$_SERVER[$name], $_ENV[$name]] = $before[$index];
        }
    }
});

test('a personal community has the limit of the accounts, and another one the limit of the communities', function () {
    config()->set(['communities.storage_bytes' => 100, 'communities.personal_storage_bytes' => null]);
    [$personal, $private] = [new Community(['visibility' => KnowiiCommunityVisibility::Personal]), new Community(['visibility' => KnowiiCommunityVisibility::Private])];

    expect(Features::limit($private, KnowiiLimit::Storage))->toBe(100)->and(Features::limit($personal, KnowiiLimit::Storage))->toBeNull();

    config()->set(['communities.storage_bytes' => null, 'communities.personal_storage_bytes' => 20]);
    expect(Features::limit($private, KnowiiLimit::Storage))->toBeNull()->and(Features::limit($personal, KnowiiLimit::Storage))->toBe(20);
});

test('the use and the limit name the unit once when it is the same', function () {
    expect(StorageMessages::useOfLimit((int) (8.1 * ByteSizes::GB), 10 * ByteSizes::GB))->toBe('8.1 of 10 GB')
        ->and(StorageMessages::useOfLimit(640 * ByteSizes::MB, ByteSizes::GB))->toBe('640 MB of 1 GB');
});
