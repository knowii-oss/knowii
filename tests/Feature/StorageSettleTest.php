<?php

use App\ApiRoutes;
use App\Contracts\Communities\DeletesCommunities;
use App\Contracts\Files\SettlesFiles;
use App\Contracts\Pages\DeletesPages;
use App\Contracts\Posts\UpdatesPosts;
use App\Contracts\Resources\CreatesCommunityResources;
use App\Contracts\Resources\DeletesCommunityResources;
use App\Contracts\Resources\UpdatesCommunityResources;
use App\Contracts\Spaces\DeletesSpaces;
use App\Contracts\Users\UpdatesAvatars;
use App\Enums\KnowiiResourceType;
use App\Enums\KnowiiSpaceType;
use App\Models\CommunityResource;
use App\Models\LooseFile;
use App\Models\Post;
use App\Models\Resource;
use App\Models\ResourceCapture;
use App\Models\Upload;
use App\Models\User;
use App\Support\AdvisoryLocks;
use App\Support\ArticleImages;
use App\Support\CommunityResourceFiles;
use App\Support\ContentFiles;
use App\Support\Files\DeleteTime;
use App\Support\Files\FilePlaces;
use App\Support\Files\LooseFiles;
use App\Support\Files\PlaceFolder;
use App\Support\Files\StorageCheck;
use App\Support\ResourceImages;
use App\Support\UnusedPages;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Jetstream\Contracts\DeletesUsers;
use Tests\OtherDisk;
use Tests\StorageFiles;

/*
 * What stays after a delete (#1943, ADR 0100): `storage:settle` takes the files whose request could not, also after a process that was
 * killed and a disk that was away. The disks here are real folders, and the other place is on a real second disk.
 */

beforeEach(function () {
    foreach (['public', 'local', 'replays'] as $disk) {
        Storage::fake($disk);
    }
});

afterEach(fn () => OtherDisk::clean());

test('a process that is killed in a delete leaves the row with its files, or a line for each file', function (string $at) {
    withoutTestTransaction(function () use ($at): void {
        $c = communityWithMembers();
        $course = StorageFiles::space($c['community'], KnowiiSpaceType::Course);
        [$one, $other] = [StorageFiles::material($c['owner'], $course), StorageFiles::material($c['owner'], $course)];
        $files = StorageFiles::paths();

        $child = pcntl_fork();
        if ($child === 0) {
            try {
                // The connection of the test stays open: it belongs to the first process
                $pdo = DB::connection()->getPdo();
                DB::connection()->setPdo(null)->setReadPdo(null);
                DB::reconnect();
                // The one of the tests runs what is for "after the commit" before it
                DB::connection()->setTransactionManager(new DatabaseTransactionsManager);
                $end = static fn (): bool => posix_kill(getmypid(), SIGKILL);
                match ($at) {
                    'before the commit' => DB::listen(static fn (QueryExecuted $query) => str_starts_with($query->sql, 'insert into "loose_files"') ? $end() : null),
                    'after the commit' => DB::beforeExecuting(static fn (string $query) => str_contains($query, 'WITH paths AS') ? $end() : null),
                    'after the files' => DB::beforeExecuting(static fn (string $query) => str_starts_with($query, 'update "loose_files" set "gone_at"') ? $end() : null),
                };
                app(DeletesSpaces::class)->delete($c['owner'], $course);
            } finally {
                posix_kill(getmypid(), SIGKILL);
            }
        }
        pcntl_waitpid($child, $status);
        expect(pcntl_wifsignaled($status))->toBeTrue();

        $lines = LooseFile::query()->stillThere()->orderBy('path')->pluck('path')->all();
        if ($at === 'before the commit') {
            expect($lines)->toBe([])->and(StorageFiles::paths())->toBe($files)->and($one->fresh())->not->toBeNull();

            return;
        }
        $folders = [dirname((string) $one->path).'/', dirname((string) $other->path).'/'];
        sort($folders);
        expect($one->fresh())->toBeNull()->and($lines)->toBe($folders)->and(StorageFiles::paths())->toBe($at === 'after the commit' ? $files : []);

        // A minute later, and not before: the process that wrote the lines can still be at work
        $this->artisan('storage:settle')->expectsOutput('Deleted: 0 files or folders, and 0 web pages that no community shares. Still to go: 2.')->assertSuccessful();
        $this->travel(2)->minutes();
        $this->artisan('storage:settle')->expectsOutput('Deleted: 2 files or folders, and 0 web pages that no community shares. Still to go: 0.')->assertSuccessful();
        expect(StorageFiles::paths())->toBe([]);
    });
})->with(['before the commit', 'after the commit', 'after the files']);

test('a community with many files has a line for each folder, and a folder that took too long goes on later', function () {
    $c = communityWithMembers();
    $folder = "uploads/{$c['community']->cuid}/";
    foreach (range(1, 60) as $i) {
        Storage::disk('public')->put($folder."2026/12/a{$i}.webp", 'x');
    }
    expect(FilePlaces::take('public', [$folder], 0))->toBe([])->and(FilePlaces::take('public', [$folder.'2026/12/a1.webp'], 0))->toBe([])
        ->and(PlaceFolder::of('public', Storage::disk('public')->path(''))?->empty(rtrim($folder, '/'), 0, false))->toBeFalse()->and(StorageFiles::paths())->toHaveCount(60);

    // The request has no time for its files
    $time = new DeleteTime;
    (new ReflectionProperty($time, 'left'))->setValue($time, 0);
    app()->instance(DeleteTime::class, $time);
    app(DeletesCommunities::class)->delete($c['owner'], $c['community']);
    expect(LooseFile::query()->orderBy('path')->pluck('path')->all())->toBe(["course-materials/{$c['community']->cuid}/", "films/{$c['community']->cuid}/", $folder])
        ->and(StorageFiles::paths())->toHaveCount(60);

    // No time is no try, and no problem
    expect(LooseFiles::take('public', [$folder], LooseFiles::in(0)))->toBe(0)->and(LooseFile::query()->sum('tries'))->toBe(0);
    expect(LooseFiles::take('public', [$folder], LooseFiles::in(5)))->toBe(1)->and(StorageFiles::paths())->toBe([]);
});

