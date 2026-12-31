<?php

use App\Contracts\Communities\DeletesCommunities;
use App\Contracts\Uploads\BuildsUploadSizes;
use App\Enums\KnowiiFileKind;
use App\Enums\KnowiiSpaceType;
use App\Exceptions\TechnicalException;
use App\Models\CourseMaterial;
use App\Models\LooseFile;
use App\Models\Upload;
use App\Support\AdvisoryLocks;
use App\Support\ArticleImages;
use App\Support\Files\FilePlaces;
use App\Support\Files\LooseFiles;
use App\Support\Files\PlaceFolder;
use App\Support\Files\PlacesInUse;
use App\Support\Files\StoredFiles;
use App\Support\UploadFiles;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\NewFileWriters;
use Tests\OtherDisk;
use Tests\StorageFiles;

/*
 * A new file is known before it is there (#1943, ADR 0100): its line is committed before its first byte, and goes with its row. Here the
 * writers are real processes with a connection of their own, and a test stops them by force.
 */

beforeEach(function () {
    foreach (['public', 'local', 'replays'] as $disk) {
        Storage::fake($disk);
    }
});

afterEach(fn () => OtherDisk::clean());

/**
 * The files of the instance that a row names, and the ones that no row names
 *
 * @return array{0: list<string>, 1: list<string>}
 */
function newFilesByRow(): array
{
    $files = StorageFiles::paths();
    sort($files);
    $named = StoredFiles::placesOf($files);

    return [array_values(array_filter($files, static fn (string $path): bool => isset($named[$path]))), array_values(array_filter($files, static fn (string $path): bool => ! isset($named[$path])))];
}

/**
 * What a writer left that was stopped by force: each file without a row has a line, a new one stays for an hour, and then nothing is left
 *
 * @return int How many new files it left without a row
 */
function newFilesAfterAStop(string $when): int
{
    [$named, $loose] = newFilesByRow();
    // A file of a course has the line of its folder
    $line = static fn (string $path): ?string => LooseFile::query()->whereIn('path', [$path, dirname($path).'/'])->first()?->state;
    $new = array_values(array_filter($loose, static fn (string $path): bool => $line($path) === LooseFile::NEW));
    foreach (array_diff($loose, $new) as $path) {
        expect($line($path))->toBe(LooseFile::GOING, "{$path} has no row and no line {$when}");
    }
    foreach ($named as $path) {
        expect($line($path))->toBeNull("{$path} has a row and a line {$when}");
    }
    $settle = static fn (int $minutes) => test()->travel($minutes)->minutes(static fn (): int => Artisan::call('storage:settle'));
    $settle(59);
    expect(newFilesByRow())->toBe([$named, $new], $when);
    $settle(61);
    expect(newFilesByRow())->toBe([$named, []], $when);
    $settle(125);
    expect(LooseFile::query()->count())->toBe(0, $when)->and(StorageFiles::paths())->toHaveCount(count($named));

    return count($new);
}

test('a writer that is stopped by force leaves a row with its files, or files that go after an hour', function (string $writer) {
    withoutTestTransaction(function () use ($writer): void {
        $act = NewFileWriters::all()[$writer](communityWithMembers());
        LooseFile::query()->delete();

        // Before each statement and each commit, from the line of the first file on
        $left = [];
        for ($step = 1; NewFileWriters::killedAt($act, $step); $step++) {
            $left[] = newFilesAfterAStop("(step {$step})");
        }
        // The first stop is before the line, and one of them is between a file and its row
        expect($step)->toBeGreaterThan(4)->and($left[0])->toBe(0)->and(max($left))->toBeGreaterThan(0);
        // The last one came to its end: its line went with its row
        expect(LooseFile::query()->where('state', LooseFile::NEW)->count())->toBe(0)->and(newFilesByRow()[1])->toBe([]);

        // In the middle of the bytes of its last file
        for ($file = 1; NewFileWriters::killedInFile($act, $file); $file++) {
            expect(newFilesAfterAStop("(in file {$file})"))->toBeGreaterThanOrEqual($file);
        }
    });
})->with(array_keys(NewFileWriters::all()));

/**
 * How many new files a process holds now: the test itself is this process
 */
function newFilesLocks(): int
{
    return DB::table('pg_locks')->where('locktype', 'advisory')->whereRaw('pid = pg_backend_pid() and classid::bigint = ?', [AdvisoryLocks::NEW_FILE])->count();
}

