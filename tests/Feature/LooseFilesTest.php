<?php

use App\Contracts\Communities\DeletesCommunities;
use App\Contracts\CourseMaterials\DeletesCourseMaterials;
use App\Contracts\Events\DeletesEvents;
use App\Contracts\Events\RemovesReplays;
use App\Contracts\Pages\DeletesPages;
use App\Contracts\Resources\DeletesCommunityResources;
use App\Contracts\Resources\UpdatesCommunityResources;
use App\Contracts\Spaces\DeletesSpaces;
use App\Contracts\Uploads\ComparesStorage;
use App\Contracts\Users\UpdatesAvatars;
use App\Enums\KnowiiResourceType;
use App\Enums\KnowiiSpaceType;
use App\Models\LooseFile;
use App\Models\Resource;
use App\Models\ResourceCapture;
use App\Support\CommunityResourceFiles;
use App\Support\Files\DeleteTime;
use App\Support\Files\LooseFiles;
use App\Support\Files\StorageCheck;
use App\Support\Files\StoredFiles;
use App\Support\ResourceImages;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Jetstream\Contracts\DeletesUsers;
use Tests\OtherDisk;
use Tests\StorageFiles;

/*
 * A delete is finished (#1943, ADR 0100): the transaction in which a row goes writes a line for each file, and the line stays until the
 * place says twice that the file is gone. The disks here are real folders, and the other place is on a real second disk.
 */

beforeEach(function () {
    foreach (['public', 'local', 'replays'] as $disk) {
        Storage::fake($disk);
    }
});

afterEach(fn () => OtherDisk::clean());

/**
 * A community with a file of each kind, and its owner with a picture
 *
 * @return array<string, mixed>
 */
function looseCommunity(): array
{
    $c = communityWithMembers();
    $spaces = array_map(static fn (KnowiiSpaceType $type) => StorageFiles::space($c['community'], $type), ['course' => KnowiiSpaceType::Course, 'events' => KnowiiSpaceType::Events, 'library' => KnowiiSpaceType::Resources]);
    $lesson = StorageFiles::lesson($spaces['course']);
    $event = StorageFiles::event($c['community'], $spaces['events']);
    $article = StorageFiles::article($spaces['library']);
    ResourceImages::store($article->resource, StorageFiles::png(), StorageFiles::png());
    app(UpdatesAvatars::class)->update($c['owner'], ['file' => UploadedFile::fake()->image('a.png', 100, 100)]);

    return [...$c, ...$spaces, 'lesson' => $lesson, 'event' => $event, 'article' => $article,
        'image' => StorageFiles::image($c['member'], $c['community']), 'film' => StorageFiles::film($event),
        'material' => StorageFiles::material($c['owner'], $spaces['course']), 'sheet' => StorageFiles::material($c['owner'], $spaces['course'], $lesson)];
}

/**
 * Every way in which a file loses its row
 *
 * @return array<string, Closure(array<string, mixed>): mixed>
 */
function looseDeletes(): array
{
    return [
        'a community' => static fn (array $c) => app(DeletesCommunities::class)->delete($c['owner'], $c['community']),
        'an account with its community and its picture' => static fn (array $c) => app(DeletesUsers::class)->delete($c['owner']->fresh()),
        'a course' => static fn (array $c) => app(DeletesSpaces::class)->delete($c['owner'], $c['course']),
        'a resources space' => static fn (array $c) => app(DeletesSpaces::class)->delete($c['owner'], $c['library']),
        'an events space' => static fn (array $c) => app(DeletesSpaces::class)->delete($c['owner'], $c['events']),
        'a lesson' => static fn (array $c) => app(DeletesPages::class)->delete($c['owner'], $c['lesson']),
        'an event' => static fn (array $c) => app(DeletesEvents::class)->delete($c['owner'], $c['event'], ['ground' => 'policy_spam']),
        'a replay' => static fn (array $c) => app(RemovesReplays::class)->remove($c['owner'], $c['event']),
        'a course file' => static fn (array $c) => app(DeletesCourseMaterials::class)->delete($c['owner'], $c['material']),
        'a resource' => static fn (array $c) => app(DeletesCommunityResources::class)->delete($c['owner'], $c['article']),
        'an article that becomes a link' => static fn (array $c) => app(UpdatesCommunityResources::class)->update($c['owner'], $c['article']->fresh(), ['type' => KnowiiResourceType::Tool->value]),
        'an article that is captured again' => static fn (array $c) => StorageFiles::capture($c['article'], 3),
        'a page with a new cover' => static fn (array $c) => ResourceImages::store($c['article']->resource->fresh(), StorageFiles::png(), null),
        'a new picture' => static fn (array $c) => app(UpdatesAvatars::class)->update($c['owner']->fresh(), ['file' => UploadedFile::fake()->image('b.png', 100, 100)]),
        'a picture that is taken away' => static fn (array $c) => app(UpdatesAvatars::class)->delete($c['owner']->fresh()),
        'an image that nobody uses' => static function (array $c): void {
            DB::table('uploads')->where('id', $c['image']->id)->update(['created_at' => now()->subDays(30)]);
            test()->artisan('uploads:prune')->execute();
        },
    ];
}