test('the lines of many files come and go with few questions', function () {
    $paths = array_map(static fn (int $i): string => "uploads/a/2026/12/{$i}.webp", range(1, 1200));
    array_map(static fn (string $path): bool => Storage::disk('public')->put($path, 'x'), $paths);
    DB::enableQueryLog();

    DB::transaction(static fn () => LooseFiles::going(['public' => $paths]));

    expect(count(DB::getQueryLog()))->toBeLessThan(15)->and(StorageFiles::paths())->toBe([])->and(LooseFile::query()->whereNotNull('gone_at')->count())->toBe(1200);
});

test('one request has one time for all its files', function () {
    $ends = [];
    $time = app(DeleteTime::class);
    $time->run(static function (int $end) use (&$ends, $time): void {
        $ends[] = $end - hrtime(true);
        // The files of a page, in the time of the pages
        $time->run(static function (int $inner) use (&$ends, $end): void {
            $ends[] = $inner - $end;
        });
        usleep(30_000);
    });
    app(DeleteTime::class)->run(static function (int $end) use (&$ends): void {
        $ends[] = $end - hrtime(true);
    });

    expect($ends[0])->toBeGreaterThan(4_900_000_000)->toBeLessThanOrEqual(5_000_000_000)->and($ends[1])->toBe(0)->and($ends[2])->toBeLessThanOrEqual(4_970_000_000);
    app()->forgetScopedInstances();
    expect(app(DeleteTime::class))->not->toBe($time);
});

test('the files of a disk that is away for a day go when it is back, and the operator reads about them', function () {
    OtherDisk::open();
    $c = communityWithMembers();
    $course = StorageFiles::space($c['community'], KnowiiSpaceType::Course);
    DB::table('communities')->where('id', $c['community']->id)->update(['course_files_place' => 'disk2']);
    [$file, $kept] = [StorageFiles::material($c['owner'], $course), StorageFiles::material($c['owner'], $course)];
    OtherDisk::goAway();
    Log::spy();

    $this->actingAs($c['owner'])->deleteJson(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_MATERIAL, [ApiRoutes::PARAM_COMMUNITY => $c['community']->cuid, ApiRoutes::PARAM_SPACE => $course->cuid, ApiRoutes::PARAM_MATERIAL => $file->cuid]))->assertNoContent();

    Log::shouldHaveReceived('error')->withArgs(static fn (string $message, array $context): bool => $message === 'A place of files is closed' && $context['place'] === 'disk2')->once();
    $this->travel(10)->minutes();
    $this->artisan('storage:settle')->expectsOutput('Deleted: 0 files or folders, and 0 web pages that no community shares. Still to go: 1.')->assertSuccessful();
    expect(LooseFile::query()->sole()->tries)->toBe(0)->and((string) StorageCheck::problem())->not->toContain('deleted file');
    $this->travel(23)->hours();
    expect((string) StorageCheck::problem())->not->toContain('deleted file');
    $this->travel(1)->hours();
    $this->artisan('storage:settle')->assertSuccessful();
    expect(StorageCheck::applies())->toBeTrue()->and(StorageCheck::problem())->toContain('1 deleted file or folder is still at the place "disk2", for example '.dirname((string) $file->path).'/ since ', 'Nothing to do when the place is open and the scheduler runs');

    expect(OtherDisk::comeBack())->toBe([]);
    $this->artisan('storage:settle')->expectsOutput('Deleted: 1 files or folders, and 0 web pages that no community shares. Still to go: 0.')->assertSuccessful();
    expect(OtherDisk::root().'/'.$file->path)->not->toBeFile()->and(OtherDisk::root().'/'.$kept->path)->toBeFile()->and(StorageCheck::problem())->not->toContain('deleted file');
});

test('an account goes while its files are at a place that is closed, and they go when it opens', function () {
    OtherDisk::open();
    $c = communityWithMembers();
    DB::table('communities')->where('id', $c['community']->id)->update(['course_files_place' => 'disk2']);
    $file = StorageFiles::material($c['owner'], StorageFiles::space($c['community'], KnowiiSpaceType::Course));
    OtherDisk::goAway();

    app(DeletesUsers::class)->delete($c['owner']->fresh());

    expect(User::query()->whereKey($c['owner']->id)->exists())->toBeFalse()
        ->and(LooseFile::query()->stillThere()->sole()->only(['place', 'path']))->toBe(['place' => 'disk2', 'path' => "course-materials/{$c['community']->cuid}/"]);
    OtherDisk::comeBack();
    $this->travel(2)->minutes();
    $this->artisan('storage:settle')->assertSuccessful();
    expect(OtherDisk::root().'/'.$file->path)->not->toBeFile();
});

test('a copy of the instance deletes nothing at a place of the first one', function () {
    OtherDisk::open();
    file_put_contents(OtherDisk::root().'/a.pdf', 'x');
    LooseFile::query()->create(['place' => 'disk2', 'path' => 'a.pdf', 'state' => LooseFile::GOING, 'next_try_at' => now()]);
    config()->set('app.url', 'https://copy.example.org');

    $this->artisan('storage:settle')->expectsOutput('Deleted: 0 files or folders, and 0 web pages that no community shares. Still to go: 1.')->assertSuccessful();

    expect(OtherDisk::root().'/a.pdf')->toBeFile()->and(LooseFile::query()->sole()->tries)->toBe(0);
});