/**
 * A writer that stands still between its file and its row, for the time of the act
 *
 * @param  Closure(int): mixed  $meanwhile  It gets the number of its connection to the database
 * @return int The signal that ended the process
 */
function newFilesWhileOneWaits(Closure $act, Closure $meanwhile): int
{
    $connection = tempnam(sys_get_temp_dir(), 'knowii-writer-');
    $child = NewFileWriters::process($act, static function () use ($connection): void {
        file_put_contents($connection, (string) DB::selectOne('select pg_backend_pid() as pid')->pid);
        NewFileWriters::eachFile(static function (Closure $write, string $bytes): mixed {
            $answer = $write($bytes);
            posix_kill(getmypid(), SIGSTOP);

            return $answer;
        });
    });
    try {
        pcntl_waitpid($child, $status, WUNTRACED);
        expect(pcntl_wifstopped($status))->toBeTrue('the writer waits before its row');
        $meanwhile((int) file_get_contents($connection));
        posix_kill($child, SIGCONT);

        return NewFileWriters::end($child);
    } finally {
        posix_kill($child, SIGKILL);
        @unlink($connection);
    }
}

test('a slow writer that is alive keeps its file for as long as it takes', function () {
    withoutTestTransaction(function (): void {
        $act = NewFileWriters::all()['a file of a course'](communityWithMembers());

        $signal = newFilesWhileOneWaits($act, function (): void {
            // Three hours later, and a day later: also a server that slept goes on like this
            foreach ([3, 30] as $hours) {
                $this->travel($hours)->hours(static fn (): int => Artisan::call('storage:settle'));
            }
            expect(LooseFile::query()->sole()->state)->toBe(LooseFile::NEW)->and(newFilesByRow()[1])->toHaveCount(1);
        });

        expect($signal)->toBe(SIGTERM)->and(newFilesByRow())->toBe([[CourseMaterial::query()->sole()->path], []])->and(LooseFile::query()->count())->toBe(0);
    });
});

test('a slow writer that lost its connection keeps its file while the disk takes its bytes', function (int $minutesAgo, bool $isKept) {
    withoutTestTransaction(function () use ($minutesAgo, $isKept): void {
        $act = NewFileWriters::all()['a file of a course'](communityWithMembers());

        $signal = newFilesWhileOneWaits($act, function (int $connection) use ($minutesAgo): void {
            DB::select('select pg_terminate_backend(?)', [$connection]);
            for ($tries = 0; $tries < 500 && DB::table('pg_stat_activity')->where('pid', $connection)->exists(); $tries++) {
                usleep(10_000);
            }
            $this->travel(3)->hours();
            touch(Storage::disk('local')->path(newFilesByRow()[1][0]), now()->subMinutes($minutesAgo)->getTimestamp());
            Artisan::call('storage:settle');
            $this->travelBack();
        });

        // The writer has a new connection now. Without its line, its row is refused
        expect($signal)->toBe($isKept ? SIGTERM : SIGABRT)->and(CourseMaterial::query()->count())->toBe($isKept ? 1 : 0)
            ->and(newFilesByRow()[$isKept ? 0 : 1])->toHaveCount($isKept ? 1 : 0);
    });
})->with([
    'the last byte is half an hour old' => [30, true],
    'the clock of the disk is two minutes ahead' => [-2, true],
    'the last byte is two hours old' => [120, false],
    // The clock of the server was wrong
    'the last byte is of next week' => [-7 * 24 * 60, false],
]);

test('a new file whose writer is gone waits for its disk, and the operator reads about it after a day', function () {
    OtherDisk::open();
    $this->line = LooseFile::query()->create(['place' => 'disk2', 'path' => 'films/a/b.mp4', 'state' => LooseFile::NEW, 'next_try_at' => now()->addHour()]);
    Storage::disk('disk2')->put('films/a/b.mp4', 'half a film');
    OtherDisk::goAway();
    $settle = fn (int $hours) => $this->travel($hours)->hours(static fn (): int => Artisan::call('storage:settle'));

    // Nobody can see its last byte now
    $settle(2);
    expect($this->line->refresh())->state->toBe(LooseFile::NEW)->gone_at->toBeNull()->and(LooseFiles::problems())->toBe([]);
    $settle(25);
    expect($this->line->refresh())->state->toBe(LooseFile::GOING)->tries->toBe(0);
    $this->travel(25)->hours();
    expect(LooseFiles::problems())->toHaveCount(1)->and(LooseFiles::problems()[0])->toContain('films/a/b.mp4');

    OtherDisk::comeBack();
    Artisan::call('storage:settle');
    expect(Storage::disk('disk2')->exists('films/a/b.mp4'))->toBeFalse();
});

