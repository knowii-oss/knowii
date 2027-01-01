<?php

namespace Tests;

use App\Contracts\Films\FilmMaker;
use App\Contracts\Films\FinishesFilms;
use App\Contracts\Uploads\BuildsUploadSizes;
use App\Contracts\Users\UpdatesAvatars;
use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiReplayState;
use App\Enums\KnowiiSpaceType;
use App\Jobs\CaptureCommunityResource;
use App\Models\CommunityResource;
use App\Models\Event as EventModel;
use App\Models\Recording;
use App\Models\Replay;
use App\Models\Resource;
use App\Support\AdvisoryLocks;
use App\Support\Films\FilmWork;
use App\Support\ResourceImages;
use Closure;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Override;
use Tests\Fakes\FakeFilmMaker;
use Throwable;

/**
 * Each writer of the files of the members (#1943), and a process of its own that a test stops by force where it wants
 */
final class NewFileWriters
{
    /**
     * @var array<int, string> What a process said about its error, by its number
     */
    private static array $said = [];

    /**
     * What each writer needs, and then the writer itself. WARNING: aligned with the list of FilesGoThroughOneDoorTest
     *
     * @return array<string, Closure(array<string, mixed>): (Closure(): mixed)>
     */
    public static function all(): array
    {
        return [
            'an image with its smaller versions' => static fn (array $c): Closure => static fn () => StorageFiles::image($c['member'], $c['community']),
            'the smaller versions of an image of before' => static function (array $c): Closure {
                $image = StorageFiles::image($c['member'], $c['community']);
                foreach ($image->sizes ?? [] as $width) {
                    Storage::disk('public')->delete($image->sizePath($width));
                }
                DB::table('uploads')->update(['sizes' => null]);

                return static fn () => app(BuildsUploadSizes::class)->build();
            },
            'a file of a course' => static function (array $c): Closure {
                $course = StorageFiles::space($c['community'], KnowiiSpaceType::Course);

                return static fn () => StorageFiles::material($c['owner'], $course);
            },
            'the picture of an account' => static function (array $c): Closure {
                $upload = static fn () => app(UpdatesAvatars::class)->update($c['member'], ['file' => UploadedFile::fake()->image('me.png', 100, 100)]);
                $upload();

                return $upload;
            },
            'the cover and the icon of a web page' => static function (array $c): Closure {
                $page = Resource::factory()->create(['cover_image_path' => null, 'favicon_path' => null]);
                // A page that no community shares goes
                CommunityResource::factory()->create(['resource_id' => $page->id, 'space_id' => StorageFiles::space($c['community'], KnowiiSpaceType::Resources)->id]);

                return static fn () => ResourceImages::store($page, StorageFiles::png(), StorageFiles::png());
            },
            'the images of an article' => static function (array $c): Closure {
                $article = StorageFiles::article(StorageFiles::space($c['community'], KnowiiSpaceType::Resources));
                $article->update(['type_chosen' => true]);
                $text = str_repeat('Smart notes help you think and write better every single day. ', 20);
                $html = "<!DOCTYPE html><html><head><title>With images</title></head><body><article><h1>With images</h1><p>{$text}</p><p><img src=\"/a.png\" alt=\"A\"></p><p>{$text}</p><p><img src=\"/b.png\" alt=\"B\"></p></article></body></html>";
                $image = static fn (): Response => new Response(200, ['Content-Type' => 'image/png'], StorageFiles::png());

                return static fn () => (new CaptureCommunityResource($article))->handle(fakeCapturer($html, more: [new Response(404), $image(), $image()]));
            },
            'a film' => static function (array $c): Closure {
                $films = new FakeFilmMaker;
                recorderConfigured(roomsConfigured());
                app()->instance(FilmMaker::class, $films);
                serverHas(90);
                // The command writes an error to the log, and here the test has to see it
                Exceptions::fake()->throwOnReport();
                // An event has one film, and the writer runs again and again
                $space = StorageFiles::space($c['community'], KnowiiSpaceType::Events);
                test()->c = $c;
                foreach (range(1, 25) as $ignored) {
                    recordedSession(StorageFiles::event($c['community'], $space), 'member');
                }

                return static function () use ($films): void {
                    // The one of a writer that was stopped before its row
                    Replay::query()->where('state', KnowiiReplayState::Making)->delete();
                    $event = EventModel::query()->whereDoesntHave('replay')->firstOrFail();
                    $film = Replay::factory()->of($event)->create([
                        'source' => KnowiiReplaySource::Recording, 'url' => null, 'state' => KnowiiReplayState::Making, 'published_at' => null, 'progress' => 100,
                        'work_order' => FilmWork::sumOf(new Replay(['event_id' => $event->id])), 'work_sum' => 'the-order', 'waiting_since' => now(),
                    ]);
                    $films->has($film->cuid, 'the-order', recordings: [Recording::query()->where('event_id', $event->id)->firstOrFail()->cuid => 0]);
                    expect(app(FinishesFilms::class)->finish())->toBe(1);
                };
            },
        ];
    }