test('a file or a folder whose row is there stays, and its line goes', function () {
    // An older database came back: a line and a row for one path
    $c = communityWithMembers();
    $course = StorageFiles::space($c['community'], KnowiiSpaceType::Course);
    $article = StorageFiles::article(StorageFiles::space($c['community'], KnowiiSpaceType::Resources));
    ResourceImages::store($article->resource, StorageFiles::png(), StorageFiles::png());
    app(UpdatesAvatars::class)->update($c['owner'], ['file' => UploadedFile::fake()->image('a.png', 100, 100)]);
    StorageFiles::image($c['member'], $c['community']);
    StorageFiles::film(StorageFiles::event($c['community']));
    $material = StorageFiles::material($c['owner'], $course);
    $files = StorageFiles::paths();
    $lines = ['public' => [], 'local' => [], 'replays' => []];
    foreach (array_keys($lines) as $place) {
        $lines[$place] = Storage::disk($place)->allFiles();
    }
    $lines['public'] = [...$lines['public'], "uploads/{$c['community']->cuid}/", "community-resources/{$article->cuid}/", "resources/{$article->resource->cuid}/", "avatars/{$c['owner']->cuid}/"];
    $lines['local'] = [...$lines['local'], "course-materials/{$c['community']->cuid}/", dirname((string) $material->path).'/'];
    $lines['replays'][] = "films/{$c['community']->cuid}/";
    expect($files)->toHaveCount(10);
    Log::spy();

    LooseFiles::going($lines);

    expect(StorageFiles::paths())->toBe($files)->and(LooseFile::query()->count())->toBe(0);
    Log::shouldHaveReceived('error')->withArgs(static fn (string $message, array $context = []): bool => $message === 'A file that had to go has a row, so it stays' && $context['files'] > 0)->times(3);
});

test('a file that its row names at another place goes only when the other one is there', function (string $there, bool $isGone, string $problem) {
    OtherDisk::open();
    $c = communityWithMembers();
    $file = StorageFiles::material($c['owner'], StorageFiles::space($c['community'], KnowiiSpaceType::Course));
    $path = (string) $file->path;
    $file->update(['disk' => 'disk2']);
    if ($there !== 'nothing') {
        mkdir(dirname(OtherDisk::root().'/'.$path), 0755, true);
        file_put_contents(OtherDisk::root().'/'.$path, $there === 'the same' ? Storage::disk('local')->get($path) : 'a part');
    }
    if ($there === 'a closed place') {
        OtherDisk::goAway();
    }

    LooseFiles::going(['local' => [$path]]);

    $line = LooseFile::query()->sole();
    expect(Storage::disk('local')->exists($path))->toBe(! $isGone)->and($line->gone_at !== null)->toBe($isGone)->and((string) $line->problem)->toContain($problem);
    $this->travel(61)->minutes();
    $this->artisan('storage:settle')->assertSuccessful();
    expect(LooseFile::query()->count())->toBe($isGone ? 0 : 1);
})->with([
    'the same file' => ['the same', true, ''],
    'no file' => ['nothing', false, 'The database says that this file is at the place "disk2", and it is not there with the same size. This copy stays: it can be the only good one.'],
    'a part of the file' => ['a part', false, 'is not there with the same size'],
    'a place that is closed' => ['a closed place', false, 'This copy stays until the other one is there for sure. The place "disk2" is closed'],
]);

test('a file that its place refuses comes back after 1, 5 and 30 minutes, then each hour', function () {
    Storage::disk('public')->put('avatars/a/b.webp', 'x');
    $disk = Mockery::mock(Storage::disk('public'))->makePartial();
    $disk->shouldReceive('delete')->andReturnFalse();
    Storage::set('public', $disk);
    $this->freezeSecond();
    LooseFiles::going(['public' => ['avatars/a/b.webp']]);

    $waits = [];
    foreach (range(1, 6) as $try) {
        $line = LooseFile::query()->sole();
        expect($line->tries)->toBe($try)->and($line->problem)->toBe('The disk refused')->and($line->gone_at)->toBeNull();
        $waits[] = (int) now()->diffInMinutes($line->next_try_at);
        // The operator reads it from the fourth try on
        $try < 4 ? expect(StorageCheck::problem())->toBeNull() : expect(StorageCheck::problem())->toContain('avatars/a/b.webp', 'The last try said: The disk refused');
        $this->travelTo($line->next_try_at);
        $this->artisan('storage:settle')->assertSuccessful();
    }

    expect($waits)->toBe([1, 5, 30, 60, 60, 60]);
});

test('a slow place that refuses leaves each other place its part of the time', function () {
    $slow = Mockery::mock(Storage::disk('public'))->makePartial();
    $slow->shouldReceive('delete')->andReturnUsing(static function (): bool {
        usleep(20_000);

        return false;
    });
    Storage::set('public', $slow);
    $lines = array_map(static fn (int $number): array => ['public', "avatars/a/{$number}.webp"], range(1, 200));
    foreach ([...$lines, ['local', 'course-materials/a/b/c.pdf'], ['replays', 'films/a/b.mp4']] as [$place, $path]) {
        Storage::disk($place)->put($path, 'x');
        LooseFile::query()->create(['place' => $place, 'path' => $path, 'state' => LooseFile::GOING, 'next_try_at' => now()->subMinute()]);
    }

    $result = app(SettlesFiles::class)->settle(2);

    // The slow one asked for a part of its files, and what it did not ask is for the next run
    $tried = LooseFile::query()->where('place', 'public')->where('tries', 1)->count();
    expect($result['gone'])->toBe(2)->and($tried)->toBeGreaterThan(10)->toBeLessThan(150)
        ->and(LooseFile::query()->where('place', 'public')->where('tries', 0)->where('next_try_at', '<=', now())->count())->toBe(200 - $tried);
});