test('a place that has a new file stays in the settings, and a new file of a place that left them is in the check of the instance', function () {
    LooseFile::query()->create(['place' => 'disk9', 'path' => 'films/a/b.mp4', 'state' => LooseFile::NEW, 'next_try_at' => now()->addHour()]);
    expect(PlacesInUse::all()['disk9']['files'])->toBe(1);

    $this->travel(2)->hours();
    Artisan::call('storage:settle');
    expect(LooseFile::query()->sole()->state)->toBe(LooseFile::GOING)->and(PlacesInUse::all()['disk9']['files'])->toBe(1);
});

test('a writer that is refused leaves nothing, and says so with the error of the refusal', function (string $table, string $writer, string $allowed = 'false') {
    $act = NewFileWriters::all()[$writer](communityWithMembers());
    $before = StorageFiles::paths();
    LooseFile::query()->delete();
    DB::statement("ALTER TABLE {$table} ADD CONSTRAINT test_no_row CHECK ({$allowed}) NOT VALID");

    expect($act)->toThrow(Exception::class, 'test_no_row')
        ->and(StorageFiles::paths())->toBe($before)->and(LooseFile::query()->stillThere()->count())->toBe(0)->and(LooseFile::query()->where('state', LooseFile::NEW)->count())->toBe(0);
})->with([
    ['uploads', 'an image with its smaller versions'],
    ['course_materials', 'a file of a course'],
    ['users', 'the picture of an account'],
    ['resources', 'the cover and the icon of a web page'],
    ['resource_captures', 'the images of an article'],
    // Its row is there before its file
    ['replays', 'a film', "state <> 'ready'"],
]);

test('an error after the commit leaves the row and its file', function () {
    $c = communityWithMembers();
    $new = FilePlaces::forNewPicture("avatars/{$c['member']->cuid}/me.webp");
    expect($new->write('a picture'))->toBeTrue();
    DB::transaction(function () use ($c, $new): void {
        $c['member']->forceFill(['avatar_path' => $new->path, 'avatar_disk' => $new->place])->save();
        $new->named();
    });

    $new->giveUp();
    expect(newFilesByRow())->toBe([[$new->path], []])->and(LooseFile::query()->count())->toBe(0);
});

test('a row whose transaction goes back has its line again', function () {
    $new = FilePlaces::forNewPicture('avatars/a/me.webp');
    expect($new->write('a picture'))->toBeTrue();
    expect(fn () => DB::transaction(function () use ($new): void {
        $new->named();
        throw new RuntimeException('no');
    }))->toThrow(RuntimeException::class, 'no');
    expect(LooseFile::query()->sole()->state)->toBe(LooseFile::NEW)->and(StorageFiles::paths())->toBe([$new->path]);

    $new->giveUp();
    expect(StorageFiles::paths())->toBe([])->and(LooseFile::query()->sole()->gone_at)->not->toBeNull();
});

test('a file whose owner goes while it comes gets no row', function () {
    $c = communityWithMembers();
    $path = "uploads/{$c['community']->cuid}/2026/12/a.webp";
    $new = FilePlaces::forNew($c['community'], KnowiiFileKind::Images, $path, UploadFiles::sizePath($path, 640));
    $other = FilePlaces::forNewPicture('avatars/a/me.webp');
    expect($new->write('an image'))->toBeTrue();
    app(DeletesCommunities::class)->delete($c['owner'], $c['community']);

    // Its lines go with the folder, and the bytes that come later too
    expect(LooseFile::query()->where('state', LooseFile::NEW)->pluck('path')->all())->toBe([$other->path])->and(StorageFiles::paths())->toBe([]);
    expect($new->also(UploadFiles::sizePath($path, 640))->write('a smaller one'))->toBeTrue();
    Log::spy();
    expect(fn () => $new->named())->toThrow(TechnicalException::class, 'We could not store the file');
    Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => $message === 'A new file went away before its row was there' && $context['place'] === 'public')->once();
    // Not the lines of the writer any more
    LooseFile::query()->where('place', 'public')->update(['tries' => 2]);
    $new->giveUp();
    expect(LooseFile::query()->where('path', $path)->sole()->tries)->toBe(2)->and(newFilesLocks())->toBe(1);
    $this->travel(2)->minutes();
    Artisan::call('storage:settle');
    expect(StorageFiles::paths())->toBe([]);
});