/**
 * The files that a row names, at the place that the row names
 *
 * @return list<string>
 */
function looseNamed(): array
{
    $named = [];
    foreach (['public', 'local', 'replays'] as $place) {
        $named = [...$named, ...array_keys(array_filter(StoredFiles::placesOf(Storage::disk($place)->allFiles()), static fn (string $at): bool => $at === $place))];
    }
    sort($named);

    return $named;
}

/**
 * @return list<string>
 */
function looseFiles(): array
{
    $files = StorageFiles::paths();
    sort($files);

    return $files;
}

/**
 * The rows that name a file
 */
function looseRows(): string
{
    $rows = array_map(static fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(static fn (object $row): array => array_diff_key((array) $row, ['created_at' => 0, 'updated_at' => 0]))->all(), ['uploads', 'course_materials', 'replays', 'resource_captures', 'community_resources', 'resources', 'users', 'communities']);

    return json_encode($rows, JSON_THROW_ON_ERROR);
}

/**
 * The request has no time for its files: as a process that stops right after the commit
 */
function looseNoTime(): void
{
    $time = new DeleteTime;
    (new ReflectionProperty($time, 'left'))->setValue($time, 0);
    app()->instance(DeleteTime::class, $time);
}

test('a delete writes the lines of its files with its rows, and the files go with it or a minute later', function (string $what, bool $isStopped) {
    $c = looseCommunity();
    $other = looseCommunity();
    $all = looseFiles();
    expect(looseNamed())->toBe($all);
    if ($isStopped) {
        looseNoTime();
    }

    looseDeletes()[$what]($c);

    // Each file has a row or a line, and never both
    $left = looseNamed();
    $loose = array_values(array_filter(looseFiles(), static fn (string $path): bool => array_any(['public', 'local', 'replays'], static fn (string $place): bool => LooseFiles::at($place, explode('/', $path)[0])($path))));
    expect(array_diff($all, $left))->not->toBe([])->and($loose)->toBe(array_values(array_diff(looseFiles(), $left)));
    $isStopped ? expect($loose)->not->toBe([]) : expect($loose)->toBe([]);

    // The pages that a stop left get their lines in the first run, and all files are gone after the second one
    foreach ([2, 4] as $minutes) {
        $this->travel($minutes)->minutes();
        $this->artisan('storage:settle')->assertSuccessful();
    }
    expect(looseFiles())->toBe($left = looseNamed())->and(LooseFile::query()->stillThere()->count())->toBe(0)->and(LooseFile::query()->count())->toBeGreaterThan(0);
    // The other community has all that it had
    foreach (['image', 'film', 'material', 'sheet'] as $kept) {
        expect($left)->toContain($other[$kept]->path);
    }

    // The place says it again after an hour, and the lines end
    $this->travel(70)->minutes();
    $this->artisan('storage:settle')->assertSuccessful();
    expect(LooseFile::query()->count())->toBe(0)->and(looseFiles())->toBe($left);
})->with(array_keys(looseDeletes()))->with(['with its request' => false, 'after a stop' => true]);

