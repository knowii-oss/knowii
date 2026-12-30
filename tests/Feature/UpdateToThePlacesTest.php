<?php

use App\ApiRoutes;
use App\Contracts\Uploads\ComparesStorage;
use App\Contracts\Users\UpdatesAvatars;
use App\Enums\KnowiiSpaceType;
use App\Models\Event;
use App\Models\Space;
use App\Support\ResourceImages;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\StorageFiles;

/*
 * The update of an instance that chose a disk with a setting of before the places (#1943, ADR 0100). Each of its files can be opened
 * after the update, or the migration stops before its first change and says what to do. The tests do the steps of SELF_HOSTING.md, "The
 * places of the files".
 */

const FILE_COLUMNS = [
    ['uploads', 'path', 'disk'], ['users', 'avatar_path', 'avatar_disk'], ['resources', 'cover_image_path', 'cover_image_disk'], ['resources', 'favicon_path', 'favicon_disk'],
    ['course_materials', 'path', 'disk'], ['replays', 'path', 'disk'],
];

beforeEach(function () {
    foreach (['public', 'local', 'replays', 'archive'] as $disk) {
        // The disk that the operator added is a folder of the server
        Storage::fake($disk);
        config()->set("filesystems.disks.{$disk}", ['driver' => 'local', 'root' => Storage::disk($disk)->path('')]);
    }
    config()->set('filesystems.settings_of_before', ['UPLOADS_DISK' => 'public', 'COURSE_MATERIALS_DISK' => 'local', 'UPLOADS_PUBLIC_URL' => '']);
    $this->c = communityWithMembers();
    $this->migration = require database_path('migrations/2027_01_11_100000_give_each_community_its_places.php');

    $image = StorageFiles::image($this->c['member'], $this->c['community']);
    $member = app(UpdatesAvatars::class)->update($this->c['member'], ['file' => UploadedFile::fake()->image('me.png', 300, 300)]);
    $article = StorageFiles::article(StorageFiles::space($this->c['community'], KnowiiSpaceType::Resources), 1);
    ResourceImages::store($article->resource, StorageFiles::png(), StorageFiles::png());
    preg_match('~\]\((/files/.+?)\)~', (string) $article->capture()->first()?->markdown, $match);
    $material = StorageFiles::material($this->c['owner'], StorageFiles::space($this->c['community'], KnowiiSpaceType::Course));
    $event = StorageFiles::event($this->c['community']);
    StorageFiles::film($event);
    $path = static fn (string $route, Space $space, array $more): string => ApiRoutes::path($route, [ApiRoutes::PARAM_COMMUNITY => $space->community->cuid, ApiRoutes::PARAM_SPACE => $space->cuid, ...$more]);
    $this->images = [$image->url(), $image->sizeUrl(640), (string) $member->avatar_url, $match[1], '/files/'.$article->resource->cover_image_path, '/files/'.$article->resource->favicon_path];
    $this->private = [
        $path(ApiRoutes::COMMUNITY_SPACE_MATERIAL, $material->space, [ApiRoutes::PARAM_MATERIAL => $material->cuid]).'/download',
        $path(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_FILM, Event::query()->findOrFail($event->id)->space, [ApiRoutes::PARAM_EVENT => $event->cuid]),
    ];
    $this->migration->down();
});

/**
 * The disk of before for these files, in the rows and on the server: as a setting of before put them there
 *
 * @param  list<string>  $folders
 */
function filesAt(string $from, string $to, array $folders): void
{
    foreach ($folders as $folder) {
        File::moveDirectory(Storage::disk($from)->path($folder), Storage::disk($to)->path($folder));
        foreach (FILE_COLUMNS as [$table, $path, $disk]) {
            DB::table($table)->where($path, 'like', $folder.'/%')->update([$disk => $to]);
        }
        if ($folder === 'community-resources') {
            DB::table('community_resources')->whereNotNull('captured_images_disk')->update(['captured_images_disk' => $to]);
        }
    }
}

/**
 * The bytes at each address, for a member
 *
 * @return array<string, string> By the address
 */
function bytesOfEach(): array
{
    $bytes = [];
    foreach ([...test()->images, ...test()->private] as $address) {
        $answer = test()->actingAs(test()->c['member'])->get($address)->assertOk();
        ob_start();
        $answer->baseResponse->sendContent();
        $bytes[$address] = hash('sha256', (string) ob_get_clean());
    }

    return $bytes;
}

/**
 * The words of the migration that stops. Nothing changed
 */
function updateStops(): string
{
    $state = static fn (): array => [array_map(static fn (string $table): string => json_encode(DB::table($table)->orderBy('id')->get(), JSON_THROW_ON_ERROR), ['communities', 'uploads', 'users', 'resources', 'community_resources', 'course_materials', 'replays']),
        array_map(static fn (string $disk): array => Storage::disk($disk)->allFiles(), ['public', 'local', 'replays', 'archive'])];
    $before = $state();
    $words = '';
    try {
        test()->migration->up();
    } catch (RuntimeException $e) {
        $words = $e->getMessage();
    }
    expect($words)->toContain('Nothing is changed.')->and($state())->toBe($before)->and(Schema::hasColumn('communities', 'images_place'))->toBeFalse();

    return $words;
}

