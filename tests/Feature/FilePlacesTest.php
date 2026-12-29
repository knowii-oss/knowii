<?php

use App\Actions\Users\ExportUser;
use App\Contracts\Communities\DeletesCommunities;
use App\Contracts\Resources\DeletesCommunityResources;
use App\Contracts\Spaces\DeletesSpaces;
use App\Contracts\Uploads\ComparesStorage;
use App\Contracts\Users\UpdatesAvatars;
use App\Enums\KnowiiSpaceType;
use App\Models\CommunityResource;
use App\Models\Resource;
use App\Models\User;
use App\Support\CommunityResourceFiles;
use App\Support\Files\FilePlaces;
use App\Support\ResourceImages;
use App\Support\StorageUse;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Jetstream\Contracts\DeletesUsers;
use Tests\StorageFiles;

/*
 * The row of an image names its disk (#1945): the setting is for the new images only. In these tests, the images of before are on
 * the disk `archive`, and the new ones go to the disk `public`. Each disk has its own address, so a test sees which one answers
 */

beforeEach(function () {
    Storage::fake('public', ['url' => 'https://public.example.com']);
    Storage::fake('archive', ['url' => 'https://archive.example.com']);
    Storage::fake('local');
    Storage::fake('replays');
    $this->c = communityWithMembers();
    $this->library = StorageFiles::space($this->c['community'], KnowiiSpaceType::Resources);
});

/**
 * What happens while the setting names the other disk
 *
 * @template TResult
 *
 * @param  Closure(): TResult  $act
 * @return TResult
 */
function placesBefore(Closure $act): mixed
{
    config()->set('filesystems.uploads_disk', 'archive');
    try {
        return $act();
    } finally {
        config()->set('filesystems.uploads_disk', 'public');
    }
}

function placesAvatar(User $user): User
{
    return app(UpdatesAvatars::class)->update($user, ['file' => UploadedFile::fake()->image('me.png', 300, 300)]);
}

/**
 * A captured article with two images, and with the cover and the icon of its page
 */
function placesArticle(): CommunityResource
{
    $article = StorageFiles::article(test()->library);
    ResourceImages::store($article->resource, StorageFiles::png(), StorageFiles::png());

    return $article->refresh();
}

/**
 * @return array{public: int, archive: int} How many files each disk holds
 */
function placesCount(): array
{
    return ['public' => count(Storage::disk('public')->allFiles()), 'archive' => count(Storage::disk('archive')->allFiles())];
}

test('a new image goes to the disk of the setting, and to the public one without a setting', function (?string $setting, string $disk) {
    config()->set('filesystems.uploads_disk', $setting);

    expect(FilePlaces::diskOfNewImages())->toBe($disk);
})->with([
    'a disk' => ['archive', 'archive'],
    'an empty setting' => ['', 'public'],
    'no setting' => [null, 'public'],
]);

test('the files of a row are on the disks that it names, and on the one of new images', function () {
    expect(FilePlaces::disksOf('archive', null))->toBe(['archive', 'public'])
        ->and(FilePlaces::disksOf('public', 'public'))->toBe(['public'])
        ->and(FilePlaces::disksOf())->toBe(['public']);
});

test('each image is read from the disk of its row', function () {
    $user = placesBefore(fn () => placesAvatar($this->c['member']));
    $article = placesBefore(placesArticle(...));
    expect(placesCount())->toBe(['public' => 0, 'archive' => 5]);

    expect($user->fresh())->avatar_disk->toBe('archive')->avatar_url->toBe('https://archive.example.com/'.$user->avatar_path)
        ->and($article->captured_images_disk)->toBe('archive')
        ->and($article->capture->markdown)->toContain('](https://archive.example.com/community-resources/');

    $item = $this->actingAs($this->c['member'])->getJson('api/v1/communities/'.$this->c['community']->cuid.'/spaces/'.$this->library->cuid.'/resources')->assertOk()->json('data.0.resource');
    expect($item['cover_image_thumbnail_url'])->toBe('https://archive.example.com/'.$article->resource->cover_image_path)
        ->and($item['favicon_url'])->toBe('https://archive.example.com/'.$article->resource->favicon_path);
});

test('the disk of an avatar stays on the server', function () {
    expect(placesAvatar($this->c['member'])->fresh()->toArray())->not->toHaveKeys(['avatar_path', 'avatar_disk']);
});

test('the export of an account holds the avatar from the disk of its row', function () {
    $user = placesBefore(fn () => placesAvatar($this->c['member']));
    $bytes = Storage::disk('archive')->get((string) $user->avatar_path);

    $path = app(ExportUser::class)->export($user->fresh());

    $zip = new ZipArchive;
    $zip->open($path);
    expect($zip->getFromName('files/avatar.webp'))->toBe($bytes);
});

test('a new avatar takes the place of the one on the other disk', function () {
    placesBefore(fn () => placesAvatar($this->c['member']));

    $user = placesAvatar($this->c['member'])->fresh();

    expect($user->avatar_disk)->toBe('public')
        ->and(Storage::disk('public')->allFiles())->toBe([$user->avatar_path])
        ->and(Storage::disk('archive')->allFiles())->toBe([]);
});