test('a delete whose lines cannot be written keeps its rows and its files', function (string $what) {
    $c = looseCommunity();
    $files = looseFiles();
    $rows = looseRows();
    $isOver = false;
    DB::beforeExecuting(static function (string $query) use (&$isOver): void {
        if (! $isOver && str_starts_with($query, 'insert into "loose_files"')) {
            $isOver = true;
            throw new RuntimeException('The database refuses the lines');
        }
    });

    try {
        looseDeletes()[$what]($c);
        $this->fail('The delete went on');
    } catch (Exception) {
        // The delete of a community has words of its own
    }

    // A new image that lost its row is gone again, and every other file is there
    expect($isOver)->toBeTrue()->and(looseRows())->toBe($rows)->and(array_diff($files, looseFiles()))->toBe([]);
})->with(array_diff(array_keys(looseDeletes()), ['an article that is captured again']));

test('the text of an article takes no file with it that is not an image of this article', function (string $name) {
    $c = looseCommunity();
    $other = looseCommunity();
    $files = looseFiles();
    $path = str_replace(['PATH', 'UP'], [$other['image']->path, str_replace('/', '\\', (string) $other['image']->path)], $name);
    $text = DB::table('resource_captures')->where('community_resource_id', $c['article']->id)->value('markdown');
    DB::table('resource_captures')->where('community_resource_id', $c['article']->id)->update(['markdown' => $text.' [a link](https://example.org/'.CommunityResourceFiles::imagesFolder($c['article']->cuid).'/'.$path.')']);

    StorageFiles::capture($c['article'], 1);

    // The two images of before went, and the new one came
    expect(array_diff($files, looseFiles()))->toHaveCount(2)->and(looseFiles())->toContain($other['image']->path)
        ->and(LooseFile::query()->pluck('path')->every(static fn (string $line): bool => preg_match('~\A[a-z0-9/.-]+\z~', $line) === 1))->toBeTrue()
        ->and(LooseFile::query()->stillThere()->count())->toBe(0);
})->with([
    'up with the signs of Windows' => ['..\\..\\..\\UP'],
    'up with both signs' => ['..\\../../PATH'],
    'the folder above' => ['..'],
    'a name that is too long' => [str_repeat('a', 300).'.webp'],
    'a name with other signs' => ["a\u{0}b%2e%2e.webp"],
]);

test('a new text of an article writes the lines of the images that it does not name any more', function () {
    $c = looseCommunity();
    $capture = ResourceCapture::query()->where('community_resource_id', $c['article']->id)->sole();
    preg_match_all('~community-resources/[^)]+~', $capture->markdown, $images);
    looseNoTime();

    // Without a capture around it: a process that is stopped right after the new text
    $capture->update(['markdown' => str_replace($images[0][0], 'gone', $capture->markdown)]);

    expect($images[0])->toHaveCount(2)->and(LooseFile::query()->pluck('path')->all())->toBe([$images[0][0]]);
});

test('a path that leads somewhere else is taken nowhere', function (string $path) {
    $c = looseCommunity();
    $files = looseFiles();
    $path = str_replace('PATH', (string) $c['image']->path, $path);

    expect(placeTake('public', $path))->toBe('This path can lead to another file')->and(looseFiles())->toBe($files);
})->with([
    'up' => ['avatars/a/../../PATH'], 'up with the signs of Windows' => ['avatars/a\\..\\..\\PATH'], 'the same folder' => ['./PATH'],
    'an empty part' => ['/PATH'], 'nothing' => [''],
]);

test('a line that is written again begins again', function () {
    $this->freezeSecond();
    LooseFile::query()->create(['place' => 'public', 'path' => 'avatars/a/', 'state' => LooseFile::GOING, 'gone_at' => now(), 'tries' => 3, 'problem' => 'The disk refused', 'next_try_at' => now()->addHour()]);
    looseNoTime();

    LooseFiles::going(['public' => ['avatars/a/']]);

    $line = LooseFile::query()->sole();
    expect([$line->gone_at, $line->tries, $line->problem, $line->next_try_at->timestamp])->toBe([null, 0, null, now()->addMinute()->timestamp]);
});

test('a delete writes the lines of very many files', function () {
    looseNoTime();
    LooseFiles::going(['local' => array_map(static fn (int $number): string => "course-materials/a/{$number}/b.pdf", range(1, 9000))]);

    expect(LooseFile::query()->count())->toBe(9000);
});