test('an error of the pages or of one place leaves the others their run', function () {
    foreach (['local', 'public'] as $place) {
        Storage::disk($place)->put('avatars/a/b.webp', 'x');
        LooseFile::query()->create(['place' => $place, 'path' => 'avatars/a/', 'state' => LooseFile::GOING, 'next_try_at' => now()]);
    }
    $errors = ['/^select "id" from "resources" where .*not exists/', '/with paths as/i'];
    DB::beforeExecuting(static function (string $sql) use (&$errors): void {
        foreach ($errors as $number => $query) {
            if (preg_match($query, $sql) === 1) {
                unset($errors[$number]);
                throw new RuntimeException('The database went away');
            }
        }
    });

    $this->artisan('storage:settle')->expectsOutput('Deleted: 1 files or folders, and 0 web pages that no community shares. Still to go: 1.')->assertSuccessful();

    expect($errors)->toBe([]);
});

test('a line that begins again during the second look stays, and each statement takes its locks in one order', function () {
    foreach (['a', 'b'] as $name) {
        LooseFile::query()->create(['place' => 'public', 'path' => "avatars/{$name}/b.webp", 'state' => LooseFile::GOING, 'gone_at' => now()->subHour(), 'next_try_at' => now()->subMinute()]);
    }
    $disk = Mockery::mock(Storage::disk('public'))->makePartial();
    $disk->shouldReceive('delete')->andReturnUsing(static function (string $path): bool {
        if ($path === 'avatars/b/b.webp') {
            // Another delete of the same file, at this moment
            DB::table('loose_files')->where('path', $path)->update(['gone_at' => null]);
        }

        return true;
    });
    Storage::set('public', $disk);
    $changes = [];
    DB::listen(static function (QueryExecuted $query) use (&$changes): void {
        if (preg_match('/^(delete from|update) "loose_files" (?!set "gone_at" = \? where "path")/', $query->sql) === 1) {
            $changes[] = $query->sql;
        }
    });

    $this->artisan('storage:settle')->assertSuccessful();

    expect(LooseFile::query()->pluck('path')->all())->toBe(['avatars/b/b.webp']);
    // The first one has its locks from the statement before it
    expect($changes)->toHaveCount(3)->and(array_slice($changes, 1))->each->toContain('order by "place" asc, "path" asc for update');
});

test('a folder that an operator moved with a link says who deletes it, and nothing is forgotten', function (string $link) {
    $public = rtrim(Storage::disk('public')->path(''), '/');
    $moved = $public.'/../moved';
    File::ensureDirectoryExists($moved.'/12');
    File::put($moved.'/12/a.webp', 'x');
    File::ensureDirectoryExists(dirname($public.'/'.$link));
    symlink($moved, $public.'/'.$link);
    Storage::disk('public')->put('uploads/a/2025/b.webp', 'x');
    if (! is_link($public.'/uploads/a')) {
        // What is no link goes
        $isThere = static fn (): bool => is_file($public.'/uploads/a/2025/b.webp');
    }
    try {
        LooseFiles::going(['public' => ['uploads/a/']]);

        expect((string) LooseFile::query()->stillThere()->sole()->problem)->toEndWith($link.' is a link to a folder. Delete that folder by hand, then the link')
            ->and(is_file($moved.'/12/a.webp'))->toBeTrue()->and(is_link($public.'/'.$link))->toBeTrue()
            ->and(isset($isThere) && $isThere())->toBeFalse();

        File::deleteDirectory($moved);
        unlink($public.'/'.$link);
        $this->travel(2)->minutes();
        $this->artisan('storage:settle')->assertSuccessful();
        expect(LooseFile::query()->stillThere()->count())->toBe(0)->and(is_dir($public.'/uploads/a'))->toBeFalse();
    } finally {
        File::deleteDirectory($moved);
    }
})->with(['the folder of a year' => ['uploads/a/2026'], 'the folder of a community' => ['uploads/a']]);

test('"it is gone" is no answer of a folder that nobody can open', function () {
    Storage::disk('public')->put('avatars/a/b.webp', 'x');
    $folder = Storage::disk('public')->path('avatars/a');
    chmod($folder, 0);
    try {
        LooseFiles::going(['public' => ['avatars/a/b.webp']]);
    } finally {
        chmod($folder, 0755);
    }

    expect(LooseFile::query()->sole()->only(['gone_at', 'problem']))->toBe(['gone_at' => null, 'problem' => 'The disk does not say that it is gone']);
    $this->travel(2)->minutes();
    $this->artisan('storage:settle')->assertSuccessful();
    Storage::disk('public')->assertMissing('avatars/a/b.webp');
})->skip(fn (): bool => posix_geteuid() === 0, 'The user root can open each folder');