    /**
     * Another process with a connection of its own does the act, after the setup. Call it outside the transaction of the test
     *
     * @param  Closure(): mixed  $setup  What is only for this process: it can listen to the database
     * @return int The number of the process
     */
    public static function process(Closure $act, Closure $setup): int
    {
        $child = pcntl_fork();
        if ($child !== 0) {
            return $child;
        }
        try {
            // The connection of the test stays open: it belongs to the first process
            $pdo = DB::connection()->getPdo();
            DB::connection()->setPdo(null)->setReadPdo(null);
            DB::reconnect();
            DB::connection()->setTransactionManager($manager = new DatabaseTransactionsManager);
            app()->instance('db.transactions', $manager);
            $setup();
            $act();
            // It is over: another signal, so the test knows it. Nothing of the test runs a second time here
            posix_kill(getmypid(), SIGTERM);
        } catch (Throwable $e) {
            fwrite(STDERR, $e->getMessage()."\n");
            // A parallel run shows no line of this process: the first one reads it here
            file_put_contents(self::fileOf((int) getmypid()), $e::class.': '.$e->getMessage());
        }
        // A signal that ends the process without a dump of its memory (SignalsOfTheTestsTest)
        posix_kill(getmypid(), SIGUSR1);
        exit;
    }

    /**
     * Two processes: the first one stands still before this statement, the second one runs until it waits for a row of the first (or to its end, when
     * nothing is locked yet), and then the first one goes on
     */
    public static function together(Closure $first, string $standsAt, Closure $second, bool $isLocked = true): void
    {
        // A film that is not stored after an error says it here, and not in the log
        Exceptions::fake()->throwOnReport();
        $one = self::process($first, static function () use ($standsAt): void {
            $isOver = false;
            DB::beforeExecuting(static function (string $query) use ($standsAt, &$isOver): void {
                if (! $isOver && preg_match($standsAt, $query) === 1) {
                    $isOver = true;
                    posix_kill(getmypid(), SIGSTOP);
                }
            });
        });
        $two = null;
        try {
            pcntl_waitpid($one, $status, WUNTRACED);
            expect(pcntl_wifstopped($status))->toBeTrue('the first one stands at its statement'.self::errorsOf($one));
            $two = self::process($second, static fn () => DB::statement("SET application_name = 'the second one'"));
            $waits = false;
            for ($tries = 0; $isLocked && $tries < 1000 && ! $waits; $tries++) {
                usleep(10_000);
                // Only in this database: the same test can run beside it in another one
                $waits = DB::table('pg_stat_activity')->whereRaw('datname = current_database()')->where('application_name', 'the second one')->where('wait_event_type', 'Lock')->exists();
            }
            expect($waits)->toBe($isLocked, 'the second one waits for a row of the first');
            $signals = $isLocked ? [] : [pcntl_waitpid($two, $status) === $two ? pcntl_wtermsig($status) : null];
            posix_kill($one, SIGCONT);
            expect([...$signals, self::end($one), ...($isLocked ? [self::end($two)] : [])])->toBe([SIGTERM, SIGTERM], 'both came to their end'.self::errorsOf($one, $two));
        } finally {
            foreach (array_filter([$one, $two]) as $child) {
                posix_kill($child, SIGKILL);
            }
        }
    }