test('an error after the commit is no error of the delete, and the files go later', function (string $query) {
    $c = looseCommunity();
    $isOver = false;
    DB::beforeExecuting(static function (string $sql) use ($query, &$isOver): void {
        if (! $isOver && preg_match($query, $sql) === 1) {
            $isOver = true;
            throw new RuntimeException('The database went away');
        }
    });

    app(DeletesCommunities::class)->delete($c['owner'], $c['community']);

    // The picture of the owner is one
    expect($isOver)->toBeTrue()->and(count(looseFiles()))->toBeGreaterThan(1);
    foreach ([2, 4] as $minutes) {
        $this->travel($minutes)->minutes();
        $this->artisan('storage:settle')->assertSuccessful();
    }
    expect(looseFiles())->toBe(looseNamed())->toHaveCount(1);
})->with(['the question about the rows' => '/with paths as/i', 'the question about the pages' => '/^select "id" from "resources" where .*not exists/']);

test('a community writes one line for each place of its own files, and none for a link that was never opened', function () {
    [$c, $other] = [looseCommunity(), looseCommunity()];
    DB::table('replays')->where('id', $other['film']->id)->update(['disk' => 'elsewhere']);
    DB::table('community_resources')->where('id', $c['article']->id)->update(['capture_status' => 'skipped', 'captured_images_disk' => null, 'captured_images_bytes' => 0]);
    [$community, $page] = [$c['community']->cuid, $c['article']->resource->cuid];

    app(DeletesCommunities::class)->delete($c['owner'], $c['community']);

    expect(LooseFile::query()->orderBy('path')->get()->map(static fn (LooseFile $line): string => $line->place.' '.$line->path)->all())
        ->toBe(["local course-materials/{$community}/", "replays films/{$community}/", "public resources/{$page}/", "public uploads/{$community}/"]);
});

test('a refusal at one place says nothing about the same path at another', function () {
    $path = 'avatars/a/b.webp';
    Storage::disk('local')->put($path, 'x');
    $disk = Mockery::mock(Storage::disk('public'))->makePartial();
    $disk->shouldReceive('delete')->andReturnFalse();
    Storage::set('public', $disk);

    LooseFiles::going(['local' => [$path], 'public' => [$path]]);

    expect(LooseFile::query()->stillThere()->pluck('place')->all())->toBe(['public']);
    LooseFile::query()->where('place', 'local')->delete();
    expect(LooseFiles::at('public', 'avatars')($path))->toBeTrue()->and(LooseFiles::at('local', 'avatars')($path))->toBeFalse();
});

test('the example of the operator is a file with a reason', function () {
    foreach (['a' => null, 'b' => 'The disk refused'] as $name => $problem) {
        LooseFile::query()->create(['place' => 'public', 'path' => "avatars/{$name}/", 'state' => LooseFile::GOING, 'problem' => $problem, 'next_try_at' => now(), 'created_at' => now()->subDays(2)]);
    }

    expect(LooseFiles::problems())->toHaveCount(1)->and(LooseFiles::problems()[0])->toStartWith('2 deleted files or folders are still at the place "public", for example avatars/b/')->toContain('The last try said: The disk refused. It is tried again each hour.')
        ->and(StorageCheck::applies())->toBeTrue();
});

test('the folder of a page is taken at the places of its cover and of its icon', function () {
    $page = (new Resource)->forceFill(['cuid' => 'a', 'cover_image_disk' => 'garden', 'favicon_disk' => 'vault']);

    expect(array_keys(ResourceImages::folders($page)))->toEqualCanonicalizing(['garden', 'vault', 'public']);
});

test('a folder that nobody can open keeps no file beside it', function () {
    foreach (['10', '11', '12'] as $month) {
        Storage::disk('public')->put("uploads/a/2026/{$month}/b.webp", 'x');
    }
    $closed = Storage::disk('public')->path('uploads/a/2026/11');
    chmod($closed, 0);
    try {
        expect(placeTake('public', 'uploads/a/'))->toBeString();
    } finally {
        chmod($closed, 0755);
    }

    expect(looseFiles())->toBe(['uploads/a/2026/11/b.webp']);
})->skip(fn (): bool => posix_geteuid() === 0, 'The user root can read each folder');

