<?php

use Illuminate\Support\Facades\Artisan;
use Tests\OtherDisk;

/*
 * The line `storage` of `app:health` (#1943, ADR 0100): the added places. It is a warning, so a place that is closed never stops a start or
 * an update
 */

/**
 * @return array{name: string, status: string, problem: ?string}|null
 */
function storageLine(): ?array
{
    Artisan::call('app:health', ['--json' => true]);

    return array_find(json_decode(Artisan::output(), true)['checks'], static fn (array $check): bool => $check['name'] === 'storage');
}

afterEach(fn () => OtherDisk::clean());

test('an instance with the places of today has no line', function () {
    expect(storageLine())->toBeNull();
    $this->artisan('app:health', ['--only' => 'storage'])->expectsOutputToContain('This instance has the places of today only')->assertSuccessful();
});

test('a wrong setting is a warning that names it, and it never stops an update', function () {
    OtherDisk::settings(['STORAGE_PLACES' => 'disk2,Disk3', 'STORAGE_DISK2_TYPE' => 'nfs']);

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
    OtherDisk::settings();

    expect(storageLine()['problem'])->toContain('php artisan storage:check disk2');
});
