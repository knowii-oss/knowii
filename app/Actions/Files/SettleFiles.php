<?php

namespace App\Actions\Files;

use App\Contracts\Files\SettlesFiles;
use App\Models\LooseFile;
use App\Support\AdvisoryLocks;
use App\Support\Files\FilePlaces;
use App\Support\Files\LooseFiles;
use App\Support\Files\NewLines;
use App\Support\UnusedPages;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The files that still have to go (#1943, ADR 0100). A run takes a line by moving its next try before it touches the file: another run
 * leaves this line alone, and the line of a run that was killed comes back by itself.
 */
final class SettleFiles implements SettlesFiles
{
    private const int CHUNK = 500;

    /**
     * When the line of a run that was killed comes back. No wait after a refusal has this length: so a run knows which lines it still holds
     */
    private const int CLAIM_MINUTES = 10;

    final public function settle(int $seconds = self::SECONDS): array
    {
        $end = LooseFiles::in($seconds);
        // Before the rest: what a writer left goes in this run
        rescue(static fn () => self::endStoppedWriters());
        // First, for half of the time at most: a day with many files never keeps the pages waiting
        [$pages, $endOfPages] = [0, LooseFiles::in(intdiv($seconds, 2))];
        do {
            // An error of the pages, or of one place, leaves the others their run
            $deleted = rescue(static fn (): int => UnusedPages::delete(UnusedPages::find(self::CHUNK), $endOfPages), 0);
            $pages += $deleted;
        } while ($deleted === self::CHUNK && hrtime(true) < $endOfPages);

        $gone = 0;
        // Each open place gets its part of the time: a slow one never holds up the others
        for ($places = self::places(); $places !== [] && hrtime(true) < $end; $places = $next) {
            $next = [];
            foreach ($places as $number => $place) {
                $endOfPlace = (int) hrtime(true) + intdiv(max(0, $end - (int) hrtime(true)), count($places) - $number);
                [$count, $isMore] = rescue(static fn (): array => self::settlePlace($place, $endOfPlace), [0, false]);
                $gone += $count;
                if ($isMore) {
                    $next[] = $place;
                }
            }
        }

        $result = ['gone' => $gone, 'waiting' => LooseFile::query()->stillThere()->count(), 'pages' => $pages];
        if ($gone > 0) {
            Log::info('Files of deleted content are gone', $result);
        }

        return $result;
    }

    /**
     * The new files whose writer is not alive any more, an hour after it began: they have to go. A writer that is alive holds the lock of its
     * line. When its connection to the database was lost, the disk still takes its bytes.
     */
    private static function endStoppedWriters(): void
    {
        $lines = LooseFile::query()->where('state', LooseFile::NEW)->where('next_try_at', '<=', now())->whereNotIn(DB::raw('id % 2147483647'), static fn (QueryBuilder $locks): QueryBuilder => $locks->from('pg_locks')->selectRaw('objid::bigint')
            ->where('locktype', 'advisory')->whereRaw('database = (SELECT oid FROM pg_database WHERE datname = current_database()) AND classid::bigint = ?', [AdvisoryLocks::NEW_FILE]))
            ->orderBy('next_try_at')->limit(self::CHUNK)->get(['id', 'place', 'path', 'created_at']);
        $stopped = [];
        foreach ($lines as $line) {
            $next = self::nextLook($line);
            $next === null ? $stopped[] = $line->id : LooseFile::query()->whereKey($line->id)->where('state', LooseFile::NEW)->update(['next_try_at' => $next]);
        }
        if ($stopped !== []) {
            // A line that somebody holds is for the next run
            $lines = LooseFile::query()->whereKey($stopped)->where('state', LooseFile::NEW)->select('id')->lock('for update skip locked');
            $count = LooseFile::query()->whereIn('id', $lines)->update(['state' => LooseFile::GOING, 'next_try_at' => now()]);
            Log::info('Writers stopped before the row of their file was there', ['files' => $count]);
        }
    }

    /**
     * When somebody asks again whether the writer of this file is alive. Null: it is not
     */
    private static function nextLook(LooseFile $line): ?Carbon
    {
        try {
            if (LooseFiles::isOpen($line->place)) {
                $last = FilePlaces::lastByteAt($line->place, $line->path);
                $age = $last === null ? null : now()->getTimestamp() - $last;

                // The clock of another server can be a bit ahead. A time that is far ahead is no sign of life
                return $age !== null && abs($age) < NewLines::MINUTES * 60 ? now()->addSeconds(NewLines::MINUTES * 60 - $age) : null;
            }
        } catch (Throwable) {
            // Nobody knows its last byte now, as at a place that is closed
        }

        // After a day, the file waits for its place as each other one, and `app:health` names it
        return $line->created_at->isAfter(now()->subDay()) && FilePlaces::has($line->place) ? now()->addMinutes(self::CLAIM_MINUTES) : null;
    }

    /**
     * The open places with a line whose moment came
     *
     * @return list<string>
     */
    private static function places(): array
    {
        $open = [];
        foreach (self::due()->distinct()->get(['place']) as $line) {
            $place = $line->place;
            if (LooseFiles::isOpen($place)) {
                $open[] = $place;
            } elseif (! FilePlaces::has($place)) {
                // The place said that they are gone, then it left the settings: nobody can ask it again
                LooseFile::query()->where('state', LooseFile::GOING)->where('place', $place)->whereNotNull('gone_at')->delete();
            }
        }

        return $open;
    }

    /**
     * @return array{0: int, 1: bool} How many files are gone, and whether the place can have more lines
     */
    private static function settlePlace(string $place, int $end): array
    {
        $until = now()->addMinutes(self::CLAIM_MINUTES);
        $lines = DB::transaction(static function () use ($place, $until): Collection {
            $lines = self::due()->where('place', $place)->orderBy('next_try_at')->limit(self::CHUNK)->lock('for update skip locked')->get(['id', 'path', 'gone_at']);
            LooseFile::query()->whereKey($lines->modelKeys())->update(['next_try_at' => $until]);

            return $lines;
        });
        [$again, $first] = $lines->partition(static fn (LooseFile $line): bool => $line->gone_at !== null);
        $gone = LooseFiles::take($place, self::paths($first), $end);
        LooseFiles::take($place, self::paths($again), $end, isAgain: true);
        // What nobody asked, because the time was over or the place went away, is for the next run
        LooseFile::inOrder(LooseFile::query()->whereKey($lines->modelKeys())->where('next_try_at', $until))->update(['next_try_at' => now()]);

        return [$gone, $lines->count() === self::CHUNK && LooseFiles::isOpen($place)];
    }

    /**
     * The lines whose moment came. No line waits for longer than the second look: a later moment is of a clock that was ahead
     *
     * @return Builder<LooseFile>
     */
    private static function due(): Builder
    {
        return LooseFile::query()->where('state', LooseFile::GOING)->where(static fn (Builder $moment): Builder => $moment
            ->where('next_try_at', '<=', now())->orWhere('next_try_at', '>', now()->addMinutes(LooseFiles::AGAIN_MINUTES + 1)));
    }

    /**
     * @param  Collection<int, LooseFile>  $lines
     * @return list<string>
     */
    private static function paths(Collection $lines): array
    {
        return array_values($lines->map(static fn (LooseFile $line): string => $line->path)->all());
    }
}
