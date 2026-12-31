<?php

namespace App\Actions\Films;

use App\Contracts\Films\FilmMaker;
use App\Contracts\Films\FinishesFilms;
use App\Enums\KnowiiFileKind;
use App\Enums\KnowiiFilmPhase;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiReplayState;
use App\Exceptions\BusinessException;
use App\Exceptions\FilmMakerException;
use App\Exceptions\StorageUnavailableException;
use App\Jobs\TellAboutFilms;
use App\Models\Event;
use App\Models\Recording;
use App\Models\Replay;
use App\Support\AdvisoryLocks;
use App\Support\Files\FilePlaces;
use App\Support\Files\LooseFiles;
use App\Support\Files\NewFile;
use App\Support\Films\FilmMaking;
use App\Support\Films\FilmOrder;
use App\Support\Films\FilmSettings;
use App\Support\Films\FilmState;
use App\Support\Films\FilmWork;
use App\Support\Films\MediaDisk;
use App\Support\StorageUse;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Stores each film that is done (#1939): the check, the copy to the place of the community, and the row. The scheduler runs it each minute in
 * the background, because a copy can take longer than a job may.
 *
 * The last transaction asks two things under its locks: does the replay still wait for this film, and is what it was made from still the same
 * (FilmWork::isOfNow)? Somebody who deleted their account while the film was copied is in no film that is stored after it.
 */
class FinishFilms implements FinishesFilms
{
    /**
     * More than this is missing: the film is made once more before it is stored
     */
    private const int MISSING_MS = 30_000;

    private const int MISSING_PERCENT = 2;

    final public function finish(): ?int
    {
        if (! FilmSettings::areSet()) {
            return 0;
        }
        // A session advisory lock: a run that was killed holds nothing
        $lock = DB::selectOne('select pg_try_advisory_lock(?, ?) as locked', [AdvisoryLocks::FINISH_FILMS, 0]);
        if (! is_object($lock) || ($lock->locked ?? false) !== true) {
            return null;
        }
        try {
            $stored = 0;
            $done = Replay::query()->where('state', KnowiiReplayState::Making)->where('progress', 100)->orderBy('id');
            foreach ($done->clone()->pluck('id') as $id) {
                // The copy of the one before can have taken minutes
                $film = $done->clone()->with('event.community')->whereKey($id)->first();
                $stored += $film !== null && rescue(static fn (): bool => self::finishOne($film), false) ? 1 : 0;
            }

            return $stored;
        } finally {
            DB::select('select pg_advisory_unlock(?, ?)', [AdvisoryLocks::FINISH_FILMS, 0]);
        }
    }

    private static function finishOne(Replay $film): bool
    {
        try {
            $state = app(FilmMaker::class)->state($film->cuid);
        } catch (FilmMakerException) {
            // The film is there: the next run asks again
            return false;
        }
        if ($state?->phase !== KnowiiFilmPhase::Done || $state->order !== $film->work_sum) {
            FilmMaking::take($film, $state);

            return false;
        }
        if ($film->missing_ms === null && ($state->missingMs > self::MISSING_MS || $state->missingMs * 100 > $state->lengthMs * self::MISSING_PERCENT)) {
            // The same order would give the same film, so its folder goes
            FilmMaking::forget($film->cuid);
            FilmMaking::change($film, ['state' => KnowiiReplayState::Waiting, 'missing_ms' => $state->missingMs, 'next_try_at' => now()->addMinutes(FilmMaking::LATER_MINUTES)]);
            Log::warning('Something is missing in a film: it is made once more', ['replay' => $film->cuid, 'missing_ms' => $state->missingMs]);

            return false;
        }
        $path = FilmWork::fileOf($film->cuid, $state);
        if ($path === null) {
            FilmMaking::forget($film->cuid);
            FilmMaking::failed($film);

            return false;
        }

        return self::copy($film, $state, $path);
    }

    private static function copy(Replay $film, FilmState $state, string $path): bool
    {
        $community = $film->event->community;
        try {
            app(MediaDisk::class)->assertRoom($state->bytes);
            $new = FilePlaces::forNew($community, KnowiiFileKind::Films, "films/{$community->cuid}/".Str::lower(Str::random(40)).'.mp4');
        } catch (StorageUnavailableException|BusinessException $exception) {
            // The film waits where it is, and that is no try
            FilmMaking::change($film, ['failed_reason' => $exception instanceof StorageUnavailableException ? KnowiiFilmProblem::NoPlace : KnowiiFilmProblem::NoSpace]);

            return false;
        }

        $stored = $problem = null;
        try {
            if (FilmMaking::change($film, ['work_path' => $new->path, 'failed_reason' => $film->failed_reason])) {
                $isWritten = $new->write(new File($path));
                $stored = $isWritten ? self::store($film, $state, $new) : null;
                $problem = $isWritten ? null : KnowiiFilmProblem::NoSpace;
            }
        } catch (StorageUnavailableException) {
            $problem = KnowiiFilmProblem::NoPlace;
        } catch (ModelNotFoundException) {
            // The community was deleted while the film was copied: nobody waits for it
        } finally {
            if ($stored === null) {
                $new->giveUp();
            }
        }
        if ($stored === null) {
            if ($problem !== null) {
                FilmMaking::change($film, ['failed_reason' => $problem]);
            }

            return false;
        }

        FilmMaking::forget($film->cuid);
        FilmMaking::tell($stored);
        Log::info('A film is stored', ['replay' => $film->cuid, 'size_bytes' => $state->bytes, 'duration_ms' => $state->lengthMs, 'missing_ms' => $stored->missing_ms]);

        return true;
    }

    /**
     * @return ?Replay Null: nobody waits for this film any more, or it was made from something else than what is there now
     */
    private static function store(Replay $film, FilmState $state, NewFile $new): ?Replay
    {
        $missing = $state->missingMs + (int) FilmOrder::ofEvent($film->event_id)?->missingMs;

        return StorageUse::record($film->event->community, static function () use ($film, $state, $new, $missing): ?Replay {
            Event::query()->whereKey($film->event_id)->lockForUpdate()->first(['id']);
            $now = Replay::query()->whereKey($film->id)->lockForUpdate()->first();
            // Who deletes their account changes these rows: they wait for this transaction, or were here before it
            Recording::query()->where('event_id', $film->event_id)->orderBy('id')->lockForUpdate()->get(['id']);
            if ($now?->state !== KnowiiReplayState::Making || $now->work_path !== $new->path || ! FilmWork::isOfNow($now)) {
                return null;
            }

            LooseFiles::goingOne($now->disk, $now->path);
            $now->update([
                'state' => KnowiiReplayState::Ready,
                'disk' => $new->place,
                'path' => $new->path,
                'size_bytes' => $state->bytes,
                'duration_ms' => $state->lengthMs,
                'missing_ms' => $missing,
                'progress' => null, 'failed_reason' => null, 'work_path' => null, 'work_order' => null, 'work_sum' => null,
                'tries' => 0, 'waiting_since' => null, 'next_try_at' => null,
            ]);
            foreach ($state->recordings as $recording => $from) {
                Recording::query()->where('event_id', $film->event_id)->where('cuid', $recording)->update(['film_from_ms' => $from]);
            }
            $new->named();
            TellAboutFilms::dispatch($now->id);

            return $now;
        });
    }
}