test('a file that a write brings back within the hour goes at the second look', function () {
    Storage::disk('public')->put('avatars/a/b.webp', 'x');
    LooseFiles::going(['public' => ['avatars/a/']]);
    Storage::disk('public')->assertMissing('avatars/a/b.webp');
    // A writer that began before the delete ends after it
    Storage::disk('public')->put('avatars/a/b.webp', 'x');
    $this->travel(59)->minutes();
    $this->artisan('storage:settle')->assertSuccessful();
    Storage::disk('public')->assertExists('avatars/a/b.webp');

    // The disk refuses at the second look: it is still there, and the line says so
    $public = Storage::disk('public');
    $disk = Mockery::mock($public)->makePartial();
    $disk->shouldReceive('deleteDirectory')->andReturnFalse();
    Storage::set('public', $disk);
    $this->travel(2)->minutes();
    chmod($public->path('avatars/a'), 0555);
    try {
        $this->artisan('storage:settle')->assertSuccessful();
    } finally {
        chmod($public->path('avatars/a'), 0755);
    }
    expect(LooseFile::query()->stillThere()->sole()->problem)->toBe('The disk refused');

    Storage::set('public', $public);
    $this->travel(2)->minutes();
    $this->artisan('storage:settle')->assertSuccessful();
    Storage::disk('public')->assertMissing('avatars/a/b.webp');
    expect(LooseFile::query()->stillThere()->count())->toBe(0)->and(LooseFile::query()->count())->toBe(1);
    $this->travel(61)->minutes();
    $this->artisan('storage:settle')->assertSuccessful();
    expect(LooseFile::query()->count())->toBe(0);
});

test('the lines of a place that left the settings wait, and the ones of files that are gone end', function () {
    $line = static fn (string $path, ?string $goneAt, string $place = 'left'): LooseFile => LooseFile::query()->create(['place' => $place, 'path' => $path, 'state' => LooseFile::GOING, 'gone_at' => $goneAt, 'next_try_at' => now()]);
    $waits = $line('films/a/', null);
    $line('films/b/', now()->subHour()->toDateTimeString());
    // A disk of the settings that is away says it again when it is back
    OtherDisk::open();
    OtherDisk::goAway();
    $away = $line('films/c/', now()->subHour()->toDateTimeString(), 'disk2');
    // Somebody adds this file now
    $new = LooseFile::query()->create(['place' => 'public', 'path' => 'avatars/a/b.webp', 'state' => LooseFile::NEW, 'next_try_at' => now()]);
    Storage::disk('public')->put('avatars/a/b.webp', 'x');

    $this->artisan('storage:settle')->assertSuccessful();

    expect(LooseFile::query()->orderBy('id')->pluck('id')->all())->toBe([$waits->id, $away->id, $new->id]);
    Storage::disk('public')->assertExists('avatars/a/b.webp');
});

test('two runs at the same moment do not take the same lines', function () {
    withoutTestTransaction(function (): void {
        Storage::disk('public')->put('avatars/a/b.webp', 'x');
        LooseFile::query()->create(['place' => 'public', 'path' => 'avatars/a/', 'state' => LooseFile::GOING, 'next_try_at' => now()->subMinute()]);
        config(['database.connections.other_run' => config('database.connections.'.config('database.default'))]);
        $other = DB::connection('other_run');
        $other->beginTransaction();
        try {
            // The first run has the line, and has not taken the file yet
            $other->table('loose_files')->lockForUpdate()->get();
            $this->artisan('storage:settle')->expectsOutput('Deleted: 0 files or folders, and 0 web pages that no community shares. Still to go: 1.')->assertSuccessful();
            $other->table('loose_files')->update(['next_try_at' => now()->addMinutes(5)]);
            $other->commit();
            $this->artisan('storage:settle')->expectsOutput('Deleted: 0 files or folders, and 0 web pages that no community shares. Still to go: 1.')->assertSuccessful();
        } finally {
            DB::purge('other_run');
        }
        Storage::disk('public')->assertExists('avatars/a/b.webp');

        // It was killed: its line comes back by itself
        $this->travel(6)->minutes();
        $this->artisan('storage:settle')->expectsOutput('Deleted: 1 files or folders, and 0 web pages that no community shares. Still to go: 0.')->assertSuccessful();
    });
});

test('a post that takes an old image at the moment of uploads:prune keeps it, or does not find it', function (bool $isPostFirst) {
    withoutTestTransaction(function () use ($isPostFirst): void {
        $c = communityWithMembers();
        $space = StorageFiles::space($c['community'], KnowiiSpaceType::Discussion);
        $image = StorageFiles::image($c['member'], $c['community']);
        $image->forceFill(['created_at' => now()->subDays(30)])->save();
        $body = "![A]({$image->url()})";
        $post = Post::factory()->create(['community_id' => $c['community']->id, 'space_id' => $space->id, 'author_id' => $c['member']->id, 'body' => $body]);
        $write = static function () use ($post, $body): void {
            $post->newQuery()->findOrFail($post->id)->syncUploadUsages($body);
        };
        $prune = function (): void {
            $this->artisan('uploads:prune')->execute();
        };

        $isPostFirst ? changesAtTheSameMoment($write, $prune, '/from "uploads" .* for update$/') : changesAtTheSameMoment($prune, $write, '/from "uploads" .* for key share$/');

        expect(Upload::query()->count())->toBe($isPostFirst ? 1 : 0)->and(DB::table('upload_usages')->count())->toBe($isPostFirst ? 1 : 0)->and(StorageFiles::paths())->toHaveCount($isPostFirst ? 3 : 0);
    });
})->with(['the post is first' => true, 'the image goes first' => false]);

test('a change of a post never leaves its images without a use for a moment', function () {
    $c = communityWithMembers();
    $space = StorageFiles::space($c['community'], KnowiiSpaceType::Discussion);
    $post = Post::factory()->create(['community_id' => $c['community']->id, 'space_id' => $space->id, 'author_id' => $c['owner']->id, 'body' => 'b']);
    [$outside, $levels] = [DB::transactionLevel(), []];
    DB::listen(static function (QueryExecuted $query) use (&$levels): void {
        if (str_starts_with($query->sql, 'delete from "upload_usages"')) {
            $levels[] = DB::transactionLevel();
        }
    });

    app(UpdatesPosts::class)->update($c['owner'], $post, ['body' => 'c']);

    expect($levels)->toBe([$outside + 1]);
});

