<?php

use App\Actions\Communities\ExportCommunity;
use App\Actions\Users\ExportUser;
use App\Contracts\Communities\DeletesCommunities;
use App\Contracts\CourseMaterials\DeletesCourseMaterials;
use App\Contracts\Resources\DeletesCommunityResources;
use App\Contracts\Spaces\DeletesSpaces;
use App\Contracts\Uploads\ComparesStorage;
use App\Contracts\Users\DeletesAccounts;
use App\Contracts\Users\UpdatesAvatars;
use App\Enums\KnowiiCaptureStatus;
use App\Enums\KnowiiSpaceType;
use App\Exceptions\StorageUnavailableException;
use App\Jobs\CaptureCommunityResource;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\LooseFile;
use App\Models\Resource;
use App\Models\User;
use App\Models\UserIdentity;
use App\Support\ArticleImages;
use App\Support\CommunityResourceFiles;
use App\Support\CourseMaterials;
use App\Support\Files\FilePlaces;
use App\Support\Files\LooseFiles;
use App\Support\ResourceImages;
use App\Support\StorageUse;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Jetstream\Contracts\DeletesUsers;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\StorageFiles;

/*
 * The row of an image names its place (#1945): the place of new images is for the new ones only. In these tests, the images of before
 * are at the place `archive`, and the new ones go to `public`. The address of a file never names its place: StoredFilesTest. Where a
 * new file goes: PlacesOfACommunityTest
 */

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('archive');
    config()->set('filesystems.disks.archive', ['driver' => 'local', 'root' => Storage::disk('archive')->path('')]);
    config()->set('filesystems.places.archive', ['images', 'pictures']);
    Storage::fake('local');
    Storage::fake('replays');
    $this->c = communityWithMembers();
    $this->library = StorageFiles::space($this->c['community'], KnowiiSpaceType::Resources);
});

/**
 * What happened when the images went to the other place
 *
 * @template TResult
 *
 * @param  Closure(): TResult  $act
 * @return TResult
 */