test('the comparison leaves out a file that has a line, also when its row goes in the middle', function () {
    $c = looseCommunity();
    $this->travel(2)->days();
    looseNoTime();
    $isOver = false;
    DB::listen(static function (QueryExecuted $query) use ($c, &$isOver): void {
        // The list of the course files is read, and their rows are not
        if (! $isOver && str_starts_with($query->sql, 'select "path", "size_bytes", "created_at" from "course_materials"') === false && str_contains($query->sql, 'from "loose_files"') && in_array('course-materials/'.$c['community']->cuid.'/%', $query->bindings, true)) {
            $isOver = true;
            app(DeletesCourseMaterials::class)->delete($c['owner'], $c['material']);
        }
    });

    $found = app(ComparesStorage::class)->compare();

    expect($isOver)->toBeTrue()->and($found)->toBe(['missing_files' => 0, 'files_without_row' => 0, 'other_sizes' => 0]);
    Storage::disk('local')->assertExists((string) $c['material']->path);
    // An older image of an article that still waits is no other size of its folder
    $waits = CommunityResourceFiles::imagesFolder($c['article']->cuid).'/older.webp';
    Storage::disk('public')->put($waits, 'x');
    LooseFile::query()->create(['place' => 'public', 'path' => $waits, 'state' => LooseFile::GOING, 'next_try_at' => now()]);
    $this->travel(2)->days();
    // And in the next night
    expect(app(ComparesStorage::class)->compare())->toBe(['missing_files' => 0, 'files_without_row' => 0, 'other_sizes' => 0]);
});

test('the health check names each folder of the public disk that is not one of ours', function () {
    foreach (['uploads', 'avatars', 'resources', 'community-resources', 'lost+found', '.cache'] as $folder) {
        Storage::disk('public')->makeDirectory($folder);
    }
    expect(StorageCheck::applies())->toBeFalse()->and(StorageCheck::problem())->toBeNull();

    Storage::disk('public')->makeDirectory('old');
    expect(StorageCheck::applies())->toBeTrue()->and(StorageCheck::problem())->toBe('The folder storage/app/public has a folder that the instance does not use: old. Move it out of there.');
    Storage::disk('public')->makeDirectory('backup');
    expect(StorageCheck::problem())->toBe('The folder storage/app/public has folders that the instance does not use: backup, old. Move them out of there.');

    // A folder without its list hides no other problem
    $root = Storage::disk('public')->path('');
    chmod($root, 0);
    try {
        LooseFile::query()->create(['place' => 'public', 'path' => 'avatars/a/', 'state' => LooseFile::GOING, 'next_try_at' => now(), 'created_at' => now()->subDays(2)]);
        expect(StorageCheck::applies())->toBeTrue()->and(StorageCheck::problem())->toContain('1 deleted file or folder is still at the place "public"', 'The folder storage/app/public does not give its list');
    } finally {
        chmod($root, 0755);
    }
});

test('each table with a file is known, and each cascade that empties one has a delete that knows its files', function () {
    // A table with a file, and the tables whose delete takes its rows along: the class that writes the lines before
    $known = [
        'uploads' => ['communities' => 'ContentFiles::ofCommunity'],
        'course_materials' => ['communities' => 'ContentFiles::ofCommunity', 'spaces' => 'ContentFiles::ofSpace', 'pages' => 'ContentFiles::ofPage'],
        'replays' => ['communities' => 'ContentFiles::ofCommunity', 'events' => 'ContentFiles::ofEvent'],
        'community_resources' => ['communities' => 'ContentFiles::ofCommunity', 'spaces' => 'ContentFiles::ofSpace', 'resources' => 'UnusedPages: only a page that no community shares'],
        'resource_captures' => ['community_resources' => 'the event of the model CommunityResource'],
        'resources' => [],
        'users' => [],
    ];
    $tables = array_values(array_unique(array_map(static fn (object $column): string => $column->table_name, DB::select(<<<'SQL'
        select table_name from information_schema.columns where table_schema = current_schema() and table_name <> 'loose_files'
            and (column_name ~ '(^|_)disk$' or (table_name = 'resource_captures' and column_name = 'markdown'))
        SQL))));
    expect($tables)->toEqualCanonicalizing(array_keys($known));

    foreach ($known as $table => $deletes) {
        $cascades = array_values(array_unique(array_map(static fn (object $key): string => $key->parent, DB::select("select confrelid::regclass::text as parent from pg_constraint where contype = 'f' and confdeltype = 'c' and conrelid = ?::regclass", [$table]))));
        expect($cascades)->toEqualCanonicalizing(array_keys($deletes), "A delete takes rows of {$table} along: write the lines of their files in its transaction, after its row (ContentFiles, LooseFiles::going), and name it here.");
    }
});
