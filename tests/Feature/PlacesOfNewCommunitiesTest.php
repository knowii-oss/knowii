<?php

use App\Actions\Fortify\CreateNewUser;
use App\Contracts\Communities\CreatesCommunities;
use App\Enums\KnowiiCommunityVisibility;
use App\Models\Community;
use App\Models\User;
use App\Support\Files\StorageCheck;
use Illuminate\Support\Facades\DB;
use Tests\OtherDisk;

/*
 * Where the files of a new community go (#1943, ADR 0100): the settings STORAGE_COURSE_FILES and STORAGE_FILMS. A new community waits for no
 * disk, and a wrong setting gives the places of today
 */

afterEach(fn () => OtherDisk::clean());

function placesGivenTo(Community $community): array
{
    return array_values((array) DB::table('communities')->where('id', $community->id)->first(['images_place', 'course_files_place', 'films_place']));
}

/**
 * The communities that people make: a shared one, and the one that comes with an account
 *
 * @return list<list<string>>
 */
function placesOfNewOnes(): array
{
    $owner = User::factory()->withUserProfile()->create();
    $shared = app(CreatesCommunities::class)->create($owner, ['name' => 'Garden '.fake()->unique()->word(), 'description' => 'Plants', 'visibility' => 'private']);

    app(CreateNewUser::class)->createCommunity($owner);

    return [placesGivenTo($shared), placesGivenTo(Community::query()->where('owner_id', $owner->id)->where('visibility', KnowiiCommunityVisibility::Personal)->sole())];
}

test('without the settings a new community has the places of today, and nobody asks for more', function () {
    $community = Community::factory()->make(['owner_id' => User::factory()->create()->id]);
    DB::enableQueryLog();
    $community->save();

    expect(placesGivenTo($community))->toBe(['public', 'local', 'replays'])
        ->and(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => str_contains($query, 'storage_places')))->toBe([]);
});

test('a new community gets the places of the settings, also while their disk is away', function () {
    $before = Community::factory()->create();
    OtherDisk::open();
    config()->set('filesystems.places_of_new_communities', ['course_files' => 'disk2', 'films' => 'disk2', 'images' => null]);
    expect(placesOfNewOnes())->toBe([['public', 'disk2', 'disk2'], ['public', 'disk2', 'disk2']]);

    config()->set('filesystems.places_of_new_communities', ['course_files' => null, 'films' => 'disk2']);
    OtherDisk::goAway();
    expect(placesOfNewOnes())->toBe([['public', 'local', 'disk2'], ['public', 'local', 'disk2']])
        // A setting changes no community that exists
        ->and(placesGivenTo($before))->toBe(['public', 'local', 'replays']);
});

test('a place that the caller names stays', function () {
    OtherDisk::open();
    config()->set('filesystems.places_of_new_communities', ['course_files' => 'disk2', 'films' => 'disk2']);

    expect(placesGivenTo(Community::factory()->create(['films_place' => 'replays'])))->toBe(['public', 'disk2', 'replays']);
});

test('a setting that cannot be gives the places of today, and the health check names it', function (array $settings, Closure $make, string $words) {
    OtherDisk::open();
    config()->set('filesystems.places_of_new_communities', $settings);
    $make();

    expect(placesOfNewOnes())->each->toBe(['public', 'local', 'replays'])->and((string) StorageCheck::problem())->toContain($words)->toContain('The files of new communities stay on the disk of the server.');
})->with([
    'an unknown name' => [['films' => 'disk9'], fn () => null, 'STORAGE_FILMS is "disk9", and STORAGE_PLACES does not have this name'],
    'a word that is no name' => [['films' => true], fn () => null, 'STORAGE_FILMS is "true", and STORAGE_PLACES does not have this name'],
    'a place that nobody checked' => [['course_files' => 'disk2'], fn () => DB::table('storage_places')->delete(), 'STORAGE_COURSE_FILES is "disk2", and nobody checked this place: php artisan storage:check disk2'],
    'a place of another kind of today' => [['course_files' => 'public'], fn () => null, 'STORAGE_COURSE_FILES is "public", and this place holds other files'],
    'a place with a wrong setting' => [['films' => 'disk2'], fn () => OtherDisk::settings(['STORAGE_DISK2_TYPE' => 'nfs']), 'and the settings of this place are wrong'],
    'a place that holds images since its first check' => [['films' => 'disk2'], fn () => DB::table('storage_places')->update(['holds' => 'images']), 'and this place holds other files since its first check'],
    'images' => [['images' => 'disk2'], fn () => null, 'STORAGE_IMAGES is "disk2", and this version keeps images in storage/app/public'],
]);

test('a setting for a place that the instance does not have shows in the health check, also without STORAGE_PLACES', function () {
    config()->set('filesystems.places_of_new_communities', ['films' => 'disk2']);

    expect(StorageCheck::applies())->toBeTrue()->and(StorageCheck::problem())->toContain('STORAGE_FILMS is "disk2"');
});