function placesBefore(Closure $act): mixed
{
    return StorageFiles::elsewhere('archive', $act);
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

test('the files of a row are at the places that it names, and at the public one', function () {
    expect(FilePlaces::disksOf('archive', null))->toBe(['archive', 'public'])
        ->and(FilePlaces::disksOf('public', 'public'))->toBe(['public'])
        ->and(FilePlaces::disksOf())->toBe(['public']);
});

test('the row of a new image names its disk', function () {
    $user = placesBefore(fn () => placesAvatar($this->c['member']));
    $article = placesBefore(placesArticle(...));
    expect(placesCount())->toBe(['public' => 0, 'archive' => 5]);

    expect($user->fresh())->avatar_disk->toBe('archive')->and($article->captured_images_disk)->toBe('archive');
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

test('the avatar of an account that goes after a new sign-in goes from its own disk', function () {
    config()->set('services.oidc', [...(array) config('services.oidc'), 'enabled' => true, 'issuer' => 'https://id.example.com', 'client_id' => 'client', 'client_secret' => 'secret']);
    $user = placesBefore(fn () => placesAvatar(User::factory()->withUserProfile()->create()));
    $user->forceFill(['password' => null, 'deletion_signed_in_at' => now()])->save();
    UserIdentity::factory()->create(['user_id' => $user->id, 'issuer' => 'https://id.example.com']);

    app(DeletesAccounts::class)->deleteAfterSignIn($user->fresh());

    expect(User::query()->whereKey($user->id)->exists())->toBeFalse()
        ->and(placesCount())->toBe(['public' => 0, 'archive' => 0]);
});

test('the images of an article go to the disk of new images when it is captured again', function () {
    $article = placesBefore(fn () => StorageFiles::article($this->library, 3));

    $text = StorageFiles::capture($article, 2);

    expect($article->fresh()->captured_images_disk)->toBe('public')
        ->and(placesCount())->toBe(['public' => 2, 'archive' => 0])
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

    Storage::disk('archive')->deleteDirectory(CommunityResourceFiles::imagesFolder($there->cuid));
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

    config()->set('filesystems.settings_of_before.UPLOADS_DISK', 'archive');
    $migration->up();
    config()->set('filesystems.settings_of_before.UPLOADS_DISK', 'public');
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

test('the migration names the disk of an image that comes while it runs', function () {
    $migration = require database_path('migrations/2027_01_06_100000_name_the_disk_of_each_image.php');
    $user = placesAvatar($this->c['member']);
    $new = $this->c['admin']->id;
    $migration->down();
    $left = null;
    DB::beforeExecuting(static function (string $query) use ($new, &$left): void {
        if ($left === null && str_starts_with($query, 'ALTER TABLE users ADD CONSTRAINT')) {
            // The check holds for each write from here, so the images of before have their disk already
            $left = DB::table('users')->whereNotNull('avatar_path')->whereNull('avatar_disk')->count();
            DB::table('users')->where('id', $new)->update(['avatar_path' => 'avatars/new.webp']);
        }
    });

    $migration->up();

    expect($left)->toBe(0)->and(DB::table('users')->whereIn('id', [$user->id, $new])->pluck('avatar_disk')->all())->toBe(['public', 'public']);
});

/*
 * A disk that left the configuration: one image is missing, and nothing else stops
 */

function placesGone(string $table, int $id, string $column): void
{
    DB::table($table)->where('id', $id)->update([$column => 'gone']);
}

test('a new avatar stays when the disk of the one before is not in the configuration', function () {
    placesAvatar($this->c['member']);
    placesGone('users', $this->c['member']->id, 'avatar_disk');

    $user = placesAvatar($this->c['member'])->fresh();

    expect($user->avatar_disk)->toBe('public')->and(Storage::disk('public')->exists((string) $user->avatar_path))->toBeTrue();
});

test('an account goes with its connections when the disk of its avatar is not in the configuration', function () {
    $user = placesAvatar(User::factory()->withUserProfile()->create());
    placesGone('users', $user->id, 'avatar_disk');
    Log::spy();

    app(DeletesUsers::class)->delete($user->fresh());

    expect(placesCount())->toBe(['public' => 0, 'archive' => 0]);
    Log::shouldHaveReceived('info')->with('User deleted', ['user' => $user->cuid])->once();
});

test('the export of an account stops at a place that is not in the settings, and says what to do', function () {
    $user = $this->c['member'];
    placesAvatar($user);
    placesGone('users', $user->id, 'avatar_disk');

    $this->artisan('users:export', ['email' => $user->email])
        ->expectsOutputToContain('it needs files that are at the place "gone". The place "gone" is not in the settings. Write it in STORAGE_PLACES again')
        ->assertFailed();
});

test('the images of the other articles go when one row names a disk that is not in the configuration', function () {
    $gone = StorageFiles::article($this->library);
    placesArticle();
    placesBefore(placesArticle(...));
    placesGone('community_resources', $gone->id, 'captured_images_disk');

    app(DeletesSpaces::class)->delete($this->c['owner'], $this->library);

    expect(placesCount())->toBe(['public' => 0, 'archive' => 0]);
});

test('the files of a community go when one row of each kind names a disk that is not in the configuration', function () {
    $c = $this->c;
    $course = StorageFiles::space($c['community'], KnowiiSpaceType::Course);
    $events = StorageFiles::space($c['community'], KnowiiSpaceType::Events);
    foreach (['uploads', 'course_materials', 'replays'] as $table) {
        [StorageFiles::image($c['member'], $c['community']), StorageFiles::material($c['owner'], $course), StorageFiles::film(StorageFiles::event($c['community'], $events))];
        placesGone($table, (int) DB::table($table)->max('id'), 'disk');
    }
    $left = static fn (): array => [count(Storage::disk('public')->allFiles()), count(Storage::disk('local')->allFiles()), count(Storage::disk('replays')->allFiles())];
    expect($left())->toBe([9, 3, 3]);
    Log::spy();

    app(DeletesCommunities::class)->delete($c['owner'], $c['community']);

    // Its folders go at the places of today and at each place that a row names: the one that is gone has three lines that wait
    expect($left())->toBe([0, 0, 0])->and(LooseFile::query()->stillThere()->orderBy('path')->get(['place', 'path'])->map->only(['place', 'path'])->all())
        ->toBe(array_map(static fn (string $folder): array => ['place' => 'gone', 'path' => $folder.'/'.$c['community']->cuid.'/'], ['course-materials', 'films', 'uploads']));
    Log::shouldHaveReceived('error')->withArgs(static fn (string $message, array $context): bool => $message === 'A place of files is closed' && $context['place'] === 'gone')->once();
});

test('the export of a community stops at a place that is not in the settings, and says what to do', function (string $table) {
    StorageFiles::image($this->c['member'], $this->c['community']);
    $id = $table === 'uploads'
        ? StorageFiles::image($this->c['member'], $this->c['community'])->id
        : StorageFiles::material($this->c['owner'], StorageFiles::space($this->c['community'], KnowiiSpaceType::Course))->id;
    placesGone($table, $id, 'disk');

    $this->artisan('communities:export', ['slug' => $this->c['community']->slug])
        ->expectsOutputToContain('The export stopped, and there is no export file: it needs files that are at the place "gone". The place "gone" is not in the settings. Write it in STORAGE_PLACES again')
        ->assertFailed();

    // An archive without these files would say that they do not exist
    expect(Storage::disk('local')->allFiles(ExportCommunity::DIRECTORY))->toBe([]);
})->with(['uploads', 'course_materials']);

test('an export leaves out a file of today that nobody can read, and holds no empty file for it', function () {
    $image = StorageFiles::image($this->c['member'], $this->c['community']);
    $material = StorageFiles::material($this->c['owner'], StorageFiles::space($this->c['community'], KnowiiSpaceType::Course));
    foreach (['public' => $image->path, 'local' => $material->path] as $disk => $path) {
        chmod(Storage::disk($disk)->path((string) $path), 0);
    }

    foreach (['communities:export' => ['slug' => $this->c['community']->slug], 'users:export' => ['email' => $this->c['member']->email]] as $command => $arguments) {
        $this->artisan($command, $arguments)->assertSuccessful();
        $exports = Storage::disk('local')->files('exports');
        expect($exports)->toHaveCount(1);
        $zip = new ZipArchive;
        expect($zip->open(Storage::disk('local')->path($exports[0])))->toBeTrue();
        $names = array_map(static fn (int $at): string => (string) $zip->getNameIndex($at), range(0, $zip->numFiles - 1));
        $zip->close();
        expect(array_filter($names, static fn (string $name): bool => str_contains($name, (string) $image->cuid) || str_contains($name, (string) $material->cuid)))->toBe([]);
        Storage::disk('local')->delete($exports);
    }
})->skip(fn (): bool => posix_geteuid() === 0, 'The user root can read each file');

test('storage:compare does not compare a place that is not in the settings, and names it', function () {
    $c = $this->c;
    $rows = ['uploads' => StorageFiles::image($c['member'], $c['community'])->id, 'course_materials' => StorageFiles::material($c['owner'], StorageFiles::space($c['community'], KnowiiSpaceType::Course))->id, 'replays' => StorageFiles::film(StorageFiles::event($c['community']))->id];
    $article = StorageFiles::article($this->library);
    $this->travel(2)->days();
    expect(array_values(app(ComparesStorage::class)->compare()))->toBe([0, 0, 0]);

    foreach ($rows as $table => $id) {
        placesGone($table, $id, 'disk');
    }
    placesGone('community_resources', $article->id, 'captured_images_disk');

    // Each file is there without a row that names its disk. Nobody knows whether the place that the rows name has them
    expect(app(ComparesStorage::class)->compare())->toMatchArray(['missing_files' => 0, 'files_without_row' => 4, 'other_sizes' => 0])
        ->toHaveKey('not_compared.gone');
    $this->artisan('storage:compare')->expectsOutputToContain('Not compared: gone. The place "gone" is not in the settings.')->assertExitCode(1);
});

test('uploads:prune deletes the row of an image whose place is not in the settings, and its files have lines', function () {
    [$gone, $there] = [StorageFiles::image($this->c['member'], $this->c['community']), StorageFiles::image($this->c['member'], $this->c['community'])];
    placesGone('uploads', $gone->id, 'disk');
    $this->travel(30)->days();

    $this->artisan('uploads:prune')->expectsOutputToContain('Unused uploads deleted: 2')->assertSuccessful();

    expect($gone->fresh())->toBeNull()->and($there->fresh())->toBeNull()
        ->and(LooseFile::query()->stillThere()->orderBy('path')->get(['place', 'path'])->map->only(['place', 'path'])->all())
        ->toBe(collect([$gone->path, ...array_map($gone->sizePath(...), $gone->sizes ?? [])])->sort()->map(static fn (string $path): array => ['place' => 'gone', 'path' => $path])->values()->all());
});

test('nobody says that a course file does not exist when its place is not in the settings', function () {
    $material = StorageFiles::material($this->c['owner'], StorageFiles::space($this->c['community'], KnowiiSpaceType::Course));
    placesGone('course_materials', $material->id, 'disk');

    expect(fn () => CourseMaterials::download($material->fresh()))->toThrow(StorageUnavailableException::class);
});

test('the way back of the migration stops when a row names another disk than the setting', function (string $table, string $column) {
    $migration = require database_path('migrations/2027_01_06_100000_name_the_disk_of_each_image.php');
    placesAvatar($this->c['member']);
    placesArticle();
    DB::table($table)->whereNotNull($column)->update([$column => 'archive']);

    expect(fn () => $migration->down())->toThrow(RuntimeException::class, "Images of the table \"{$table}\" are on another disk than \"public\" (UPLOADS_DISK)")
        ->and(Schema::hasColumns('users', ['avatar_disk']))->toBeTrue()
        ->and(Schema::hasColumns('community_resources', ['captured_images_disk']))->toBeTrue();
})->with([['users', 'avatar_disk'], ['resources', 'cover_image_disk'], ['resources', 'favicon_disk'], ['community_resources', 'captured_images_disk']]);

/*
 * A capture that stops keeps the images of the text that is stored
 */

function placesPage(): string
{
    $paragraph = str_repeat('Smart notes help you think and write better every single day. ', 20);

    return "<!DOCTYPE html><html><head><title>Notes</title></head><body><article><h1>Notes</h1><p>{$paragraph}</p><p><img src=\"/one.png\" alt=\"One\"></p><p>{$paragraph}</p></article></body></html>";
}

function placesCapture(CommunityResource $article): void
{
    fakeCapturer(placesPage(), more: [new Response(404), new Response(200, ['Content-Type' => 'image/png'], StorageFiles::png())])->capture($article->fresh());
}

test('a capture that stops leaves the article of before with its images', function (string $statement) {
    $article = placesBefore(fn () => StorageFiles::article($this->library, 2));
    $article->update(['type_chosen' => true]);
    [$text, $bytes, $files] = [$article->fresh()->capture->markdown, $article->fresh()->captured_images_bytes, Storage::disk('archive')->allFiles()];
    $isOn = true;
    DB::beforeExecuting(static function (string $query) use ($statement, &$isOn): void {
        if ($isOn && str_starts_with($query, $statement)) {
            $isOn = false;
            throw new RuntimeException('The database stopped');
        }
    });

    expect(fn () => placesCapture($article))->toThrow(RuntimeException::class, 'The database stopped');

    expect($article->fresh())->captured_images_disk->toBe('archive')->captured_images_bytes->toBe($bytes)
        ->and($article->fresh()->capture->markdown)->toBe($text)
        ->and(Storage::disk('archive')->allFiles())->toBe($files)
        ->and(Storage::disk('public')->allFiles('community-resources'))->toBe([]);

    // The next one takes their place
    placesCapture($article);
    expect($article->fresh()->captured_images_disk)->toBe('public')
        ->and(Storage::disk('archive')->allFiles())->toBe([])
        ->and(Storage::disk('public')->allFiles('community-resources'))->toHaveCount(1)
        ->and(StorageUse::of($this->c['community']))->toBe(StorageFiles::bytesOnDisk());
})->with([
    'at the row of its image' => ['UPDATE community_resources SET captured_images_bytes = greatest'],
    'at its text' => ['update "resource_captures"'],
]);

test('the images of before are there until the new text is stored', function () {
    $article = StorageFiles::article($this->library, 2);
    $article->update(['type_chosen' => true]);
    $files = Storage::disk('public')->allFiles();
    $seen = null;
    DB::beforeExecuting(static function (string $query) use (&$seen): void {
        if (str_starts_with($query, 'update "resource_captures"')) {
            $seen = [Storage::disk('public')->allFiles(), StorageUse::of(test()->c['community'])];
        }
    });

    placesCapture($article);

    // The room of the ones of before is free for the new ones during the capture, and after it the sum is what the disk holds
    $left = Storage::disk('public')->allFiles('community-resources');
    expect($seen[0])->toContain(...$files)->and($left)->toHaveCount(1)
        ->and($seen[1])->toBe(Storage::disk('public')->size($left[0]))->toBe(StorageUse::of($this->c['community']));
});

test('no cover stays without a row when the icon cannot be written', function () {
    $resource = Resource::factory()->create();
    $real = Storage::disk('public');
    Storage::set('public', new class($real->getDriver(), $real->getAdapter(), $real->getConfig()) extends FilesystemAdapter
    {
        public function put($path, $contents, $options = [])
        {
            throw_if(str_contains($path, 'favicon'), new RuntimeException('The disk stopped'));

            return parent::put($path, $contents, $options);
        }
    });

    expect(fn () => ResourceImages::store($resource, StorageFiles::png(), StorageFiles::png()))->toThrow(RuntimeException::class, 'The disk stopped')
        ->and($real->allFiles())->toBe([]);
});

/**
 * A capture that was killed after its images and before its text
 */
function placesKilled(CommunityResource $article): void
{
    ArticleImages::store($article, '![One](https://cdn.example.com/1.png)', static fn (): string => StorageFiles::png());
}

test('a second capture of an article stops before its first write while another one runs', function () {
    withoutTestTransaction(function (): void {
        $article = StorageFiles::article(StorageFiles::space(Community::factory()->create(), KnowiiSpaceType::Resources), 2);
        $article->update(['type_chosen' => true]);
        $default = (string) config('database.default');
        config()->set('database.connections.places_second', config('database.connections.'.$default));
        $first = null;

        try {
            // The second one starts when the first one has written its images and not yet its text
            DB::connection($default)->beforeExecuting(static function (string $query) use ($article, $default, &$first): void {
                if ($first === null && str_starts_with($query, 'update "resource_captures"')) {
                    $first = Storage::disk('public')->allFiles();
                    expect(fn () => DB::usingConnection('places_second', static fn () => placesCapture($article)))->toThrow(RuntimeException::class, 'Another capture of this resource runs');
                    DB::usingConnection('places_second', static fn () => (new CaptureCommunityResource($article->fresh()))->failed(null));
                    DB::setDefaultConnection($default);
                    expect(Storage::disk('public')->allFiles())->toBe($first);
                }
            });
            placesCapture($article);

            expect($first)->toHaveCount(3);
            $files = Storage::disk('public')->allFiles('community-resources');
            expect($files)->toHaveCount(1)->and($article->fresh()->capture->markdown)->toContain($files[0]);

            // The lock is free again
            DB::usingConnection('places_second', static fn () => placesCapture($article));
            expect(Storage::disk('public')->allFiles('community-resources'))->toHaveCount(1)->not->toBe($files);
        } finally {
            DB::setDefaultConnection($default);
            DB::purge('places_second');
        }
    });
});

test('a capture that loses its connection stores no text and deletes no image', function () {
    withoutTestTransaction(function (): void {
        $article = StorageFiles::article(StorageFiles::space(Community::factory()->create(), KnowiiSpaceType::Resources), 2);
        $article->update(['type_chosen' => true]);
        [$text, $files] = [$article->capture()->first()->markdown, Storage::disk('public')->allFiles()];
        $image = static function (): Response {
            // The lock ends with the connection, and another capture can start
            DB::reconnect();

            return new Response(200, ['Content-Type' => 'image/png'], StorageFiles::png());
        };

        expect(fn () => fakeCapturer(placesPage(), more: [new Response(404), $image])->capture($article->fresh()))->toThrow(RuntimeException::class, 'The connection to the database changed');

        expect($article->capture()->first()->markdown)->toBe($text)
            ->and(Storage::disk('public')->allFiles())->toContain(...$files)->toHaveCount(3);

        // The next try does the rest
        placesCapture($article);
        expect(Storage::disk('public')->allFiles('community-resources'))->toHaveCount(1);
    });
});

test('a capture that was killed leaves the images of the stored text only, once its job has failed', function () {
    $article = placesBefore(fn () => StorageFiles::article($this->library, 3));
    $bytes = $article->fresh()->captured_images_bytes;
    placesKilled($article);
    expect(placesCount())->toBe(['public' => 1, 'archive' => 3]);

    (new CaptureCommunityResource($article))->failed(null);

    expect(placesCount())->toBe(['public' => 0, 'archive' => 3])
        ->and($article->fresh())->captured_images_bytes->toBe($bytes)->captured_images_disk->toBe('archive')->capture_status->toBe(KnowiiCaptureStatus::Failed);
});

test('a job that stops before the commit of its text deletes no image', function () {
    $article = StorageFiles::article($this->library, 2);
    $files = Storage::disk('public')->allFiles();

    DB::beginTransaction();
    $article->capture()->first()->update(['markdown' => 'A text without an image']);
    (new CaptureCommunityResource($article))->failed(null);
    DB::rollBack();

    expect(Storage::disk('public')->allFiles())->toBe($files)
        ->and($article->fresh()->capture->markdown)->toContain($files[0], $files[1]);
});

test('the room of a capture is the one of the stored images, also after a capture that was killed', function () {
    $article = StorageFiles::article($this->library, 2);
    placesKilled($article);
    config()->set('communities.storage_bytes', 1);

    expect(substr_count(StorageFiles::capture($article, 5), '!['))->toBe(2)
        ->and(placesCount())->toBe(['public' => 2, 'archive' => 0])
        ->and(StorageUse::of($this->c['community']))->toBe(StorageFiles::bytesOnDisk());
});

test('a disk that is in the configuration and does not open is an error, and a delete writes it in the log', function (array $disk, string $reason) {
    config()->set('filesystems.disks.broken', $disk);
    config()->set('filesystems.places.broken', ['pictures']);
    Log::spy();

    expect(fn () => FilePlaces::find('broken', 'resources/a/cover.webp'))->toThrow(InvalidArgumentException::class, $reason)
        ->and(fn () => FilePlaces::find('gone', 'resources/a/cover.webp'))->toThrow(StorageUnavailableException::class);

    FilePlaces::takeBack('broken', 'resources/a/');
    FilePlaces::takeBack('gone', 'resources/a/');
    foreach (['broken' => $reason, 'gone' => 'The place "gone" is not in the settings'] as $name => $why) {
        Log::shouldHaveReceived('error')->withArgs(static fn (string $message, array $context): bool => ($context['disk'] ?? null) === $name && $context['path'] === 'resources/a/' && str_contains($context['reason'], $why))->once();
    }
})->with([
    'no driver' => [['root' => '/tmp'], 'does not have a configured driver'],
    'a driver that does not exist' => [['driver' => 'other'], 'Driver [other] is not supported'],
]);

test('a storage service without its package is an error, and a delete goes on', function () {
    Storage::extend('without-package', static fn () => throw new Error('Class "S3Client" not found'));
    config()->set('filesystems.disks.service', ['driver' => 'without-package']);
    config()->set('filesystems.places.service', ['pictures']);
    Storage::disk('public')->put('resources/a/cover.webp', 'x');
    Log::spy();

    expect(fn () => FilePlaces::find('service', 'resources/a/cover.webp'))->toThrow(Error::class);

    LooseFiles::going(['service' => ['resources/a/'], 'public' => ['resources/a/']]);
    Storage::disk('public')->assertMissing('resources/a/cover.webp');
    Log::shouldHaveReceived('error')->once();
});

test('a delete that the disk refuses is an error in the log', function () {
    Log::spy();
    Storage::set('public', $disk = Mockery::mock(Storage::disk('public'))->makePartial());
    $disk->shouldReceive('delete')->andReturnFalse();

    FilePlaces::takeBack('public', 'avatars/a.webp');

    Log::shouldHaveReceived('error')->with('Files that a delete could not take are still on their disk', ['disk' => 'public', 'path' => 'avatars/a.webp', 'reason' => 'The disk refused'])->once();
});

test('the migration stops before its first change when the configuration does not have the disk of the setting', function () {
    $migration = require database_path('migrations/2027_01_06_100000_name_the_disk_of_each_image.php');
    $migration->down();
    config()->set('filesystems.settings_of_before.UPLOADS_DISK', 'gone');

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'The disk "gone" (UPLOADS_DISK) is not in config/filesystems.php')
        ->and(Schema::hasColumn('users', 'avatar_disk'))->toBeFalse();

    config()->set('filesystems.settings_of_before.UPLOADS_DISK', 'public');
    $migration->up();
    expect(Schema::hasColumn('users', 'avatar_disk'))->toBeTrue();
});

test('a delete takes only the folder of one item or of one community', function (string $folder) {
    $files = ['uploads/a/2026/12/a.webp', 'course-materials/a/b/c.pdf', 'films/a/b.mp4', 'avatars/a/b.webp', 'resources/a/cover-b.webp', 'community-resources/a/images/b.webp'];
    foreach (['public', 'local', 'replays'] as $place) {
        array_map(static fn (string $path): bool => Storage::disk($place)->put($path, 'x'), $files);

        expect(placeTake($place, $folder.'/'))->toBe('This is not the folder of one item')
            ->and(Storage::disk($place)->allFiles())->toEqualCanonicalizing($files);
    }
})->with([
    'the folder of a path without one' => [dirname('c.pdf')],
    'nothing' => [''], 'the root' => ['/'], 'up' => ['..'], 'up from an item' => ['course-materials/a/b/..'], 'up from the films' => ['films/a/../../course-materials/a'],
    'all images' => ['uploads'], 'the images of a month' => ['uploads/a/2026/12'],
    'all courses' => ['course-materials'], 'the images of one article' => ['community-resources/a/images'], 'all films' => ['films'], 'all pictures' => ['avatars'], 'all pages' => ['resources'], 'all articles' => ['community-resources'],
    'a slash at the end' => ['films/a/'], 'a new line at the end' => ["films/a\n"], 'the exports' => ['exports'], 'the plans' => ['instance'],
]);

test('a delete takes the folder of an item, and nothing beside it', function (string $folder, string $file, string $beside) {
    Storage::disk('local')->put($file, 'x');
    Storage::disk('local')->put($beside, 'x');

    expect(placeTake('local', $folder.'/'))->toBeNull()->and(Storage::disk('local')->allFiles())->toBe([$beside]);
})->with([
    ['course-materials/a/b', 'course-materials/a/b/c.pdf', 'course-materials/a/d/c.pdf'],
    ['films/a', 'films/a/b.mp4', 'films/b/b.mp4'],
    ['community-resources/a', 'community-resources/a/images/b.webp', 'community-resources/b/images/b.webp'],
    ['uploads/a', 'uploads/a/2026/12/b.webp', 'uploads/b/2026/12/b.webp'],
    ['course-materials/a', 'course-materials/a/b/c.pdf', 'course-materials/b/b/c.pdf'],
    ['resources/a', 'resources/a/cover-b.webp', 'resources/b/cover-b.webp'],
    ['avatars/a', 'avatars/a/b.webp', 'avatars/b/b.webp'],
]);

test('a course file whose path has no folder takes no other file along', function () {
    $material = StorageFiles::material($this->c['owner'], StorageFiles::space($this->c['community'], KnowiiSpaceType::Course));
    $other = StorageFiles::material($this->c['owner'], $material->space);
    Storage::disk('local')->move((string) $other->path, 'plan.pdf');
    DB::table('course_materials')->where('id', $other->id)->update(['path' => 'plan.pdf']);

    app(DeletesCourseMaterials::class)->delete($this->c['owner'], $other->fresh());

    expect(Storage::disk('local')->allFiles())->toBe([$material->path]);
});

test('the images of an article that was killed at the place of its community go with it', function (Closure $delete) {
    // The row names the place of before, and the new images went to the new place of the community before the worker stopped
    Storage::fake('garden');
    config()->set('filesystems.places.garden', ['images']);
    $article = placesBefore(fn () => StorageFiles::article($this->library));
    DB::table('communities')->update(['images_place' => 'garden']);
    placesKilled($article->fresh());
    expect($article->fresh()->captured_images_disk)->toBe('archive')->and(Storage::disk('garden')->allFiles())->toHaveCount(1);

    $delete($this->c, $article->fresh());

    expect(Storage::disk('garden')->allFiles())->toBe([])->and(Storage::disk('public')->allFiles())->toBe([]);
})->with([
    'with the resource' => [fn (array $c, CommunityResource $article) => app(DeletesCommunityResources::class)->delete($c['owner'], $article)],
    'with the model of the resource' => [fn (array $c, CommunityResource $article) => $article->delete()],
    'with the capture' => [fn (array $c, CommunityResource $article) => $article->capture->delete()],
    'with the space' => [fn (array $c, CommunityResource $article) => app(DeletesSpaces::class)->delete($c['owner'], $article->space)],
    'with the community' => [fn (array $c) => app(DeletesCommunities::class)->delete($c['owner'], $c['community'])],
    'at the end of its job' => [fn (array $c, CommunityResource $article) => (new CaptureCommunityResource($article))->failed(null)],
]);

test('uploads:measure leaves out a file at a place that is not in the configuration', function () {
    $article = StorageFiles::article($this->library, 1);
    $image = StorageFiles::image($this->c['member'], $this->c['community']);
    placesGone('community_resources', $article->id, 'captured_images_disk');
    placesGone('uploads', $image->id, 'disk');
    DB::table('community_resources')->update(['captured_images_bytes' => null]);
    DB::table('uploads')->update(['stored_bytes' => null]);

    $this->artisan('uploads:measure')->expectsOutputToContain('the file is missing or cannot be read')->assertSuccessful();

    expect($article->fresh()->captured_images_bytes)->toBeNull()->and($image->fresh()->stored_bytes)->toBeNull();
});

/*
 * Each reader asks the row, also for a film and for the smaller versions
 */

test('the export of a community holds a film from the place of its row', function () {
    Storage::fake('vault');
    config()->set('filesystems.disks.vault', ['driver' => 'local', 'root' => Storage::disk('vault')->path('')]);
    config()->set('filesystems.places.vault', ['course_files', 'films']);
    $event = StorageFiles::event($this->c['community']);
    $film = StorageFiles::film($event);
    Storage::disk('vault')->put((string) $film->path, 'THE FILM');
    Storage::disk('replays')->delete((string) $film->path);
    $film->update(['disk' => 'vault', 'size_bytes' => 8]);

    $zip = new ZipArchive;
    $zip->open(app(ExportCommunity::class)->export($this->c['community']->fresh(), withFilms: true));

    expect($zip->getFromName('files/replays/'.$event->cuid.'.mp4'))->toBe('THE FILM');
});

test('uploads:build-sizes puts the smaller versions beside the image', function () {
    $image = placesBefore(fn () => StorageFiles::image($this->c['member'], $this->c['community']));
    Storage::disk('archive')->delete([$image->sizePath(640), $image->sizePath(1280)]);
    DB::table('uploads')->update(['sizes' => null, 'stored_bytes' => null]);

    $this->artisan('uploads:build-sizes')->assertSuccessful();

    Storage::disk('archive')->assertExists([$image->sizePath(640), $image->sizePath(1280)]);
    expect(Storage::disk('public')->allFiles())->toBe([]);
});

test('uploads:measure counts the smaller versions at the place of the image', function () {
    $image = placesBefore(fn () => StorageFiles::image($this->c['member'], $this->c['community']));
    DB::table('uploads')->update(['stored_bytes' => null]);

    $this->artisan('uploads:measure')->assertSuccessful();

    expect($image->fresh()->stored_bytes)->toBe(StorageFiles::bytesOnDisk(['archive']))->toBeGreaterThan($image->size_bytes);
});

test('the end of a capture keeps the name of a place that is not in the configuration', function () {
    $article = StorageFiles::article($this->library, 1);
    placesGone('community_resources', $article->id, 'captured_images_disk');
    Storage::disk('public')->deleteDirectory('community-resources');

    (new CaptureCommunityResource($article->fresh()))->failed(null);

    expect($article->fresh()->captured_images_disk)->toBe('gone');
});

test('an article that is deleted during its capture leaves no image at the place of its community', function () {
    Storage::fake('garden');
    config()->set('filesystems.places.garden', ['images']);
    $article = CommunityResource::factory()->create(['space_id' => $this->library->id]);
    DB::table('communities')->update(['images_place' => 'garden']);

    ArticleImages::store($article, '![One](https://cdn.example.com/1.png)', static function () use ($article): string {
        DB::table('community_resources')->where('id', $article->id)->delete();

        return StorageFiles::png();
    });

    expect(Storage::disk('garden')->allFiles())->toBe([])->and(placesCount())->toBe(['public' => 0, 'archive' => 0]);
});

test('a disk that is in the configuration and in no list of places is closed for the files of the members', function (string $disk) {
    config()->set("filesystems.disks.{$disk}", ['driver' => 'local', 'root' => Storage::disk('archive')->path('')]);
    Storage::disk('archive')->put('films/a/b.mp4', 'x');

    expect(FilePlaces::pathOnThisServer($disk, 'films/a/b.mp4'))->toBeNull()
        ->and(fn () => FilePlaces::find($disk, 'films/a/b.mp4'))->toThrow(StorageUnavailableException::class)
        ->and(fn () => iterator_to_array(FilePlaces::files($disk, 'films')))->toThrow(StorageUnavailableException::class)
        ->and(fn () => FilePlaces::folders($disk, 'films'))->toThrow(StorageUnavailableException::class)
        ->and(placeTake($disk, 'films/a/'))->toBeString()
        ->and(Storage::disk('archive')->exists('films/a/b.mp4'))->toBeTrue();
})->with(['shelf', 'media-work', 's3']);

test('a course file that is gone from its place does not exist for its reader', function () {
    $material = StorageFiles::material($this->c['owner'], StorageFiles::space($this->c['community'], KnowiiSpaceType::Course));
    expect(FilePlaces::find('local', (string) $material->path)?->size())->toBe($material->size_bytes);
    Storage::disk('local')->delete((string) $material->path);

    expect(FilePlaces::find('local', (string) $material->path))->toBeNull()
        ->and(fn () => CourseMaterials::download($material->fresh()))->toThrow(NotFoundHttpException::class);
});