function updateEnds(): void
{
    test()->migration->up();
    expect(DB::table('communities')->first(['images_place', 'course_files_place', 'films_place']))->toEqual((object) ['images_place' => 'public', 'course_files_place' => 'local', 'films_place' => 'replays']);
}

const ALL_FOLDERS = ['public' => ['uploads', 'avatars', 'resources', 'community-resources'], 'local' => ['course-materials'], 'replays' => ['films']];

test('an instance with the values of the examples does nothing', function (array $settings) {
    config()->set('filesystems.settings_of_before', $settings);

    updateEnds();

    expect(bytesOfEach())->toHaveCount(8);
})->with([
    'the values of the examples' => [['UPLOADS_DISK' => 'public', 'COURSE_MATERIALS_DISK' => 'local', 'UPLOADS_PUBLIC_URL' => '']],
    'no line in .env' => [['UPLOADS_DISK' => null, 'COURSE_MATERIALS_DISK' => null, 'UPLOADS_PUBLIC_URL' => null]],
    'empty lines' => [['UPLOADS_DISK' => '', 'COURSE_MATERIALS_DISK' => '', 'UPLOADS_PUBLIC_URL' => '']],
]);

test('a setting with a value of its own stops the update, and the words say what to do', function (string $name, string|bool $value, string $said) {
    config()->set("filesystems.settings_of_before.{$name}", $value);

    expect(updateStops())->toContain($name.' is '.json_encode($value, JSON_UNESCAPED_SLASHES).', and nothing reads this setting any more.', $said, 'SELF_HOSTING.md, "The places of the files"');

    config()->set("filesystems.settings_of_before.{$name}", null);
    updateEnds();
})->with([
    ['UPLOADS_DISK', 'archive', 'Take this line out of .env.'],
    ['UPLOADS_DISK', 'local', 'Take this line out of .env.'],
    ['UPLOADS_DISK', false, 'Take this line out of .env.'],
    ['COURSE_MATERIALS_DISK', 's3', 'Take this line out of .env.'],
    ['COURSE_MATERIALS_DISK', 'public', 'Take this line out of .env.'],
    ['UPLOADS_PUBLIC_URL', 'https://images.example.com', 'Write this origin in CSP_IMG_SRC'],
]);

test('files on a disk of the operator stay there, and each one opens as before', function () {
    $before = bytesOfEach();
    foreach (ALL_FOLDERS as $from => $folders) {
        filesAt($from, 'archive', $folders);
    }

    $words = updateStops();
    foreach (['uploads' => ['disk'], 'users' => ['avatar_disk'], 'resources' => ['cover_image_disk', 'favicon_disk'], 'community_resources' => ['captured_images_disk'], 'course_materials' => ['disk'], 'replays' => ['disk']] as $table => $columns) {
        foreach ($columns as $column) {
            expect($words)->toContain("1 rows of \"{$table}\" name the disk \"archive\" ({$column})");
        }
    }

    // Two disks, because a place never holds both groups
    config()->set('filesystems.places.archive', ['images', 'pictures', 'course_files', 'films']);
    expect(updateStops())->toContain('The place "archive" of config/filesystems.php holds images, pictures, course_files, films. A place holds course_files and films, or images and pictures, and never both.');

    Storage::fake('vault');
    config()->set('filesystems.disks.vault', ['driver' => 'local', 'root' => Storage::disk('vault')->path('')]);
    filesAt('archive', 'vault', ['course-materials', 'films']);
    config()->set('filesystems.places.archive', ['images', 'pictures']);
    config()->set('filesystems.places.vault', ['course_files', 'films']);
    updateEnds();

    expect(bytesOfEach())->toBe($before);
    $this->travel(2)->days();
    expect(array_values(app(ComparesStorage::class)->compare()))->toBe([0, 0, 0]);
});

test('files of courses go to their private place with the steps of the guide', function () {
    $before = bytesOfEach();
    filesAt('local', 'public', ['course-materials']);

    expect(updateStops())->toContain('1 rows of "course_materials" name the disk "public" (disk), and this disk is no place for course_files');

    File::copyDirectory(Storage::disk('public')->path('course-materials'), Storage::disk('local')->path('course-materials'));
    DB::update("UPDATE course_materials SET disk = 'local' WHERE disk = 'public'");
    File::deleteDirectory(Storage::disk('public')->path('course-materials'));
    updateEnds();

    expect(bytesOfEach())->toBe($before)
        ->and(array_filter(Storage::disk('public')->allFiles(), static fn (string $path): bool => str_starts_with($path, 'course-materials')))->toBe([]);
});