test('a file that goes at one place takes the line of a writer at another one', function () {
    OtherDisk::open();
    $line = LooseFile::query()->create(['place' => 'disk2', 'path' => 'films/a/b.mp4', 'state' => LooseFile::NEW, 'next_try_at' => now()->addHour()]);
    $new = static fn (string $path): LooseFile => LooseFile::query()->create(['place' => 'disk2', 'path' => $path, 'state' => LooseFile::NEW, 'next_try_at' => now()->addHour()]);
    [$longer, $near, $below] = [$new('films/a/b.mp4.jpg'), $new('films/cd/b.mp4'), $new('films/c/b.mp4')];
    $gone = LooseFile::query()->create(['place' => 'disk2', 'path' => 'films/c/old.mp4', 'state' => LooseFile::GOING, 'gone_at' => now(), 'next_try_at' => now()->addMinutes(50)]);
    LooseFiles::going(['replays' => ['films/a/b.mp4', 'films/c/']]);

    expect($line->refresh()->state)->toBe(LooseFile::GOING)->and($below->refresh()->state)->toBe(LooseFile::GOING)
        ->and($longer->refresh()->state)->toBe(LooseFile::NEW)->and($near->refresh()->state)->toBe(LooseFile::NEW)
        // A line that goes already keeps its moment
        ->and($gone->refresh()->next_try_at->isAfter(now()->addMinutes(40)))->toBeTrue();
});

test('a new file is asked for before the transaction of its row', function () {
    $ask = static fn () => FilePlaces::forNewPicture('avatars/a/me.webp');
    expect(fn () => DB::transaction($ask))->toThrow(LogicException::class, 'before the transaction')
        ->and(LooseFile::query()->count())->toBe(0)->and($ask()->place)->toBe('public');
});

test('an image has one question for the lines of all its files, and one for their end', function () {
    $c = communityWithMembers();
    StorageFiles::image($c['member'], $c['community']);
    $questions = [];
    DB::listen(static function (QueryExecuted $query) use (&$questions): void {
        if (str_contains($query->sql, 'loose_files')) {
            $questions[] = strtok($query->sql, ' ');
        }
    });
    StorageFiles::image($c['member'], $c['community']);

    expect($questions)->toBe(['INSERT', 'DELETE'])->and(LooseFile::query()->count())->toBe(0);
});

test('the smaller versions of an image are built by one run at a time', function () {
    $c = communityWithMembers();
    $image = StorageFiles::image($c['member'], $c['community']);
    $path = $image->sizePath(640);
    DB::table('uploads')->update(['sizes' => null]);
    Storage::disk('public')->put($path, 'of the other run');
    $build = static function (): array {
        $lines = [];

        return [app(BuildsUploadSizes::class)->build(false, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }), $lines];
    };

    // The line of another process, or of a file that has to go
    LooseFile::query()->create(['place' => 'public', 'path' => $path, 'state' => LooseFile::NEW, 'next_try_at' => now()->addHour()]);
    expect($build())->toBe([['built' => 0, 'small' => 0, 'skipped' => 1], ["Skipped {$image->path}: the versions could not be built"]])
        ->and(Storage::disk('public')->get($path))->toBe('of the other run')->and(LooseFile::query()->where('state', LooseFile::NEW)->sole()->path)->toBe($path);

    // The other run ends after this one read the row
    LooseFile::query()->delete();
    $isOver = false;
    DB::listen(static function (QueryExecuted $query) use (&$isOver): void {
        if (! $isOver && str_starts_with($query->sql, 'INSERT INTO loose_files')) {
            $isOver = true;
            DB::table('uploads')->update(['sizes' => '[640,1280]']);
        }
    });
    Log::spy();
    expect($build())->toBe([['built' => 0, 'small' => 0, 'skipped' => 1], ["Skipped {$image->path}: another run built its versions"]])
        ->and(Storage::disk('public')->get($path))->toBe('of the other run')->and(LooseFile::query()->count())->toBe(0);
    Log::shouldNotHaveReceived('error');
});