test('a share of a page that goes at the same moment makes the page again', function () {
    withoutTestTransaction(function (): void {
        $c = communityWithMembers();
        $library = StorageFiles::space($c['community'], KnowiiSpaceType::Resources);
        $page = Resource::factory()->create(['url' => 'https://example.org/a-page']);
        $deleted = 0;

        changesAtTheSameMoment(
            static function () use ($page, &$deleted): void {
                $deleted = UnusedPages::delete([$page->id], LooseFiles::in(5));
            },
            static fn () => app(CreatesCommunityResources::class)->create($c['owner'], $library, ['url' => 'https://example.org/a-page', 'level' => 'beginner', 'capture' => false]),
            '/from "resources" .* for key share$/',
        );

        expect($deleted)->toBe(1)->and($page->fresh())->toBeNull()->and(CommunityResource::query()->sole()->resource->url)->toBe('https://example.org/a-page');
    });
});

test('storage:settle takes the pages that no community shares, with their cover and their icon', function () {
    $shared = StorageFiles::article(StorageFiles::space(communityWithMembers()['community'], KnowiiSpaceType::Resources))->resource;
    ResourceImages::store($shared, StorageFiles::png(), StorageFiles::png());
    $shared->refresh();
    $alone = Resource::factory()->create();
    ResourceImages::store($alone, StorageFiles::png(), StorageFiles::png());
    $second = Resource::factory()->create();
    ResourceImages::store($second, StorageFiles::png(), null);
    $paths = [...$alone->fresh()->only(['cover_image_path', 'favicon_path']), $second->fresh()->cover_image_path];
    Storage::disk('public')->assertExists(array_values($paths));
    // More than one group
    Resource::factory()->count(100)->create();
    expect(UnusedPages::delete([$alone->id], LooseFiles::in(0)))->toBe(0)->and($alone->fresh())->not->toBeNull();

    $this->artisan('storage:settle')->expectsOutputToContain('and 102 web pages that no community shares')->assertSuccessful();

    Storage::disk('public')->assertMissing(array_values($paths))->assertExists([$shared->cover_image_path, $shared->favicon_path]);
    expect($alone->fresh())->toBeNull()->and($shared->fresh())->not->toBeNull();
});

test('a change of an article is stored when the folder of its images does not give its list', function () {
    $article = StorageFiles::article(StorageFiles::space(communityWithMembers()['community'], KnowiiSpaceType::Resources));
    $folder = Storage::disk('public')->path("community-resources/{$article->cuid}/images");
    $paths = Storage::disk('public')->allFiles();
    chmod($folder, 0);
    try {
        app(UpdatesCommunityResources::class)->update($article->community->owner, $article->fresh(), ['type' => KnowiiResourceType::Tool->value]);
    } finally {
        chmod($folder, 0755);
    }

    expect($article->fresh()->type)->toBe(KnowiiResourceType::Tool)->and(LooseFile::query()->stillThere()->orderBy('path')->pluck('path')->all())->toEqualCanonicalizing($paths);
})->skip(fn (): bool => posix_geteuid() === 0, 'The user root can open each folder');

test('a change of an article runs again after a deadlock', function () {
    withoutTestTransaction(function (): void {
        $article = StorageFiles::article(StorageFiles::space(communityWithMembers()['community'], KnowiiSpaceType::Resources));
        $ended = deadlockOnce('delete from "resource_captures"');

        $resource = app(UpdatesCommunityResources::class)->update($article->community->owner, $article->fresh(), ['type' => KnowiiResourceType::Tool->value]);

        expect($ended)->toHaveCount(1)->and($resource->type)->toBe(KnowiiResourceType::Tool)->and($article->fresh()->type)->toBe(KnowiiResourceType::Tool)
            ->and(DB::table('resource_captures')->count())->toBe(0)->and(StorageFiles::paths())->toBe([]);
    });
});

test('storage:settle runs each minute', function () {
    $event = collect(app(Schedule::class)->events())->sole(static fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'storage:settle'));

    expect($event->expression)->toBe('* * * * *')->and($event->withoutOverlapping)->toBeTrue()
        // The lock of a run that was killed ends soon, and not after a day
        ->and($event->expiresAt)->toBe(5)->and($event->onOneServer)->toBeTrue();
});

test('a clock that was ahead keeps no file', function (bool $isGone) {
    $now = now();
    Storage::disk('public')->put('avatars/a/b.webp', 'x');
    $this->travelTo($now->copy()->addYear());
    LooseFile::query()->create(['place' => 'public', 'path' => 'avatars/a/b.webp', 'state' => LooseFile::GOING, 'gone_at' => $isGone ? now() : null, 'next_try_at' => now()->addMinutes($isGone ? 60 : 1)]);

    // The clock is right again
    $this->travelTo($now->copy()->addMinutes(2));
    $this->artisan('storage:settle')->assertSuccessful();

    Storage::disk('public')->assertMissing('avatars/a/b.webp');
})->with(['before its first try' => false, 'before the second look' => true]);

test('a line that a delete writes again stays, also when a run just read that its file has a row', function () {
    $article = StorageFiles::article(StorageFiles::space(communityWithMembers()['community'], KnowiiSpaceType::Resources), 1);
    $path = Storage::disk('public')->allFiles()[0];
    LooseFile::query()->create(['place' => 'public', 'path' => $path, 'state' => LooseFile::GOING, 'next_try_at' => now()->subMinute()]);
    $isOver = false;
    DB::listen(static function (QueryExecuted $query) use (&$isOver, $article): void {
        if (! $isOver && str_contains($query->sql, 'WITH paths AS')) {
            $isOver = true;
            // Another process takes the row at this moment, writes the line again, and stops
            DB::table('resource_captures')->where('community_resource_id', $article->id)->delete();
            DB::table('loose_files')->update(['next_try_at' => now()->addMinute()]);
        }
    });

    $this->artisan('storage:settle')->assertSuccessful();

    expect($isOver)->toBeTrue()->and(LooseFile::query()->stillThere()->pluck('path')->all())->toBe([$path]);
    $this->travel(2)->minutes();
    $this->artisan('storage:settle')->assertSuccessful();
    Storage::disk('public')->assertMissing($path);
});