test('images go to the public place with the steps of the guide', function () {
    $before = bytesOfEach();
    filesAt('public', 'local', ALL_FOLDERS['public']);

    expect(updateStops())->toContain('1 rows of "uploads" name the disk "local" (disk), and this disk is no place for images')->toContain('no place for pictures');

    foreach (ALL_FOLDERS['public'] as $folder) {
        File::copyDirectory(Storage::disk('local')->path($folder), Storage::disk('public')->path($folder));
    }
    foreach (['uploads' => 'disk', 'users' => 'avatar_disk', 'community_resources' => 'captured_images_disk'] as $table => $column) {
        DB::update("UPDATE {$table} SET {$column} = 'public' WHERE {$column} = 'local'");
    }
    DB::update("UPDATE resources SET cover_image_disk = 'public' WHERE cover_image_disk = 'local'");
    DB::update("UPDATE resources SET favicon_disk = 'public' WHERE favicon_disk = 'local'");
    updateEnds();

    expect(bytesOfEach())->toBe($before);
});

test('the guide has each step that these tests do', function () {
    $guide = (string) file_get_contents(base_path('SELF_HOSTING.md'));

    expect($guide)->toContain('### The places of the files')
        ->toContain("UPDATE course_materials SET disk = 'local' WHERE disk = 'public';")
        ->toContain("UPDATE uploads SET disk = 'public' WHERE disk = 'local';")
        ->toContain("UPDATE users SET avatar_disk = 'public' WHERE avatar_disk = 'local';")
        ->toContain("UPDATE resources SET cover_image_disk = 'public' WHERE cover_image_disk = 'local';")
        ->toContain("UPDATE resources SET favicon_disk = 'public' WHERE favicon_disk = 'local';")
        ->toContain("UPDATE community_resources SET captured_images_disk = 'public' WHERE captured_images_disk = 'local';")
        ->toContain("php artisan config:clear     # the migrations read the configuration of the new release\nphp artisan migrate --force\n");
});

test('a stored configuration of the release before stops the update with one command to run', function () {
    config()->set('filesystems', array_diff_key(config('filesystems'), ['places' => 0, 'settings_of_before' => 0]));

    expect(updateStops())->toBe('The stored configuration is the one of the release before. Run php artisan config:clear, then run the migrations again. Nothing is changed.')
        // Until then, the files open with the code of the new release
        ->and($this->get($this->images[0])->assertOk()->getStatusCode())->toBe(200);
});

test('an instance from before the disk of each image keeps the disk of its setting, with each name of the setting', function (string $key) {
    $names = require database_path('migrations/2027_01_06_100000_name_the_disk_of_each_image.php');
    filesAt('public', 'archive', ['uploads']);
    $names->down();
    foreach (['avatars', 'resources', 'community-resources'] as $folder) {
        File::moveDirectory(Storage::disk('public')->path($folder), Storage::disk('archive')->path($folder));
    }
    config()->set('filesystems', array_diff_key(config('filesystems'), ['settings_of_before' => 0]));
    config()->set($key, 'archive');

    $names->up();
    expect(DB::table('users')->whereNotNull('avatar_path')->pluck('avatar_disk')->unique()->all())->toBe(['archive']);
    expect(updateStops())->toContain('1 rows of "users" name the disk "archive" (avatar_disk)');

    config()->set($key, null);
    config()->set('filesystems.places.archive', ['images', 'pictures']);
    updateEnds();
    expect(bytesOfEach())->toHaveCount(8);
})->with(['the name of now' => 'filesystems.settings_of_before.UPLOADS_DISK', 'the name in a stored configuration' => 'filesystems.uploads_disk']);

test('no setting of before says where a new file goes', function (string $disk) {
    $this->migration->up();
    config()->set('filesystems.settings_of_before', ['UPLOADS_DISK' => $disk, 'COURSE_MATERIALS_DISK' => $disk, 'UPLOADS_PUBLIC_URL' => 'https://images.example.com']);

    $image = StorageFiles::image($this->c['member'], $this->c['community']);
    $material = StorageFiles::material($this->c['owner'], StorageFiles::space($this->c['community'], KnowiiSpaceType::Course));

    expect($image->disk)->toBe('public')->and($material->disk)->toBe('local')
        ->and(Storage::disk('local')->exists((string) $material->path))->toBeTrue()
        ->and(Storage::disk('public')->exists((string) $material->path))->toBeFalse()
        ->and(Storage::disk('archive')->allFiles())->toBe([]);
    $this->get('/files/'.$material->path)->assertNotFound();
})->with(['public', 'archive', 'local', 's3']);

test('the settings of before are in no example, and the policy of the pages does not read them', function () {
    foreach (['.env.example', '.env.production.example'] as $file) {
        expect((string) file_get_contents(base_path($file)))->not->toMatch('/^#? ?(UPLOADS_DISK|COURSE_MATERIALS_DISK|UPLOADS_PUBLIC_URL|AWS_BUCKET)=/m');
    }
    expect((string) file_get_contents(base_path('config/secure-headers.php')))->not->toContain('UPLOADS_PUBLIC_URL')
        ->and((string) file_get_contents(base_path('config/courses.php')))->not->toContain('COURSE_MATERIALS_DISK');
});
