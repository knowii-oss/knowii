<?php

use App\Support\Files\FilePlaces;

/*
 * Where the images of the members are stored (#1945)
 */

test('a new image goes to the disk of the setting, and to the public one without a setting', function (?string $setting, string $disk) {
    config()->set('filesystems.uploads_disk', $setting);

    expect(FilePlaces::diskOfNewImages())->toBe($disk);
})->with([
    'a disk' => ['archive', 'archive'],
    'an empty setting' => ['', 'public'],
    'no setting' => [null, 'public'],
]);