test('an image that moves while its smaller versions are built gets none', function () {
    $c = communityWithMembers();
    $image = StorageFiles::image($c['member'], $c['community']);
    foreach ($image->sizes ?? [] as $width) {
        Storage::disk('public')->delete($image->sizePath($width));
    }
    DB::table('uploads')->update(['sizes' => null]);
    $isMoved = false;
    DB::listen(static function (QueryExecuted $query) use (&$isMoved): void {
        if (! $isMoved && str_starts_with($query->sql, 'INSERT INTO loose_files')) {
            $isMoved = true;
            DB::table('uploads')->update(['disk' => 'elsewhere']);
        }
    });

    expect(app(BuildsUploadSizes::class)->build()['skipped'])->toBe(1)->and($image->fresh()->sizes)->toBeNull()->and(StorageFiles::paths())->toBe([$image->path]);
});

test('an image that goes while its smaller versions are built gets none', function () {
    $c = communityWithMembers();
    $image = StorageFiles::image($c['member'], $c['community']);
    DB::table('uploads')->update(['sizes' => null]);
    DB::beforeExecuting(static function (string $query) use ($image): void {
        if (str_contains($query, 'for no key update') && Upload::query()->whereKey($image->id)->exists()) {
            Upload::query()->whereKey($image->id)->firstOrFail()->delete();
        }
    });

    expect(app(BuildsUploadSizes::class)->build())->toBe(['built' => 0, 'small' => 0, 'skipped' => 1])->and(newFilesByRow())->toBe([[$image->path], []]);
});

test('a text that names no copy keeps none', function () {
    $c = communityWithMembers();
    $article = StorageFiles::article(StorageFiles::space($c['community'], KnowiiSpaceType::Resources));
    // PHP gives up on this text after its first image
    $text = '![A](https://cdn.example.com/a.png) !['.str_repeat('a', 2_000_000);
    ArticleImages::during($article, function (?object &$images) use ($article, $text): void {
        expect(ArticleImages::store($article, $text, static fn (): string => StorageFiles::png(), $images) === $text)->toBeTrue()
            ->and(LooseFile::query()->where('state', LooseFile::NEW)->count())->toBe(0);
    });
});

test('a place of today waits for its disk too, and the answer for the folder decides nothing there', function () {
    $folder = Storage::disk('local')->path('');
    file_put_contents($folder.'/a.txt', 'a');
    expect(PlaceFolder::of('local', $folder)?->keep('a.txt', false))->toBeTrue()->and(PlaceFolder::of('local', $folder)?->keep('b.txt', false))->toBeFalse();
    // A folder that does not open for a list: the file alone decides here, and not at an added place
    mkdir($folder.'/closed');
    file_put_contents($folder.'/closed/a.txt', 'a');
    chmod($folder.'/closed', 0311);
    try {
        expect(PlaceFolder::of('local', $folder)?->keep('closed/a.txt', false))->toBeTrue()->and(PlaceFolder::of('local', $folder)?->keep('closed/a.txt', true))->toBeFalse();
    } finally {
        chmod($folder.'/closed', 0755);
    }
    // The system has no answer for this file
    expect(PlaceFolder::of('local', '/proc/self')?->keep('status', false))->toBeFalse();

    // The file is gone when the disk is asked to keep it
    $c = communityWithMembers();
    Storage::set('local', $disk = Mockery::mock(Storage::disk('local'))->makePartial());
    $disk->shouldReceive('size')->andReturnUsing(static function (string $path) use ($folder): int {
        $size = (int) filesize($folder.'/'.$path);
        unlink($folder.'/'.$path);

        return $size;
    });
    expect(fn () => StorageFiles::material($c['owner'], StorageFiles::space($c['community'], KnowiiSpaceType::Course)))->toThrow(TechnicalException::class, 'We could not store the file')
        ->and(CourseMaterial::query()->count())->toBe(0)->and(LooseFile::query()->stillThere()->count())->toBe(0);
});

test('a new file without a row for more than a day is in the check of the instance, which says whether a process holds it', function () {
    FilePlaces::forNewPicture('avatars/a/b.webp');
    LooseFile::query()->create(['place' => 'public', 'path' => 'avatars/a/c.webp', 'state' => LooseFile::NEW, 'next_try_at' => now()->addHour()]);
    $this->travel(23)->hours();
    expect(LooseFiles::problems())->toBe([]);

    $this->travel(2)->hours();
    [$held, $left] = LooseFiles::problems();
    expect($held)->toContain('The new file avatars/a/b.webp at the place "public" has no row since', 'its process is alive', 'restart the workers')
        ->and($left)->toContain('The new file avatars/a/c.webp at the place "public" has no row since', 'no process writes it any more', 'Does the scheduler run?')->not->toContain('alive');
});

