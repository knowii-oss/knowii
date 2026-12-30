<?php

use App\ApiRoutes;
use App\Contracts\Uploads\ComparesStorage;
use App\Contracts\Users\UpdatesAvatars;
use App\Enums\KnowiiSpaceType;
use App\Models\Event;
use App\Models\Space;
use App\Support\Files\FilePlaces;
use App\Support\ResourceImages;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\StorageFiles;

/*
 * The update of an instance that chose a disk with a setting of before the places (#1943, ADR 0100). Each of its files can be opened
 * after the update, or the migration stops before its first change and says what to do. The tests take the commands and the SQL out of
 * SELF_HOSTING.md, "The places of the files", and run them.
 */

const FILE_COLUMNS = [
    ['uploads', 'path', 'disk'], ['users', 'avatar_path', 'avatar_disk'], ['resources', 'cover_image_path', 'cover_image_disk'], ['resources', 'favicon_path', 'favicon_disk'],
    ['course_materials', 'path', 'disk'], ['replays', 'path', 'disk'],
];

beforeEach(function () {
    // The folders of an instance: `public` and `replays` are in the one of `local`. The disk that the operator added is another folder
    $this->root = rtrim(Storage::fake('local')->path(''), '/');
    Storage::fake('archive');
    foreach (['local' => $this->root, 'public' => $this->root.'/public', 'replays' => $this->root.'/replays', 'archive' => Storage::disk('archive')->path('')] as $disk => $root) {
        config()->set("filesystems.disks.{$disk}", ['driver' => 'local', 'root' => $root]);
        Storage::forgetDisk($disk);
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
        File::ensureDirectoryExists(Storage::disk($to)->path(''));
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
    expect($words)->toContain('This step changed nothing.')->and($state())->toBe($before)->and(Schema::hasColumn('communities', 'images_place'))->toBeFalse();

    return $words;
}

function updateEnds(): void
{
    test()->migration->up();
    expect(DB::table('communities')->first(['images_place', 'course_files_place', 'films_place']))->toEqual((object) ['images_place' => 'public', 'course_files_place' => 'local', 'films_place' => 'replays']);
}

/**
 * The section of the guide, or one step of it
 */
function guideOfThePlaces(?int $step = null): string
{
    $guide = (string) file_get_contents(base_path('SELF_HOSTING.md'));
    $section = explode("\n### ", explode("### The places of the files\n", $guide)[1])[0];

    return $step === null ? $section : (preg_match('/^'.$step.'\. .*?(?=^\d\. |\z)/ms', $section, $match) === 1 ? $match[0] : '');
}

/**
 * Does the blocks of a step as an operator does: the commands in the folder of the instance, the SQL in the database
 *
 * @param  string  $only  Only the lines that hold this text
 * @param  array<string, string>  $words  Words of the guide that this operator replaces
 */
function doStep(int $step, string $only = '', array $words = []): void
{
    $instance = storage_path('framework/testing/instance-'.getmypid());
    File::ensureDirectoryExists($instance.'/storage');
    @unlink($instance.'/storage/app');
    symlink(test()->root, $instance.'/storage/app');
    preg_match_all('/^ *```(bash|sql)\n(.*?)^ *```$/ms', guideOfThePlaces($step), $blocks, PREG_SET_ORDER);
    expect($blocks)->not->toBe([]);
    try {
        foreach ($blocks as [, $language, $text]) {
            foreach (array_filter(array_map(trim(...), explode("\n", $text)), static fn (string $line): bool => $line !== '' && str_contains($line, $only)) as $line) {
                $line = strtr($line, $words);
                // A folder that is not there is a message of the command
                $language === 'sql' ? DB::unprepared($line) : Process::path($instance)->run(['bash', '-c', $line]);
            }
        }
    } finally {
        unlink($instance.'/storage/app');
        File::deleteDirectory($instance);
    }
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

    // One disk holds both groups: it becomes two, with the steps of the guide
    config()->set('filesystems.places.archive', ['images', 'pictures', 'course_files', 'films']);
    expect(updateStops())->toContain('The place "archive" of config/filesystems.php holds images, pictures, course_files, films. A place holds course_files and films, or images and pictures, and never both.');
    config()->set('filesystems.places.archive', ['images', 'pictures']);
    expect(updateStops())->toContain('name the disk "archive" (disk), and this disk is no place for course_files')->toContain('no place for films');

    Storage::fake('archive2');
    config()->set('filesystems.disks.archive2', ['driver' => 'local', 'root' => Storage::disk('archive2')->path('')]);
    config()->set('filesystems.places.archive2', ['course_files', 'films']);
    File::moveDirectory(Storage::disk('archive')->path('course-materials'), Storage::disk('archive2')->path('course-materials'));
    doStep(3);
    // No version made a film on a disk of the operator. This one is here to see that the update asks for it too
    filesAt('archive', 'archive2', ['films']);
    updateEnds();

    expect(bytesOfEach())->toBe($before);
    $this->travel(2)->days();
    expect(array_values(app(ComparesStorage::class)->compare()))->toBe([0, 0, 0]);
});

test('files of courses go to their private place with the steps of the guide', function () {
    $before = bytesOfEach();
    filesAt('local', 'public', ['course-materials']);

    expect(updateStops())->toContain('1 rows of "course_materials" name the disk "public" (disk), and this disk is no place for course_files');

    doStep(4);
    updateEnds();
    expect(bytesOfEach())->toBe($before);

    doStep(7, 'after step 4');
    expect(bytesOfEach())->toBe($before)->and(File::exists($this->root.'/public/course-materials'))->toBeFalse();
});

test('images go to the public place with the steps of the guide', function () {
    $before = bytesOfEach();
    filesAt('public', 'local', ALL_FOLDERS['public']);

    expect(updateStops())->toContain('1 rows of "uploads" name the disk "local" (disk), and this disk is no place for images')->toContain('no place for pictures');

    doStep(5);
    updateEnds();
    expect(bytesOfEach())->toBe($before);

    doStep(7, 'after step 5');
    expect(bytesOfEach())->toBe($before)->and(array_filter(ALL_FOLDERS['public'], fn (string $folder): bool => File::exists("{$this->root}/{$folder}")))->toBe([]);
});

test('images at a storage service come to the server, because only files of courses can stay there', function (string $kind) {
    $before = bytesOfEach();
    Storage::fake('s3');
    config()->set('filesystems.disks.s3', ['driver' => 'local', 'root' => Storage::disk('s3')->path('')]);
    $folders = ['images' => ALL_FOLDERS['public'], 'films' => ['films'], 'course_files' => ['course-materials']][$kind];
    filesAt(['images' => 'public', 'films' => 'replays', 'course_files' => 'local'][$kind], 's3', $folders);
    config()->set('filesystems.disks.s3.driver', 's3');
    // The operator reads the reason at once, before the disk is in the list
    $kind === 'course_files' || expect(updateStops())->toContain('it is not on this server.')->not->toContain('no place for');
    config()->set('filesystems.places.s3', $kind === 'images' ? ['images', 'pictures'] : [$kind]);

    if ($kind === 'course_files') {
        updateEnds();
        expect(bytesOfEach())->toBe($before);

        return;
    }
    expect(updateStops())->toContain('name the disk "s3"')->toContain('it is not on this server. This version sends only files of courses from there: copy these files to the server.');
    if ($kind === 'images') {
        // The tool of the service copies the files, and step 5 changes the rows
        foreach ($folders as $folder) {
            File::copyDirectory(Storage::disk('s3')->path($folder), Storage::disk('public')->path($folder));
        }
        doStep(5, 'UPDATE', ["'local'" => "'s3'"]);
        updateEnds();
        expect(bytesOfEach())->toBe($before);
    }
})->with(['images', 'films', 'course_files']);

test('a place that is not in the list of the disks stops the update', function () {
    filesAt('public', 'archive', ['uploads']);
    config()->set('filesystems.places.archive', ['images']);
    config()->set('filesystems.disks', array_diff_key(config('filesystems.disks'), ['archive' => 0]));

    $words = '';
    rescue(fn () => $this->migration->up(), static function (Throwable $e) use (&$words): void {
        $words = $e->getMessage();
    }, false);

    expect($words)->toContain('1 rows of "uploads" name the disk "archive" (disk), and the list "disks" of config/filesystems.php does not have it.');
});

test('the public place never holds files that ask for a right, also when it holds nothing else', function (array $kinds) {
    filesAt('local', 'public', ['course-materials']);
    config()->set('filesystems.places.public', $kinds);

    expect(updateStops())->toContain('The place "public" of config/filesystems.php holds '.implode(', ', $kinds).'. It is for images and pictures only: files of courses and films have a private place.');
})->with([[['course_files']], [['films']], [['images', 'pictures', 'course_files']]]);

test('the guide has its steps in the order that loses nothing', function () {
    $section = guideOfThePlaces();
    $places = array_map(static fn (string $line): int|false => strpos($section, $line), [
        'php artisan down', "UPDATE course_materials SET disk = 'archive2'", 'cp -a storage/app/public/course-materials storage/app/', 'diff -rq storage/app/public/course-materials', "UPDATE course_materials SET disk = 'local'", 'cp -a storage/app/{uploads,avatars,resources,community-resources} storage/app/public/', 'do diff -rq storage/app/$folder storage/app/public/$folder',
        "UPDATE uploads SET disk = 'public'", '`php artisan migrate --force`', '`php artisan up`', 'Only then delete what you copied', 'rm -r storage/app/public/course-materials', 'rm -r storage/app/{uploads,avatars,resources,community-resources}',
    ]);
    $sorted = $places;
    sort($sorted);

    expect($places)->not->toContain(false)->and($places)->toBe($sorted)->and(substr_count($section, 'rm -r'))->toBe(2);
});

test('each list of commands of an update clears the stored configuration before the migrations', function () {
    preg_match_all('/```bash\n(.*?)```/s', (string) file_get_contents(base_path('SELF_HOSTING.md')), $blocks);
    // The two updates: by hand, and by Laravel Forge. The other lists are the installation, and one more step after an update
    $updates = array_values(array_filter($blocks[1], static fn (string $block): bool => preg_match('/composer install|FORGE_COMPOSER install/i', $block) === 1 && str_contains($block, 'artisan migrate --force') && str_contains($block, 'queue:restart')));

    expect($updates)->toHaveCount(2);
    foreach ($updates as $block) {
        expect(strpos($block, 'artisan config:clear'))->toBeInt()->toBeLessThan((int) strpos($block, 'artisan migrate --force'));
    }
});

test('a configuration of the release before stops the update, and the words say what to do', function () {
    config()->set('filesystems', array_diff_key(config('filesystems'), ['places' => 0, 'settings_of_before' => 0]));

    expect(updateStops())->toBe('The configuration has no list "places": it is the one of the release before. Run php artisan config:clear, then run the migrations again. When this message comes again, config/filesystems.php is the file of before: take the one of this release, and add your disks to it. This step changed nothing.')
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
    $member = app(UpdatesAvatars::class)->update($this->c['member'], ['file' => UploadedFile::fake()->image('me.png', 300, 300)]);
    $article = StorageFiles::article(StorageFiles::space($this->c['community'], KnowiiSpaceType::Resources), 1);
    ResourceImages::store($article->resource, StorageFiles::png(), StorageFiles::png());

    expect([$image->disk, $member->avatar_disk, $article->fresh()?->captured_images_disk, $article->resource->cover_image_disk, $article->resource->favicon_disk])->toBe(['public', 'public', 'public', 'public', 'public'])
        ->and($material->disk)->toBe('local')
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

test('the settings of before come from the environment, and the places do not', function () {
    $names = ['UPLOADS_DISK' => 'archive', 'COURSE_MATERIALS_DISK' => 's3', 'UPLOADS_PUBLIC_URL' => 'https://images.example.com'];
    // The first source that env() reads, whatever the .env file of this machine has
    $server = $_SERVER;
    try {
        $_SERVER = [...$_SERVER, ...$names];
        $config = require config_path('filesystems.php');
    } finally {
        $_SERVER = $server;
    }

    expect($config['settings_of_before'])->toBe($names)->and($config['places'])->toBe(FilePlaces::OF_TODAY);
    config()->set('filesystems.settings_of_before', $config['settings_of_before']);
    expect(updateStops())->toContain('UPLOADS_DISK is "archive"')->toContain('COURSE_MATERIALS_DISK is "s3"')->toContain('UPLOADS_PUBLIC_URL is "https://images.example.com"');
});
