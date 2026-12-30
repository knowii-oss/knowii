<?php

use App\Support\Files\PlaceSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

/*
 * The line `storage` of `app:health` (#1943, ADR 0100): the added places. It is a warning, so a place that is closed never stops a start or
 * an update
 */

/**
 * The settings of an operator, as config/filesystems.php reads them
 *
 * @param  array<string, string|bool|null>  $env
 */
function placesOfTheSettings(array $env): void
{
    $settings = PlaceSettings::read(static fn (string $name): string|bool|null => $env[$name] ?? null);
    config()->set('filesystems.added_places', $settings->places);
    config()->set('filesystems.place_problems', $settings->problems);
    config()->set('filesystems.places', [...config('filesystems.places'), ...$settings->kinds()]);
    config()->set('filesystems.disks', [...config('filesystems.disks'), ...$settings->disks(storage_path('framework/testing/places'))]);
}

/**
 * @return array{name: string, status: string, problem: ?string}|null
 */
function storageLine(): ?array
{
    Artisan::call('app:health', ['--json' => true]);

    return array_find(json_decode(Artisan::output(), true)['checks'], static fn (array $check): bool => $check['name'] === 'storage');
}

test('an instance with the places of today has no line', function () {
    expect(storageLine())->toBeNull();
    $this->artisan('app:health', ['--only' => 'storage'])->expectsOutputToContain('This instance has the places of today only')->assertSuccessful();
});

test('a wrong setting is a warning that names it, and it never stops an update', function () {
    placesOfTheSettings(['STORAGE_PLACES' => 'disk2,Disk3', 'STORAGE_DISK2_TYPE' => 'nfs']);

    expect(storageLine())->toMatchArray(['status' => 'warn'])
        ->and(storageLine()['problem'])->toContain('STORAGE_DISK2_TYPE is "nfs"')->toContain('STORAGE_PLACES has the name "Disk3"');

    // Only the checks that this computer can pass, with the line of the places: the exit code of a full run looks at them alone
    Artisan::call('app:health', ['--json' => true]);
    $checks = collect(json_decode(Artisan::output(), true)['checks'])->keyBy('name');
    expect($checks['storage']['status'])->toBe('warn')->and($checks->where('status', 'fail')->keys()->all())->not->toContain('storage');
    // Asked by its name, it fails as the others
    $this->artisan('app:health', ['--only' => 'storage'])->expectsOutputToContain('FAIL storage: ')->assertFailed();
});

test('a place that nobody checked is closed, and the line says the command', function () {
    placesOfTheSettings(['STORAGE_PLACES' => 'disk2', 'STORAGE_DISK2_TYPE' => 'local']);

    File::ensureDirectoryExists(storage_path('framework/testing/places/disk2'));

    expect(storageLine()['problem'])->toContain('php artisan storage:check disk2');
});