test('the check of a new file is an hour after its start, or after its last byte', function () {
    $ask = static fn (LooseFile $line): array => [$line->refresh()->state, (int) round(now()->diffInMinutes($line->next_try_at))];
    $new = static fn (string $path, int $minutes): LooseFile => LooseFile::query()->create(['place' => 'local', 'path' => $path, 'state' => LooseFile::NEW, 'next_try_at' => now()->addMinutes($minutes)]);
    $file = static function (string $path, int $minutesAgo): void {
        Storage::disk('local')->put($path, 'x');
        touch(Storage::disk('local')->path($path), now()->subMinutes($minutesAgo)->getTimestamp());
    };
    FilePlaces::forNewPicture('avatars/a/me.webp');
    expect($ask(LooseFile::query()->sole()))->toBe([LooseFile::NEW, 60]);

    // The moment did not come. The other three are asked now: a file, a folder whose last file counts, and one without a file
    [$early, $one, $folder, $nothing] = [$new('films/a/early.mp4', 10), $new('films/a/one.mp4', 0), $new('course-materials/a/b/', 0), $new('films/a/nothing.mp4', 0)];
    array_map($file, ['films/a/one.mp4', 'course-materials/a/b/1.pdf', 'course-materials/a/b/2.pdf', 'course-materials/a/b/3.pdf'], [20, 90, 15, 80]);
    // Another kind of lock with the same number says nothing about it
    DB::select('select pg_advisory_lock(?, ?)', [AdvisoryLocks::PLACE_CHECK, $nothing->id]);
    Artisan::call('storage:settle');

    expect($ask($early))->toBe([LooseFile::NEW, 10])->and($ask($one))->toBe([LooseFile::NEW, 40])->and($ask($folder))->toBe([LooseFile::NEW, 45])
        ->and($ask($nothing)[0])->toBe(LooseFile::GOING);

    // Its writer is this process
    LooseFile::query()->where('path', 'avatars/a/me.webp')->update(['next_try_at' => now()->subHour()]);
    Artisan::call('storage:settle');
    expect(LooseFile::query()->where('path', 'avatars/a/me.webp')->sole()->state)->toBe(LooseFile::NEW);
});

test('a disk that gives no time for a file decides nothing about its writer', function () {
    $line = LooseFile::query()->create(['place' => 'public', 'path' => 'avatars/a/b.webp', 'state' => LooseFile::NEW, 'next_try_at' => now()]);
    Storage::disk('public')->put('avatars/a/b.webp', 'x');
    Storage::set('public', $disk = Mockery::mock(Storage::disk('public'))->makePartial());
    $disk->shouldReceive('lastModified')->andThrow(new RuntimeException('Input/output error'));
    Artisan::call('storage:settle');

    expect($line->refresh()->state)->toBe(LooseFile::NEW)->and((int) round(now()->diffInMinutes($line->next_try_at)))->toBe(10);
});

test('an error with the new files leaves the deletes their run', function () {
    LooseFile::query()->create(['place' => 'public', 'path' => 'avatars/a/b.webp', 'state' => LooseFile::GOING, 'next_try_at' => now()]);
    Storage::disk('public')->put('avatars/a/b.webp', 'x');
    DB::beforeExecuting(static fn (string $query) => str_contains($query, 'pg_locks') ? throw new RuntimeException('no') : null);
    Artisan::call('storage:settle');

    expect(StorageFiles::paths())->toBe([]);
});

test('a line that another connection holds never stops a writer or storage:settle', function () {
    withoutTestTransaction(function (): void {
        $new = FilePlaces::forNewPicture('avatars/a/one.webp');
        $new->also('avatars/a/two.webp');
        $settled = LooseFile::query()->create(['place' => 'public', 'path' => 'avatars/b/one.webp', 'state' => LooseFile::NEW, 'next_try_at' => now()]);
        $held = LooseFile::query()->create(['place' => 'public', 'path' => 'avatars/b/two.webp', 'state' => LooseFile::NEW, 'next_try_at' => now()]);
        config(['database.connections.holder' => config('database.connections.'.config('database.default'))]);
        $holder = DB::connection('holder');
        try {
            $holder->beginTransaction();
            $holder->table('loose_files')->whereIn('path', ['avatars/a/two.webp', $held->path])->lockForUpdate()->get();
            DB::statement("SET lock_timeout = '1s'");
            $new->giveUp();
            Artisan::call('storage:settle');
            $states = LooseFile::query()->orderBy('path')->pluck('state', 'path')->all();
        } finally {
            $holder->rollBack();
            DB::purge('holder');
            DB::statement('RESET lock_timeout');
        }

        expect($states)->toBe(['avatars/a/one.webp' => LooseFile::GOING, 'avatars/a/two.webp' => LooseFile::NEW, $settled->path => LooseFile::GOING, $held->path => LooseFile::NEW])
            // No process holds the one that the writer gave up
            ->and(newFilesLocks())->toBe(0);
    });
});