test('an article that becomes a link takes the images of a text that is stored at the same moment', function () {
    withoutTestTransaction(function (): void {
        $article = StorageFiles::article(StorageFiles::space(communityWithMembers()['community'], KnowiiSpaceType::Resources), 1);
        DB::table('community_resources')->update(['capture_status' => 'captured']);
        $article = $article->fresh(['community']);
        $owner = $article?->community->owner;
        $capture = ResourceCapture::query()->sole();
        // A capture has written its image, and holds its lock until its end: nobody else looks at the folder
        $text = ArticleImages::store($article, '![A](https://cdn.example.com/a.png)', static fn (): string => StorageFiles::png());
        preg_match('~community-resources/[^)]+~', $text, $new);
        DB::select('select pg_advisory_lock(?, ?)', [AdvisoryLocks::ARTICLE_CAPTURE, $article->id]);
        try {
            changesAtTheSameMoment(
                static fn () => $capture->update(['markdown' => $text]),
                // The model of the second connection
                static fn () => app(UpdatesCommunityResources::class)->update(User::query()->findOrFail($owner->id), CommunityResource::query()->findOrFail($article->id), ['type' => KnowiiResourceType::Tool->value]),
                '/from "resource_captures" .* for update$/',
            );
        } finally {
            DB::select('select pg_advisory_unlock_all()');
        }

        expect(ResourceCapture::query()->count())->toBe(0)->and(LooseFile::query()->pluck('path')->all())->toContain($new[0]);
    });
});

test('a capture whose text goes at its end leaves no image in the count of the storage', function () {
    $article = StorageFiles::article(StorageFiles::space(communityWithMembers()['community'], KnowiiSpaceType::Resources), 1);
    DB::table('community_resources')->update(['capture_status' => 'captured']);
    $isOver = false;
    ArticleImages::during($article, static function () use ($article, &$isOver): void {
        // After the list of the folder, and before the row
        DB::beforeExecuting(static function (string $query) use ($article, &$isOver): void {
            if (! $isOver && preg_match('/^(select "id" from "community_resources" .* for no key update|update "community_resources" set "captured_images_bytes")/', $query) === 1) {
                $isOver = true;
                // Another process: the article becomes a link
                DB::table('resource_captures')->where('community_resource_id', $article->id)->delete();
                CommunityResourceFiles::forgetImages($article->id);
            }
        });
    });

    $row = DB::table('community_resources')->where('id', $article->id)->first(['captured_images_bytes', 'captured_images_disk']);
    expect($isOver)->toBeTrue()->and((array) $row)->toBe(['captured_images_bytes' => 0, 'captured_images_disk' => null]);
});

test('a delete that a deadlock ends at its lines runs again, and takes its row', function (string $what) {
    withoutTestTransaction(function () use ($what): void {
        $c = communityWithMembers();
        $course = StorageFiles::space($c['community'], KnowiiSpaceType::Course);
        $lesson = StorageFiles::lesson($course);
        StorageFiles::material($c['owner'], $course, $lesson);
        $article = StorageFiles::article(StorageFiles::space($c['community'], KnowiiSpaceType::Resources), 1);
        $ended = deadlockOnce('insert into "loose_files"');

        [$row, $files] = match ($what) {
            'a space' => [$course, 'course-materials'],
            'a lesson' => [$lesson, 'course-materials'],
            'a resource' => [$article, 'community-resources'],
            'a community' => [$c['community'], ''],
        };
        match ($what) {
            'a space' => app(DeletesSpaces::class)->delete($c['owner'], $course),
            'a lesson' => app(DeletesPages::class)->delete($c['owner'], $lesson),
            'a resource' => app(DeletesCommunityResources::class)->delete($c['owner'], $article),
            'a community' => app(DeletesCommunities::class)->delete($c['owner'], $c['community']),
        };

        expect($ended)->toHaveCount(1)->and($row->fresh())->toBeNull()->and(array_filter(StorageFiles::paths(), static fn (string $path): bool => str_starts_with($path, $files)))->toBe([]);
    });
})->with(['a space', 'a lesson', 'a resource', 'a community']);

test('a capture that begins while its space goes is in the list of the delete, or waits for its end', function () {
    withoutTestTransaction(function (): void {
        $library = StorageFiles::space(communityWithMembers()['community'], KnowiiSpaceType::Resources);
        // A link that Knowii never opened
        $link = StorageFiles::article($library);
        DB::table('community_resources')->update(['capture_status' => 'skipped', 'captured_images_disk' => null, 'captured_images_bytes' => 0]);

        changesAtTheSameMoment(
            static function () use ($library): void {
                // The list only: the delete still works on the other rows
                ContentFiles::ofSpace($library);
            },
            static fn () => CommunityResourceFiles::addImagesBytes($link->id, 100, 'public'),
            '/^UPDATE community_resources SET captured_images_bytes/',
        );

        expect(DB::table('community_resources')->value('captured_images_bytes'))->toBe(100);
    });
});

test('the folder of an article whose capture is under way goes with its space', function (string $status) {
    $c = communityWithMembers();
    $library = StorageFiles::space($c['community'], KnowiiSpaceType::Resources);
    StorageFiles::article($library, 1);
    // Its row has no place yet
    DB::table('community_resources')->update(['capture_status' => $status, 'captured_images_disk' => null, 'captured_images_bytes' => 0]);

    app(DeletesSpaces::class)->delete($c['owner'], $library);

    expect(preg_grep('~^community-resources/~', Storage::disk('public')->allFiles()))->toBe([]);
})->with(['pending', 'capturing']);