test('a removed avatar goes from its own disk, and the row names none', function () {
    placesBefore(fn () => placesAvatar($this->c['member']));

    app(UpdatesAvatars::class)->delete($this->c['member']);

    expect($this->c['member']->fresh())->avatar_path->toBeNull()->avatar_disk->toBeNull()
        ->and(placesCount())->toBe(['public' => 0, 'archive' => 0]);
});

test('an avatar has its disk also when the account changed after it was read', function () {
    $user = placesAvatar($this->c['member']);
    $read = User::query()->findOrFail($user->id);
    app(UpdatesAvatars::class)->delete($user);

    placesAvatar($read);

    expect($user->fresh())->avatar_disk->toBe('public')->avatar_path->toBe($read->avatar_path)
        ->and(Storage::disk('public')->allFiles())->toBe([$read->avatar_path]);
});

test('the avatar of a deleted account goes from its own disk', function () {
    $user = placesBefore(fn () => placesAvatar(User::factory()->withUserProfile()->create()));

    app(DeletesUsers::class)->delete($user->fresh());

    expect(placesCount())->toBe(['public' => 0, 'archive' => 0]);
});

test('the images of an article go to the disk of new images when it is captured again', function () {
    $article = placesBefore(fn () => StorageFiles::article($this->library, 3));

    $text = StorageFiles::capture($article, 2);

    expect($article->fresh()->captured_images_disk)->toBe('public')
        ->and(placesCount())->toBe(['public' => 2, 'archive' => 0])
        ->and($text)->toContain('](https://public.example.com/')->not->toContain('archive')
        ->and(StorageUse::of($this->c['community']))->toBe(StorageFiles::bytesOnDisk());
});

test('an article of a community over its limit keeps the room of its images when they change the disk', function () {
    $article = placesBefore(fn () => StorageFiles::article($this->library, 2));
    // The community is over its limit: only the room of its own images is there for the new ones
    config()->set('communities.storage_bytes', intdiv(StorageUse::of($this->c['community']), 2));

    expect(substr_count(StorageFiles::capture($article, 3), '!['))->toBe(2);
});

test('a new cover takes the place of the one on the other disk, and the icon stays where it is', function () {
    $resource = placesBefore(placesArticle(...))->resource;
    $icon = $resource->favicon_path;
    $old = $resource->cover_image_path;

    ResourceImages::store($resource, StorageFiles::png(), null);

    expect($resource->fresh())->cover_image_disk->toBe('public')->favicon_disk->toBe('archive')->favicon_path->toBe($icon)
        ->and(Storage::disk('public')->allFiles())->toBe([$resource->cover_image_path])
        ->and(Storage::disk('archive')->allFiles())->toContain($icon)->not->toContain($old);
});

test('a cover has its disk also when the row changed after it was read', function () {
    $resource = placesArticle()->resource;
    DB::table('resources')->where('id', $resource->id)->update(['cover_image_disk' => 'archive']);

    ResourceImages::store($resource, StorageFiles::png(), null);

    expect($resource->fresh()->cover_image_disk)->toBe('public');
});

test('a deletion takes the images from the disks of their rows', function (Closure $delete) {
    $article = placesBefore(placesArticle(...));
    // The cover is on one disk, the icon on the other one
    ResourceImages::store($article->resource, StorageFiles::png(), null);
    expect(placesCount())->toBe(['public' => 1, 'archive' => 3]);

    $delete($this->c, $article);

    expect(placesCount())->toBe(['public' => 0, 'archive' => 0])
        ->and(Resource::query()->whereKey($article->resource_id)->exists())->toBeFalse();
})->with([
    'the resource' => [fn (array $c, CommunityResource $article) => app(DeletesCommunityResources::class)->delete($c['owner'], $article)],
    'the space' => [fn (array $c, CommunityResource $article) => app(DeletesSpaces::class)->delete($c['owner'], $article->space)],
    'the community' => [fn (array $c) => app(DeletesCommunities::class)->delete($c['owner'], $c['community'])],
]);

test('a deleted model of a resource and a deleted capture take the images from the disk of the row', function (Closure $delete) {
    $article = placesBefore(fn () => StorageFiles::article($this->library))->fresh();

    $delete($article);

    expect(placesCount())->toBe(['public' => 0, 'archive' => 0]);
})->with([
    'the resource' => [fn (CommunityResource $article) => $article->delete()],
    'the capture' => [function (CommunityResource $article): void {
        $article->capture->delete();
        expect($article->fresh())->captured_images_disk->toBeNull()->captured_images_bytes->toBe(0);
    }],
]);