test('the lock of a new file ends with its row, and with its refusal', function () {
    foreach (['named', 'giveUp'] as $end) {
        $new = FilePlaces::forNewPicture("avatars/a/{$end}.webp");
        $new->also("avatars/a/{$end}-2.webp");
        expect(newFilesLocks())->toBe(2);
        $new->{$end}();
        expect(newFilesLocks())->toBe(0);
    }
});

test('an error at the end of a refused file is for the log, and the writer throws its own one', function () {
    $new = FilePlaces::forNewPicture('avatars/a/me.webp');
    DB::beforeExecuting(static fn (string $query) => str_starts_with($query, 'UPDATE loose_files') ? throw new RuntimeException('no') : null);
    Log::spy();
    $new->giveUp();

    // The process goes on, and does not hold the line for ever
    expect(LooseFile::query()->sole()->state)->toBe(LooseFile::NEW)->and(newFilesLocks())->toBe(0);
    Log::shouldHaveReceived('error')->once();
});

test('an image whose smaller version the disk refuses is stored without it', function () {
    $c = communityWithMembers();
    $disk = Storage::disk('public');
    Storage::set('public', $mock = Mockery::mock($disk)->makePartial());
    // A part of the smaller one is there
    $mock->shouldReceive('put')->andReturnUsing(static fn (string $path, string $bytes, mixed $options): bool => $disk->put($path, str_contains($path, '-640.') ? substr($bytes, 0, 100) : $bytes, $options));
    $image = StorageFiles::image($c['member'], $c['community']);

    expect($image->sizes)->toBe([1280])->and(LooseFile::query()->where('state', LooseFile::NEW)->count())->toBe(0)
        ->and(newFilesByRow())->toEqualCanonicalizing([[$image->path, $image->sizePath(1280)], []]);
});

test('an article that goes during its capture keeps no image', function () {
    $c = communityWithMembers();
    $article = StorageFiles::article(StorageFiles::space($c['community'], KnowiiSpaceType::Resources));
    $image = static function () use ($article): string {
        // Before the bytes of the second image
        DB::table('community_resources')->where('id', $article->id)->delete();

        return StorageFiles::png();
    };
    DB::table('loose_files')->delete();
    ArticleImages::during($article, static function (?object &$images) use ($article, $image): void {
        expect(ArticleImages::store($article, '![A](https://cdn.example.com/a.png)', $image, $images))->toBe('A')
            ->and(LooseFile::query()->whereNull('gone_at')->count())->toBe(0);
    });

    expect(StorageFiles::paths())->toBe([]);
});

test('storage:places says how many files somebody adds', function () {
    $words = 'Files that somebody adds now at the place "public", counted above: 1.';
    $this->artisan('storage:places')->doesntExpectOutputToContain('Files that somebody adds now')->assertSuccessful();
    FilePlaces::forNewPicture('avatars/a/me.webp');
    $this->artisan('storage:places')->expectsOutputToContain($words)->assertSuccessful();
});

test('a new file whose line has a moment of a clock that was ahead goes when no process writes it', function () {
    $this->travel(1)->years();
    $line = LooseFile::query()->create(['place' => 'public', 'path' => 'avatars/a/b.webp', 'state' => LooseFile::NEW, 'next_try_at' => now()->addHour()]);
    $held = FilePlaces::forNewPicture('avatars/a/me.webp');
    $this->travelBack();
    Artisan::call('storage:settle');
    expect($line->refresh()->state)->toBe(LooseFile::GOING)->and(LooseFile::query()->where('path', $held->path)->sole()->state)->toBe(LooseFile::NEW);

    // The usual moment, and a disk whose clock is ahead: never later than an hour from now
    $line = LooseFile::query()->create(['place' => 'public', 'path' => 'avatars/a/c.webp', 'state' => LooseFile::NEW, 'next_try_at' => now()->addHour()]);
    Artisan::call('storage:settle');
    expect($line->refresh()->state)->toBe(LooseFile::NEW);
    $line->update(['next_try_at' => now()]);
    Storage::disk('public')->put('avatars/a/c.webp', 'x');
    touch(Storage::disk('public')->path('avatars/a/c.webp'), now()->addMinutes(50)->getTimestamp());
    Artisan::call('storage:settle');
    expect($line->refresh()->state)->toBe(LooseFile::NEW)->and((int) round(now()->diffInMinutes($line->next_try_at)))->toBe(60);
});

