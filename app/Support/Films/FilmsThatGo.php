<?php

namespace App\Support\Films;

use App\Actions\Events\ReplayChange;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiReplayState;
use App\Jobs\TellAboutFilms;
use App\Models\Event;
use App\Models\Replay;
use App\Support\Files\LooseFiles;
use App\Support\StorageUse;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The films that show somebody who went out, and that cannot be made again (#1941, ADR 0104, point 4). Each one is offline from that moment
 * on, and it is deleted at `replays.goes_at`. In this time the people who run the event can cut the person out with another tool and add
 * the result, or delete the replay. A second person who goes out moves no date.
 *
 * A replay with somebody who did not agree (ReplayRequests) has a day too: without an answer it goes offline then, and is not deleted.
 * `prune` and `takeOffline` are the one place where the time ends: each minute with `rooms:settle`, and each night with `retention:prune`. They can run late,
 * twice, and at the same moment as an act of the team: the row of the event puts them in order, and whoever comes second finds another
 * replay there (ReplayChange).
 */
final class FilmsThatGo
{
    public const int DAYS = 7;

    /**
     * The people who run the event hear it once more this long before the end
     */
    public const int REMINDER_DAYS = 2;

    /**
     * Nothing of a film: for the row of a replay whose film goes
     */
    public const array NO_FILM = [
        'disk' => null, 'path' => null, 'size_bytes' => null, 'duration_ms' => null, 'missing_ms' => null, 'made_again_at' => null,
        'published_at' => null, 'published_by_id' => null, 'taken_out_at' => null, 'goes_at' => null, 'goes_told' => 0,
    ];

    /**
     * The first person went out of this film at this moment, and it cannot be made again
     */
    public static function begin(Replay $film, CarbonInterface $at): void
    {
        $film->update(['published_at' => null, 'published_by_id' => null, 'taken_out_at' => $at, 'goes_at' => $at->copy()->addDays(self::DAYS), 'goes_told' => 0]);
    }

    /**
     * The film goes now, in the transaction of the caller, and the row says why there is none
     */
    public static function end(Replay $film): void
    {
        self::letGo($film);
        $film->update([...self::NO_FILM, 'state' => KnowiiReplayState::Failed, 'failed_reason' => KnowiiFilmProblem::TakenOut]);
    }

    /**
     * The file goes after the commit, and nobody is in a film that is not there
     */
    public static function letGo(Replay $film): void
    {
        LooseFiles::goingOne($film->disk, $film->path);
        $film->people()->delete();
    }

    /**
     * From its last day on nobody gets the film, also when what deletes it did not run yet
     */
    public static function isOver(Replay $film): bool
    {
        return $film->goes_at !== null && $film->goes_at->lte(now());
    }

    public static function prune(bool $isDryRun): int
    {
        $over = Replay::query()->where('goes_at', '<=', now())->with('event.community')->orderBy('goes_at')->orderBy('id');

        return $isDryRun ? $over->count() : $over->get()
            // One that fails now does not hold the others: the next minute tries it again
            ->filter(static fn (Replay $film): bool => rescue(static fn (): bool => self::endOne($film), false) === true)->count();
    }

    /**
     * The day of a request without an answer. Also for a replay that is made again: it does not come back by itself then
     */
    public static function takeOffline(bool $isDryRun): int
    {
        $over = Event::query()->whereHas('openReplayRequests', static fn (Builder $asked): Builder => $asked->where('due_at', '<=', now()))
            ->whereHas('replay', static fn (Builder $replay): Builder => $replay->whereNotNull('published_at'))->orderBy('id');

        return $isDryRun ? $over->count() : $over->get()->filter(static fn (Event $event): bool => rescue(static fn (): bool => self::takeOfflineOf($event), false) === true)->count();
    }

    /**
     * @return bool False: nobody has to answer first, or the members do not have it in any case
     */
    public static function takeOfflineOf(Event $event): bool
    {
        $change = DB::transaction(static function () use ($event): ?ReplayChange {
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->first();
            if ($locked?->replay?->published_at === null || ! ReplayRequests::isHeld($locked)) {
                return null;
            }

            return ReplayChange::in($locked, static function (Event $locked, ?Replay $replay): void {
                $replay?->update(['published_at' => null, 'published_by_id' => null]);
            });
        }, 3);
        $change?->tell();

        return $change !== null;
    }

    /**
     * @return bool False: somebody was faster
     */
    private static function endOne(Replay $film): bool
    {
        $change = null;
        StorageUse::record($film->event->community, static function () use ($film, &$change): ?Replay {
            $event = Event::query()->whereKey($film->event_id)->lockForUpdate()->first();
            if ($event?->replay()->whereKey($film->id)->where('goes_at', '<=', now())->exists() !== true) {
                return null;
            }
            $isTold = $event->replay?->goes_told !== 0;
            $change = ReplayChange::in($event, static fn (Event $event, ?Replay $replay) => $replay === null ? null : self::end($replay));
            if (! $isTold) {
                // The server was away for the whole time, and the team never heard the day: it hears why there is no film
                TellAboutFilms::dispatch($film->id);
            }

            return $event->replay;
        });
        $change?->tell();

        return $change !== null;
    }
}