test('storage:compare asks each disk for the images of the articles that name it', function () {
    [$there, $here] = [placesBefore(fn () => StorageFiles::article($this->library)), StorageFiles::article($this->library)];
    CommunityResource::factory()->create(['space_id' => $this->library->id]);
    $this->travel(2)->days();
    $compare = static fn (): array => array_values(app(ComparesStorage::class)->compare());
    expect($compare())->toBe([0, 0, 0]);

    // The row names a disk that does not have the images: they are missing there, and nobody names them here
    DB::table('community_resources')->where('id', $here->id)->update(['captured_images_disk' => 'archive']);
    expect($compare())->toBe([1, 1, 0]);

    DB::table('community_resources')->where('id', $here->id)->update(['captured_images_disk' => 'public']);
    DB::table('community_resources')->where('id', $there->id)->update(['captured_images_bytes' => 1]);
    expect($compare())->toBe([0, 0, 1]);

    CommunityResourceFiles::deleteImages($there->cuid, 'archive');
    expect($compare())->toBe([1, 0, 0]);

    // A row that names no disk has no image: one on the disk of new images is a difference of its size
    CommunityResourceFiles::forgetImages($there->id);
    CommunityResourceFiles::forgetImages($here->id);
    expect($compare())->toBe([0, 0, 1]);
});

test('uploads:measure reads the images of an article on the disk of its row', function () {
    [$there, $here] = [placesBefore(fn () => StorageFiles::article($this->library, 1)), StorageFiles::article($this->library, 3)];
    $sizes = static fn (): array => [$there->fresh()->captured_images_bytes, $here->fresh()->captured_images_bytes];
    $before = $sizes();
    DB::table('community_resources')->update(['captured_images_bytes' => null]);

    $this->artisan('uploads:measure')->assertSuccessful();

    expect($sizes())->toBe($before)->and($before[0])->toBeGreaterThan(0)->toBeLessThan($before[1]);
});

test('the database refuses an image without a disk', function (string $table, array $values) {
    placesAvatar($this->c['member']);
    placesArticle();

    expect(fn () => DB::transaction(fn () => DB::table($table)->update($values)))->toThrow(QueryException::class, 'check constraint');
})->with([
    'an avatar' => ['users', ['avatar_path' => 'avatars/a.webp', 'avatar_disk' => null]],
    'a cover' => ['resources', ['cover_image_disk' => null]],
    'an icon' => ['resources', ['favicon_disk' => null]],
    'the images of an article' => ['community_resources', ['captured_images_disk' => null]],
    'images that are not measured' => ['community_resources', ['captured_images_disk' => null, 'captured_images_bytes' => null]],
]);

test('the migration gives the images of before the disk of the setting, and it can run again', function () {
    $migration = require database_path('migrations/2027_01_06_100000_name_the_disk_of_each_image.php');
    $user = placesAvatar($this->c['member']);
    $article = placesArticle();
    $without = CommunityResource::factory()->create(['space_id' => $this->library->id]);
    $unmeasured = CommunityResource::factory()->create(['space_id' => $this->library->id]);
    $updatedAt = [$user->fresh()->updated_at, $article->fresh()->updated_at];
    $checks = static fn (): array => DB::table('pg_constraint')->where('conname', 'like', '%\_disk\_check')->orderBy('conname')->pluck('convalidated', 'conname')->all();
    $before = $checks();

    $migration->down();
    expect($checks())->not->toHaveKey('users_avatar_disk_check');
    DB::table('community_resources')->where('id', $unmeasured->id)->update(['captured_images_bytes' => null]);

    placesBefore(fn () => $migration->up());
    $disks = static fn (): array => [
        DB::table('users')->where('id', $user->id)->value('avatar_disk'), DB::table('users')->where('id', test()->c['owner']->id)->value('avatar_disk'),
        DB::table('resources')->where('id', $article->resource_id)->value('cover_image_disk'), DB::table('resources')->where('id', $article->resource_id)->value('favicon_disk'),
        DB::table('resources')->where('id', $without->resource_id)->value('favicon_disk'),
        ...array_map(static fn (CommunityResource $row): ?string => DB::table('community_resources')->where('id', $row->id)->value('captured_images_disk'), [$article, $unmeasured, $without]),
    ];
    expect($disks())->toBe(['archive', null, 'archive', 'archive', null, 'archive', 'archive', null])
        ->and([$user->fresh()->updated_at, $article->fresh()->updated_at])->toEqual($updatedAt)
        ->and($checks())->toBe($before)
        ->and($before)->toMatchArray(['users_avatar_disk_check' => true, 'resources_cover_image_disk_check' => true, 'resources_favicon_disk_check' => true, 'community_resources_captured_images_disk_check' => true]);

    // A run that stopped before the validation goes on from there, and the disks that are named stay
    DB::statement('ALTER TABLE users DROP CONSTRAINT users_avatar_disk_check');
    DB::statement('ALTER TABLE users ADD CONSTRAINT users_avatar_disk_check CHECK (avatar_disk IS NOT NULL OR NOT (avatar_path IS NOT NULL)) NOT VALID');
    $migration->up();
    expect($checks())->toBe($before)->and($disks()[0])->toBe('archive');
});