test('a writer that does not look at the answer of the disk is stopped before its row', function () {
    $new = FilePlaces::forNewPicture('avatars/a/me.webp');
    expect(function () use ($new): void {
        $new->write('a picture');
    })->toThrow(ErrorException::class, 'no row may name a file that is not there');
});

test('the log has the reason when the disk of the server does not take a new file', function () {
    $c = communityWithMembers();
    $disk = Storage::disk('public');
    Storage::set('public', $mock = Mockery::mock($disk)->makePartial());
    $mock->shouldReceive('put')->andReturnFalse();
    Log::spy();

    expect(fn () => StorageFiles::image($c['member'], $c['community']))->toThrow(TechnicalException::class, 'We could not store the image');
    Log::shouldHaveReceived('error')->withArgs(static fn (string $message, array $context): bool => $message === 'The disk of the server did not take a new file' && $context['place'] === 'public'
        && str_starts_with($context['path'], 'uploads/') && $context['problem'] === 'The disk did not take the whole file')->once();
});

test('a film goes to its disk in parts, and is whole there', function (int $bytes, bool $isInParts) {
    $c = communityWithMembers();
    $film = UploadedFile::fake()->createWithContent('film.mp4', random_bytes($bytes));
    Storage::set('replays', $mock = Mockery::mock(Storage::disk('replays'))->makePartial());
    $mock->shouldReceive('putFileAs')->times($isInParts ? 0 : 1)->passthru();

    $new = FilePlaces::forNew($c['community'], KnowiiFileKind::Films, "films/{$c['community']->cuid}/a.mp4");
    expect($new->write($film))->toBeTrue()->and(sha1_file(Storage::disk('replays')->path($new->path)))->toBe(sha1_file($film->getRealPath()))
        ->and(Storage::disk('replays')->getVisibility($new->path))->toBe('private');
    $new->giveUp();
    expect(Storage::disk('replays')->allFiles())->toBe([]);
})->with(['one part' => [16 * 1024 * 1024, false], 'one byte more' => [16 * 1024 * 1024 + 1, true], 'two whole parts' => [32 * 1024 * 1024, true], 'two parts and a rest' => [35_000_001, true]]);

test('a disk that is full in the middle of a film, or cannot say that a part is safe, did not take it', function (string $device) {
    $c = communityWithMembers();
    $film = UploadedFile::fake()->createWithContent('film.mp4', random_bytes(17 * 1024 * 1024));
    $disk = Storage::disk('replays');
    Storage::set('replays', $mock = Mockery::mock($disk)->makePartial());
    $new = FilePlaces::forNew($c['community'], KnowiiFileKind::Films, "films/{$c['community']->cuid}/a.mp4");
    // On the first one every byte is one too many. The second one takes all, and has no disk under it
    $mock->shouldReceive('path')->with($new->path)->andReturn($device);
    $mock->shouldReceive('size')->andReturn($film->getSize());

    expect($new->write($film))->toBeFalse();
    $new->giveUp();
    expect($disk->allFiles())->toBe([]);
})->with(['/dev/full', '/dev/null']);

test('a lock of another database on the same server says nothing about a writer here', function () {
    $line = LooseFile::query()->create(['place' => 'public', 'path' => 'avatars/a/b.webp', 'state' => LooseFile::NEW, 'next_try_at' => now()]);
    config(['database.connections.other_database' => [...config('database.connections.'.config('database.default')), 'database' => 'postgres']]);
    try {
        DB::connection('other_database')->select('select pg_advisory_lock(?, ?)', [AdvisoryLocks::NEW_FILE, $line->id]);
        Artisan::call('storage:settle');
    } finally {
        DB::purge('other_database');
    }

    expect($line->refresh()->state)->toBe(LooseFile::GOING);
});
