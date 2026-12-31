<?php

namespace App\Support\Files;

use App\Exceptions\StorageUnavailableException;
use App\Models\LooseFile;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The files that have to go (#1943, ADR 0100). The transaction in which a row goes, or stops naming a file, writes one line for each file
 * here. After its commit the files go at once. What stays, because its place is away or because the process stopped, is for
 * `storage:settle` (SettleFiles). So a delete that is committed always ends, and nothing of it is forgotten.
 */
final class LooseFiles
{
    /**
     * A write that began before the delete can end after it: the place is asked a second time
     */
    public const int AGAIN_MINUTES = 60;

    /**
     * After this many tries the operator reads about a file: half an hour after the delete
     */
    private const int MANY_TRIES = 4;

    /**
     * A copy that the operator has to look at: the row of the file names another place
     */
    private const string ELSEWHERE = 'The database says that this file is at the place';

    /**
     * How many lines one statement takes
     */
    private const int CHUNK = 500;

    /**
     * These files have to go. Call it in the transaction in which their row goes or stops naming them, after the row: the lines have the
     * last locks of everybody. A path that ends with "/" is a folder with all that is in it, for an owner that is gone for good
     *
     * @param  array<string, list<string>>  $files  The paths for each place
     */
    public static function going(array $files): void
    {
        $files = array_filter(array_map(static fn (array $paths): array => array_values(array_unique($paths)), $files));
        if ($files === []) {
            return;
        }
        // The first minute is for the process that writes the lines
        [$now, $next, $rows] = [now(), now()->addMinute(), []];
        foreach ($files as $place => $paths) {
            foreach ($paths as $path) {
                $rows[] = ['place' => $place, 'path' => $path, 'state' => LooseFile::GOING, 'gone_at' => null, 'tries' => 0, 'problem' => null, 'next_try_at' => $next, 'created_at' => $now];
            }
        }
        // One order for everybody
        usort($rows, static fn (array $one, array $other): int => [$one['place'], $one['path']] <=> [$other['place'], $other['path']]);
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            LooseFile::query()->upsert($chunk, ['place', 'path'], ['state', 'gone_at', 'tries', 'problem', 'next_try_at']);
        }
        // A writer that adds a file below a folder that goes, or one of these files at another place, gets no row for it
        DB::update(<<<'SQL'
            UPDATE loose_files SET state = ?, next_try_at = ? WHERE id IN (
                SELECT l.id FROM loose_files l WHERE l.state = ? AND EXISTS (
                    SELECT FROM json_array_elements_text(?::json) AS going (path) WHERE l.path = going.path OR (right(going.path, 1) = '/' AND starts_with(l.path, going.path))
                ) ORDER BY l.place, l.path FOR UPDATE)
            SQL, [LooseFile::GOING, $next, LooseFile::NEW, json_encode(array_column($rows, 'path'), JSON_THROW_ON_ERROR)]);
        self::takeAfterCommit($files);
    }

    /**
     * These files have their lines: they go once the transaction is over, in the time of the request (DeleteTime)
     *
     * @param  array<string, list<string>>  $files  The paths for each place
     */
    public static function takeAfterCommit(array $files): void
    {
        // The rows are gone: an error here is no error of the delete
        DB::afterCommit(static fn () => rescue(static fn () => app(DeleteTime::class)->run(static function (int $end) use ($files): void {
            foreach ($files as $place => $paths) {
                self::take($place, $paths, $end);
            }
        })));
    }

    /**
     * The one file that a row named until now, or none
     */
    public static function goingOne(?string $place, ?string $path): void
    {
        self::going($place === null || $path === null ? [] : [$place => [$path]]);
    }

    /**
     * Take the files of these lines away. A line stays as long as its file can be there
     *
     * @param  list<string>  $paths
     * @param  int  $end  When to stop (`in`)
     * @param  bool  $isAgain  The place said an hour ago that they are gone: when it says it again, their lines end
     * @return int How many are gone
     */
    public static function take(string $place, array $paths, int $end, bool $isAgain = false): int
    {
        $count = 0;
        foreach (array_chunk($paths, self::CHUNK) as $chunk) {
            // The lines of a place that is away, or that belongs to another instance, wait. That is no try
            if (hrtime(true) > $end || ! PlaceState::of($place)->tell()->writes) {
                break;
            }
            $named = StoredFiles::placesOf($chunk);
            $kept = $problems = $free = [];
            foreach ($chunk as $path) {
                $at = $named[$path] ?? null;
                if (self::isNamed($place, $path, $at)) {
                    $kept[] = $path;

                    continue;
                }
                $problem = $at === null ? null : self::onlyHere($place, $at, $path);
                $problem === null ? $free[] = $path : $problems[$path] = $problem;
            }
            $answers = FilePlaces::take($place, $free, $end);
            if (! self::isOpen($place)) {
                // It went away in the middle: nothing that it said counts
                break;
            }
            $gone = array_keys($answers, null, true);
            self::write($place, $gone, $kept, [...$problems, ...array_filter($answers, is_string(...))], $isAgain);
            $count += count($gone);
        }

        return $count;
    }

    /**
     * The end of a work that lasts so many seconds
     */
    public static function in(int $seconds): int
    {
        return (int) hrtime(true) + $seconds * 1_000_000_000;
    }

    /**
     * @param  list<string>  $gone
     * @param  list<string>  $kept
     * @param  array<string, string>  $problems  By the path
     */
    private static function write(string $place, array $gone, array $kept, array $problems, bool $isAgain): void
    {
        $kept = $kept === [] ? [] : self::keep($place, $kept);
        if ($kept !== []) {
            Log::error('A file that had to go has a row, so it stays', ['place' => $place, 'path' => $kept[0], 'files' => count($kept)]);
        }
        if ($isAgain && $gone !== []) {
            // A line that began again in between has a new file, which nobody asked about
            LooseFile::inOrder(self::lines($place, $gone)->whereNotNull('gone_at'))->delete();
        } elseif ($gone !== []) {
            LooseFile::inOrder(self::lines($place, $gone))->update(['gone_at' => now(), 'tries' => 0, 'problem' => null, 'next_try_at' => now()->addMinutes(self::AGAIN_MINUTES)]);
        }
        foreach ($problems as $path => $problem) {
            // After 1, 5 and 30 minutes, then each hour
            DB::update('UPDATE loose_files SET gone_at = NULL, tries = tries + 1, problem = ?, next_try_at = ?::timestamp + make_interval(mins => (ARRAY[1, 5, 30, 60])[least(tries, 3) + 1]) WHERE state = ? AND place = ? AND path = ?', [$problem, now()->toDateTimeString(), LooseFile::GOING, $place, $path]);
        }
        if ($problems !== []) {
            Log::error('Files that a delete could not take are still on their disk', ['disk' => $place, 'path' => array_key_first($problems), 'reason' => $problems[array_key_first($problems)], 'files' => count($problems)]);
        }
    }

    /**
     * These files have a row, so their lines end. The rows are asked again under the lock of the lines: a delete that takes a row at this
     * moment wrote its line before, and the line stays, or it waits and writes the line again
     *
     * @param  list<string>  $paths
     * @return list<string> The ones that have a row
     */
    private static function keep(string $place, array $paths): array
    {
        return DB::transaction(static function () use ($place, $paths): array {
            $held = self::lines($place, $paths)->orderBy('path')->lock('for update')->get(['id', 'path']);
            $named = StoredFiles::placesOf(array_values($held->map(static fn (LooseFile $line): string => $line->path)->all()));
            $kept = $held->filter(static fn (LooseFile $line): bool => self::isNamed($place, $line->path, $named[$line->path] ?? null));
            LooseFile::query()->whereKey($kept->modelKeys())->delete();

            return array_values($kept->map(static fn (LooseFile $line): string => $line->path)->all());
        });
    }

    /**
     * Whether a row names this file here. A folder has a row as long as its owner has one
     */
    private static function isNamed(string $place, string $path, ?string $at): bool
    {
        return $at === $place || ($at !== null && str_ends_with($path, '/'));
    }

    /**
     * Which files of a folder have a line at this place: by themselves, or because their folder has one
     *
     * @return Closure(string): bool
     */
    public static function at(string $place, string $folder): Closure
    {
        /** @var list<string> $lines */
        $lines = LooseFile::query()->toBase()->where('place', $place)->where('path', 'like', $folder.'/%')->pluck('path')->all();
        $paths = array_flip($lines);

        return static function (string $path) use ($paths): bool {
            for ($is = isset($paths[$path]); ! $is && $paths !== [] && str_contains($path, '/'); $is = isset($paths[$path.'/'])) {
                $path = dirname($path);
            }

            return $is;
        };
    }

    /**
     * The files that wait for longer than a day, or whose place refused them again and again: one sentence for each place. And the new ones
     * that are older than a day: a process holds them, or nobody ends them
     *
     * @return list<string>
     */
    public static function problems(): array
    {
        $late = LooseFile::query()->stillThere()->toBase()
            ->where(static fn (QueryBuilder $query): QueryBuilder => $query->where('created_at', '<', now()->subDay())->orWhere('tries', '>=', self::MANY_TRIES))
            ->groupBy('place')->orderBy('place')->selectRaw('place, count(*) AS files, coalesce(min(id) FILTER (WHERE problem IS NOT NULL), min(id)) AS first')->get();
        $problems = [];
        /** @var object{place: string, files: int, first: int} $row */
        foreach ($late as $row) {
            $line = LooseFile::query()->findOrFail($row->first);
            $problems[] = number_format($row->files).($row->files === 1 ? ' deleted file or folder is' : ' deleted files or folders are')." still at the place \"{$row->place}\", for example {$line->path} since {$line->created_at->toDateTimeString()}. ".match (true) {
                $line->problem === null => 'Nothing to do when the place is open and the scheduler runs: storage:settle deletes what waits.',
                str_starts_with($line->problem, self::ELSEWHERE) => $line->problem,
                default => 'The last try said: '.rtrim($line->problem, '.').'. It is tried again each hour. Look at the disk with dmesg, and at the owner and the rights of the file and its folder. When the disk never gives it up: php artisan storage:settle --forget=\''.$line->place.':'.$line->path.'\'',
            };
        }
        $old = static fn (): Builder => LooseFile::query()->where('state', LooseFile::NEW)->where('created_at', '<', now()->subDay())->orderBy('id');
        foreach ([
            'its process is alive. When nobody uploads and no film is made, restart the workers: the file goes then.' => $old()->whereIn(DB::raw(NewLines::KEY), NewLines::held(...))->first(),
            'no process writes it any more. Does the scheduler run? storage:settle takes the file away.' => $old()->whereNotIn(DB::raw(NewLines::KEY), NewLines::held(...))->first(),
        ] as $why => $new) {
            if ($new !== null) {
                $problems[] = "The new file {$new->path} at the place \"{$new->place}\" has no row since {$new->created_at->toDateTimeString()}, and {$why}";
            }
        }

        return $problems;
    }

    /**
     * Whether this instance can delete there now: each time another answer
     *
     * @phpstan-impure
     */
    public static function isOpen(string $place): bool
    {
        return PlaceState::of($place)->writes;
    }

    /**
     * @param  list<string>  $paths
     * @return Builder<LooseFile>
     */
    private static function lines(string $place, array $paths): Builder
    {
        return LooseFile::query()->where('state', LooseFile::GOING)->where('place', $place)->whereIn('path', $paths);
    }

    /**
     * A row names this file at another place. Why this copy can be the only one, or null
     */
    private static function onlyHere(string $place, string $at, string $path): ?string
    {
        try {
            $size = FilePlaces::find($place, $path)?->size();
            if ($size === null || FilePlaces::find($at, $path)?->size() === $size) {
                return null;
            }
        } catch (Throwable $e) {
            return self::ELSEWHERE." \"{$at}\". This copy stays until the other one is there for sure. ".($e instanceof StorageUnavailableException ? $e->problem : $e->getMessage());
        }

        return self::ELSEWHERE." \"{$at}\", and it is not there with the same size. This copy stays: it can be the only good one. Copy it to the same path at \"{$at}\", and it goes from here by itself.";
    }
}