    /**
     * The process stops by force at this step of its work with files: before a statement or a commit, from the first line of a new file on
     *
     * @return bool False: it had fewer steps, and it is over
     */
    public static function killedAt(Closure $act, int $step): bool
    {
        $child = self::process($act, static fn () => self::eachStep(static function (int $now) use ($step): void {
            if ($now === $step) {
                posix_kill(getmypid(), SIGKILL);
            }
        }));

        return self::isKilled($child);
    }

    /**
     * The process stops by force in the middle of the bytes of a file
     *
     * @param  int  $file  The first file that it writes, or a later one
     */
    public static function killedInFile(Closure $act, int $file): bool
    {
        $count = 0;
        $child = self::process($act, static fn () => self::eachFile(static function (Closure $write, string $bytes) use ($file, &$count): mixed {
            if (++$count === $file) {
                $write(substr($bytes, 0, 9));
                posix_kill(getmypid(), SIGKILL);
            }

            return $write($bytes);
        }));

        return self::isKilled($child);
    }

    /**
     * The disks of this process write a file as the closure says
     *
     * @param  Closure(Closure(string): mixed, string): mixed  $put  It gets the function that writes the file, and its bytes
     */
    public static function eachFile(Closure $put): void
    {
        foreach (['public', 'local', 'replays'] as $place) {
            Storage::set($place, new class(Storage::disk($place), $put) extends LocalFilesystemAdapter
            {
                public function __construct(LocalFilesystemAdapter $disk, private readonly Closure $put)
                {
                    parent::__construct($disk->getDriver(), $disk->getAdapter(), $disk->getConfig());
                }

                #[Override]
                public function put($path, $contents, $options = [])
                {
                    return ($this->put)(fn (string $bytes): mixed => parent::put($path, $bytes, $options), is_resource($contents) ? (string) stream_get_contents($contents) : (string) $contents);
                }
            });
        }
    }

    /**
     * What these processes said about their error, for the text of an assertion. Ask after their end
     */
    public static function errorsOf(int ...$children): string
    {
        $errors = '';
        foreach ($children as $child) {
            $file = self::fileOf($child);
            if (is_file($file)) {
                self::$said[$child] = (string) file_get_contents($file);
                unlink($file);
            }
            $errors .= isset(self::$said[$child]) ? "\nThe process {$child}: ".self::$said[$child] : '';
        }

        return $errors;
    }

    private static function fileOf(int $child): string
    {
        return sys_get_temp_dir().'/knowii-writer-'.$child.'.txt';
    }

    private static function isKilled(int $child): bool
    {
        $signal = self::end($child);
        expect($signal)->toBeIn([SIGKILL, SIGTERM], 'the writer ended with an error'.self::errorsOf($child));

        return $signal === SIGKILL;
    }

    /**
     * @param  Closure(int): void  $then
     */
    private static function eachStep(Closure $then): void
    {
        $step = 0;
        $isOn = false;
        $next = static function () use (&$step, $then): void {
            $then(++$step);
        };
        DB::beforeExecuting(static function (string $query) use (&$isOn, $next): void {
            $isOn = $isOn || str_starts_with($query, 'INSERT INTO loose_files');
            if ($isOn) {
                $next();
            }
        });
        Event::listen(TransactionCommitting::class, static function () use (&$isOn, $next): void {
            if ($isOn) {
                $next();
            }
        });
    }

    /**
     * Wait for the end of the process, and of its connection: the database sees a moment later that it is gone
     *
     * @return int The signal that ended it: SIGTERM when its work was over, SIGUSR1 after an error
     */
    public static function end(int $child): int
    {
        pcntl_waitpid($child, $status);
        for ($tries = 0; $tries < 500 && DB::table('pg_locks')->where('locktype', 'advisory')->where('objsubid', 2)->whereRaw('classid::bigint IN (?, ?)', [AdvisoryLocks::NEW_FILE, AdvisoryLocks::FINISH_FILMS])->whereRaw('database = (SELECT oid FROM pg_database WHERE datname = current_database())')->exists(); $tries++) {
            usleep(10_000);
        }

        return pcntl_wtermsig($status);
    }
}