test('an operator ends the lines of a disk that never gives its files up', function () {
    $line = static fn (string $place, string $path, array $more = []): LooseFile => LooseFile::query()->create(['place' => $place, 'path' => $path, 'state' => LooseFile::GOING, 'next_try_at' => now()->addHour(), 'tries' => 5, 'problem' => 'Read-only file system', ...$more]);
    $line('local', 'course-materials/a/b/');
    [$other, $gone] = [$line('local', 'course-materials/a/c/'), $line('local', 'course-materials/a/d/', ['gone_at' => now()])];
    [$new, $elsewhere] = [$line('local', 'course-materials/a/e/', ['state' => LooseFile::NEW]), $line('replays', 'films/a/b.mp4')];
    Storage::disk('local')->put('course-materials/a/b/c.pdf', 'x');
    // The check of the instance has the command
    expect(LooseFiles::problems()[0])->toContain("php artisan storage:settle --forget='local:course-materials/a/b/'");

    $question = 'Stop asking the disk for it?';
    $this->artisan('storage:settle', ['--forget' => 'local:course-materials/a/b'])->expectsOutputToContain('No deleted file waits at local:course-materials/a/b.')->assertFailed();
    $this->artisan('storage:settle', ['--forget' => 'local:course-materials/a/b/'])->expectsConfirmation($question)->expectsOutput('Nothing changed.')->assertFailed();
    expect(LooseFile::query()->count())->toBe(5);

    Log::spy();
    $this->artisan('storage:settle', ['--forget' => 'local:course-materials/a/b/'])->expectsOutputToContain('1 deleted file or folder waits at local:course-materials/a/b/.')->expectsConfirmation($question, 'yes')->assertSuccessful();
    expect(LooseFile::query()->orderBy('id')->pluck('id')->all())->toBe([$other->id, $gone->id, $new->id, $elsewhere->id])->and(Storage::disk('local')->exists('course-materials/a/b/c.pdf'))->toBeTrue();
    Log::shouldHaveReceived('warning')->with('An operator said that nobody asks for these deleted files again', ['which' => 'local:course-materials/a/b/', 'files' => 1])->once();

    // All of one place
    $this->artisan('storage:settle', ['--forget' => 'local'])->expectsConfirmation($question, 'yes')->expectsOutput('Nobody asks for it again.')->assertSuccessful();
    expect(LooseFile::query()->orderBy('id')->pluck('id')->all())->toBe([$gone->id, $new->id, $elsewhere->id]);
});

test('an operator who ends the lines of a disk keeps the ones of a file that a row names', function () {
    OtherDisk::open();
    $c = communityWithMembers();
    $image = StorageFiles::image($c['member'], $c['community']);
    // The good copy is at the other disk only, and the row names the first place
    Storage::disk('disk2')->put($image->path, (string) Storage::disk('public')->get($image->path));
    Storage::disk('public')->put($image->path, 'half');
    foreach ([$image->path, 'films/a/b.mp4'] as $path) {
        LooseFile::query()->create(['place' => 'disk2', 'path' => $path, 'state' => LooseFile::GOING, 'next_try_at' => now(), 'tries' => 4, 'problem' => 'no']);
    }

    $question = 'Stop asking the disk for it?';
    $this->artisan('storage:settle', ['--forget' => 'disk2'])->expectsOutputToContain("1 file stays in the list, for example {$image->path}: the database names it, and this copy can be the only good one. Do not delete it.")
        ->expectsOutputToContain('1 deleted file or folder waits at disk2.')->expectsConfirmation($question, 'yes')->assertSuccessful();
    expect(LooseFile::query()->sole()->path)->toBe($image->path);
    $this->artisan('storage:settle', ['--forget' => "disk2:{$image->path}"])->expectsOutputToContain('Do not delete it.')->assertFailed();
    expect(LooseFile::query()->count())->toBe(1);
});

test('an operator who names a whole disk that is open ends the refused files only', function () {
    OtherDisk::open();
    $line = static fn (string $path, int $tries): LooseFile => LooseFile::query()->create(['place' => 'disk2', 'path' => $path, 'state' => LooseFile::GOING, 'next_try_at' => now()->addHour(), 'tries' => $tries]);
    [$waits] = [$line('films/a/new.mp4', 0), $line('films/a/old.mp4', 4)];
    $question = 'Stop asking the disk for it?';
    $this->artisan('storage:settle', ['--forget' => 'disk2'])->expectsOutputToContain('1 deleted file or folder waits at disk2.')->expectsConfirmation($question, 'yes')->assertSuccessful();
    expect(LooseFile::query()->sole()->id)->toBe($waits->id);
    $this->artisan('storage:settle', ['--forget' => 'disk2'])->expectsOutputToContain('What the disk did not refuse goes by itself.')->assertFailed();

    // Nothing is tried at a disk that is away
    OtherDisk::goAway();
    $this->artisan('storage:settle', ['--forget' => 'disk2'])->expectsConfirmation($question, 'yes')->assertSuccessful();
    expect(LooseFile::query()->count())->toBe(0);
});

test('an operator who names nothing gets no normal run', function () {
    LooseFile::query()->create(['place' => 'local', 'path' => 'course-materials/a/b/', 'state' => LooseFile::GOING, 'next_try_at' => now()]);
    $this->artisan('storage:settle', ['--forget' => null])->expectsOutputToContain('php artisan app:health names the ones that wait')->assertFailed();
    expect(LooseFile::query()->sole()->gone_at)->toBeNull();
});
