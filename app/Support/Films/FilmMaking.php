<?php

namespace App\Support\Films;

use App\Contracts\Films\FilmMaker;
use App\Contracts\Notifications\PrunesNotifications;
use App\Enums\KnowiiFilmPhase;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiFilmRefusal;
use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiReplayState;
use App\Events\Events\ReplayChanged;
use App\Exceptions\BusinessException;
use App\Exceptions\FilmMakerException;
use App\Exceptions\FilmMakerRejectedException;
use App\Exceptions\FilmMakerUnavailableException;
use App\Jobs\HoldFilmsBack;
use App\Jobs\TellAboutFilms;
use App\Models\Event;
use App\Models\Recording;
use App\Models\Replay;
use App\Models\RoomSession;
use App\Support\Retention;
use App\Support\Rooms\RecordingParts;
use App\Support\Rooms\Recordings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The films of the recordings, from the end of a session until the film maker has made one (#1939). The row of the replay says where a film
 * is: `waiting`, `making`, and then `ready` (App\Actions\Films\FinishFilms) or `failed`. Its first film has all recordings of the event, and
 * each later one the same recordings (FilmWork::recordingsOf).
 *
 * `rooms:settle` makes one step each minute, and never waits for the film maker. Every step can run twice: a row changes only when it still
 * is what the step read.
 *
 * 1. The live room comes first: a session that opens stops the film. After two hours a film is made beside the sessions.
 * 2. A film that fails has three tries. A film that waits for a machine, or for files that are away, counts none.
 * 3. A film that is stored is never made again by itself: the members would lose it for that time.
 * 4. A session that is recorded after the film is in no film until the team asks for a newer one (`nextOf`, MakeNextReplay).
 */
final class FilmMaking
{
    public const int TRIES = 3;

    /**
     * Before the last try, and before the second film of a session where something is missing
     */
    public const int LATER_MINUTES = 10;

    /**
     * After this time a film does not wait for the sessions of other events any more
     */
    public const int WAITS_FOR_SESSIONS_HOURS = 2;

    /**
     * How long one step gives out orders, when the film maker refuses them slowly
     */
    private const int ORDER_SECONDS = 20;

    /**
     * The most that a film takes
     */
    private const int BYTES_PER_HOUR = 950_000_000;

    /**
     * The replay changes for the team at each step of this many percent
     */
    private const int PROGRESS_STEP = 5;

    /**
     * The step of `holdBack` at this moment, after the transaction of the caller
     */
    public static function holdBackNow(): void
    {
        if (FilmSettings::areSet()) {
            HoldFilmsBack::dispatch();
        }
    }

    /**
     * Whether this server makes films now: it has the film maker and the recorder, and the recordings are on
     */
    public static function isOn(): bool
    {
        return FilmSettings::areSet() && Recordings::exist();
    }

    /**
     * Whether this stored film can be made again without somebody (#1941): this server makes films now, and each recording that is in the film
     * has all its files on the disk at this moment, for a day more at least. With one of them gone, the film would lose that session. One that
     * `recordings` only names, with no place in the film, does not count, and one where nothing is stored any more loses nothing
     * (FilmWork::recordingsWithFiles): its last day does not count. Whoever deleted their account and stays in it has no files any more: a new
     * film would lose them, and they stay for good (AccountDeletion::checkReplays)
     */
    public static function canMakeAgain(Replay $film): bool
    {
        $inFilm = (clone $film)->forceFill(['recordings' => self::partsOf($film)]);
        $names = array_keys($inFilm->recordings ?? []);

        return self::isOn() && $names !== []
            && FilmWork::recordingsOf($inFilm)->whereNotNull('ended_at')->count() === count($names)
            && RecordingParts::lastDayOf($inFilm)?->gt(now()->addDay()) === true
            && array_all($names, RecordingParts::isWhole(...))
            && $film->people()->whereNull('user_id')->doesntExist();
    }

    /**
     * What a newer film of this event would be made from (#1941): each recording with files, for a day more at least, when one of them is not in
     * the replay of now. Empty: nobody can ask for one. While a session is open or its files are checked, it is not known yet. A replay that is
     * full gets no newer one (`isFull`)
     *
     * @return Collection<int, Recording>
     */
    public static function nextOf(Event $event): Collection
    {
        $recordings = count(self::partsOf($event->replay)) < FilmOrder::MOST_RECORDINGS ? self::usableFor($event) : new Collection;

        return $recordings->contains(static fn (Recording $recording): bool => ! array_key_exists($recording->cuid, $event->replay->recordings ?? [])) ? $recordings : new Collection;
    }

    /**
     * Whether a recording with files cannot get in the replay of now, because that one has as many parts as a film can have
     */
    public static function isFull(Event $event): bool
    {
        $parts = self::partsOf($event->replay);

        return count($parts) >= FilmOrder::MOST_RECORDINGS && self::usableFor($event)->contains(static fn (Recording $recording): bool => ! isset($parts[$recording->cuid]));
    }

    /**
     * Each recording that has a place in this film, and where it begins
     *
     * @return array<string, int>
     */
    private static function partsOf(?Replay $film): array
    {
        return array_filter($film->recordings ?? [], static fn (?int $from): bool => $from !== null);
    }

    /**
     * Each recording of this event that a film could be made from: with all its files, for a day more at least
     *
     * @return Collection<int, Recording>
     */
    private static function usableFor(Event $event): Collection
    {
        if ($event->replay?->source !== KnowiiReplaySource::Recording || $event->replay->recordings === null || ! self::isOn() || self::isRecorded(self::firstOf($event->id))) {
            return new Collection;
        }

        return FilmWork::recordingsWithFiles(self::firstOf($event->id))->where('ended_at', '>', now()->subDays(Retention::recordingPartsDays() - 1))->get()
            ->filter(static fn (Recording $recording): bool => RecordingParts::isWhole($recording->cuid))->values();
    }

    /**
     * Whether the session of a recording is over and the next steps give it a replay (`begin`), also while the recorder closes its files
     *
     * @param  bool  $isChecked  Only a recording whose files are checked: something is in it for sure
     */
    public static function comesFor(int $event, bool $isChecked = false): bool
    {
        return self::isOn()
            && FilmWork::recordingsWithFiles(self::firstOf($event))->when($isChecked, static fn (Builder $files): Builder => $files->whereNotNull('parts_checked_at'))->exists()
            && RoomSession::query()->open()->where('event_id', $event)->doesntExist();
    }

    /**
     * Whether this event was recorded, and nothing is in it: nobody said yes, so there is no row of a replay that says why there is none
     */
    public static function isEmptyFor(int $event): bool
    {
        return self::isOn() && FilmWork::recordingsOf(self::firstOf($event))->exists() && FilmWork::recordingsWithFiles(self::firstOf($event))->doesntExist()
            && RoomSession::query()->open()->where('event_id', $event)->doesntExist();
    }

    /**
     * A film that nobody tried yet, for the row of its replay
     *
     * @return array{state: KnowiiReplayState, waiting_since: \DateTimeInterface, tries: int, next_try_at: null, failed_reason: null, missing_ms: null, made_again_at: null}
     */
    public static function fromTheStart(): array
    {
        return ['state' => KnowiiReplayState::Waiting, 'waiting_since' => now(), 'tries' => 0, 'next_try_at' => null, 'failed_reason' => null, 'missing_ms' => null, 'made_again_at' => null];
    }

    /**
     * The step of each minute
     */
    public static function settle(): void
    {
        // The last days first: no error of a film that is made holds them back
        FilmsThatGo::prune(false);
        ReplayRequests::settle();
        FilmsThatGo::takeOffline(false);
        FilmMessages::remind();
        self::begin();
        self::expire();
        if (! FilmSettings::areSet()) {
            self::letGo();

            return;
        }
        self::holdBack();
        foreach (self::pending()->where('state', KnowiiReplayState::Making)->where('progress', '<', 100)->get() as $film) {
            self::follow($film);
        }
        if (Recordings::exist() && ! self::pending()->where('state', KnowiiReplayState::Making)->where('progress', '<', 100)->exists()) {
            self::orderNext();
        }
    }

    /**
     * Stop each film that must not go on now, and delete what no film needs: a session opened, somebody deleted their account, or a replay
     * is gone. A job calls it at that moment, and `rooms:settle` each minute.
     *
     * A film maker that does not answer is asked once: the sessions wait for this step
     */
    public static function holdBack(): void
    {
        if (! FilmSettings::areSet()) {
            return;
        }
        // The folders first: a replay is there before its folder
        $folders = FilmWork::folders();
        $films = self::pending()->get()->keyBy('cuid');
        $answers = true;
        foreach ($films as $film) {
            if ($film->work_order !== null && ! FilmWork::isOfNow($film)) {
                // Its pieces can show somebody who is not in the next order
                $answers = self::forget($film->cuid, $answers);
                self::change($film, ['state' => KnowiiReplayState::Waiting, 'work_order' => null]);
            }
        }
        foreach ($folders as $name) {
            // Without the sum of its order, nobody knows who is in a folder
            if (! isset($films[$name]) || $films[$name]->work_order === null) {
                $answers = self::forget($name, $answers);
            }
        }
        if (! $answers) {
            return;
        }
        try {
            // Ask the film maker, and not the rows: the answer to an order can be lost, and then the row still waits
            $busy = $films[app(FilmMaker::class)->health()->busy] ?? null;
            if ($busy !== null && self::mustWait($busy)) {
                app(FilmMaker::class)->stop($busy->cuid);
                self::change($busy, ['state' => KnowiiReplayState::Waiting]);
            }
        } catch (FilmMakerException) {
            // The next look comes within a minute
        }
    }

    /**
     * The rows change only when the film is still where the caller saw it
     *
     * @param  array{state?: KnowiiReplayState, failed_reason?: ?KnowiiFilmProblem, progress?: int, work_order?: ?string, work_sum?: string, work_path?: string, tries?: int, next_try_at?: ?\DateTimeInterface, missing_ms?: int}  $values
     */
    public static function change(Replay $film, array $values): bool
    {
        $state = $values['state'] ?? $film->state;
        if ($state !== KnowiiReplayState::Making) {
            $values = [...$values, 'progress' => null, 'work_sum' => null, 'work_path' => null];
        }
        $isChanged = DB::transaction(static function () use ($film, $state, $values): bool {
            $isChanged = Replay::query()->whereKey($film->id)->where('state', $film->state)->where('work_sum', $film->work_sum)->where('work_path', $film->work_path)
                ->update(['failed_reason' => null, ...$values]) === 1;
            if ($isChanged && $state === KnowiiReplayState::Failed && $film->state !== KnowiiReplayState::Failed) {
                TellAboutFilms::dispatch($film->id);
            }

            return $isChanged;
        });
        if (! $isChanged) {
            return false;
        }
        $before = [$film->state, $film->failed_reason, intdiv((int) $film->progress, self::PROGRESS_STEP)];
        $film->refresh();
        if ($before !== [$film->state, $film->failed_reason, intdiv((int) $film->progress, self::PROGRESS_STEP)]) {
            self::tell($film);
        }

        return true;
    }

    /**
     * What the film maker says about the film goes into its row
     */
    public static function take(Replay $film, ?FilmState $state): void
    {
        match (true) {
            // It stopped by itself, for example because its memory was full: the same film would be sent for ever
            $state === null => self::failed($film),
            $state->order !== $film->work_sum => self::change($film, ['state' => KnowiiReplayState::Waiting]),
            // It could not read files that are away for now
            in_array($state->problem, [KnowiiFilmProblem::Broken, KnowiiFilmProblem::Empty], true) && FilmWork::isAway($film) => self::change($film, ['state' => KnowiiReplayState::Waiting, 'failed_reason' => KnowiiFilmProblem::NoPlace]),
            $state->problem === KnowiiFilmProblem::Broken => self::failed($film),
            $state->problem === KnowiiFilmProblem::Empty => self::change($film, ['state' => KnowiiReplayState::Failed, 'failed_reason' => KnowiiFilmProblem::Empty]),
            $state->phase === KnowiiFilmPhase::Failed => self::change($film, ['state' => KnowiiReplayState::Waiting, 'failed_reason' => $state->problem]),
            default => self::change($film, ['progress' => $state->progress()]),
        };
    }

    /**
     * One try is over without a film
     */
    public static function failed(Replay $film): void
    {
        $tries = $film->tries + 1;
        self::change($film, [
            'state' => $tries >= self::TRIES ? KnowiiReplayState::Failed : KnowiiReplayState::Waiting,
            'failed_reason' => KnowiiFilmProblem::Broken,
            'tries' => $tries,
            'next_try_at' => $tries === 1 ? null : now()->addMinutes(self::LATER_MINUTES),
        ]);
        Log::warning('A film was not made', ['replay' => $film->cuid, 'tries' => $tries]);
    }

    /**
     * Nothing works on this film any more, and nothing of it stays. A film maker that does not answer can write again: then the next look
     * finds the folder
     *
     * @param  bool  $answers  False: the film maker gave no answer a moment ago, so only the folder goes
     * @return bool Whether it answers
     */
    public static function forget(string $film, bool $answers = true): bool
    {
        try {
            if ($answers) {
                app(FilmMaker::class)->stop($film);
            }
        } catch (FilmMakerException $exception) {
            $answers = ! $exception instanceof FilmMakerUnavailableException;
        }
        FilmWork::delete($film);

        return $answers;
    }

    /**
     * Without the settings nobody works on a film, and nobody can be asked. What is left of one goes: a person of it can go meanwhile
     */
    private static function letGo(): void
    {
        $folders = FilmWork::isThere() ? FilmWork::folders() : [];
        if ($folders === []) {
            return;
        }
        foreach (self::pending()->whereNotNull('work_order')->get() as $film) {
            self::change($film, ['state' => KnowiiReplayState::Waiting, 'work_order' => null]);
        }
        array_map(FilmWork::delete(...), $folders);
    }

    /**
     * The people who run the event read the replay again
     */
    public static function tell(Replay $film): void
    {
        event(ReplayChanged::for($film->loadMissing('event')->event));
    }

    /**
     * A replay for each event whose recordings are over and checked. "There is no replay" from before a recording ends with it, and a link
     * stays. A film that can never be made again gives its place to a session that is not in it, whenever that one was recorded
     */
    private static function begin(): void
    {
        if (! Recordings::exist()) {
            return;
        }
        $new = Recording::query()->whereNotNull('started_at')->whereNotNull('ended_at')->whereNotNull('parts_checked_at')->whereNull('parts_deleted_at')->where('size_bytes', '>', 0)
            // A newer film that failed says nothing about the replay of now
            ->whereRaw("NOT EXISTS (SELECT 1 FROM replays WHERE replays.event_id = recordings.event_id AND NOT (replays.is_next AND replays.state = 'failed') AND NOT ("
                ."(replays.state IN ('none', 'failed') AND replays.updated_at < recordings.started_at) "
                ."OR (replays.state = 'failed' AND replays.failed_reason IN ('expired', 'empty') AND replays.recordings IS NOT NULL AND replays.recordings -> recordings.cuid IS NULL)))");
        foreach ($new->clone()->distinct()->pluck('event_id') as $id) {
            $film = DB::transaction(static function () use ($id, $new): ?Replay {
                $event = Event::query()->whereKey($id)->lockForUpdate()->first();
                if ($event === null || self::isRecorded(self::firstOf($event->id)) || ! $new->clone()->where('event_id', $event->id)->exists()) {
                    return null;
                }

                // A line that says "There is no film" is about the one of before. So is a day of publication: nobody saw this session yet
                app(PrunesNotifications::class)->forEventFilm($event);
                // A newer film that failed is not newer than this one. One that is on its way holds this step back (`$new`)
                app(PrunesNotifications::class)->forEventFilm($event, FilmMessages::KEY_OF_NEXT);
                $event->nextReplay?->delete();

                return $event->replay()->updateOrCreate([], [
                    'community_id' => $event->community_id, 'source' => KnowiiReplaySource::Recording, ...self::fromTheStart(),
                    'published_at' => null, 'published_by_id' => null, 'recordings' => null,
                ]);
            });
            if ($film !== null) {
                self::tell($film);
            }
        }
    }

    /**
     * The files of a recording have a last day. A film that is not there until then never comes, and one that failed has no other try. The
     * same when the last person of the files went: nothing is left to try again with
     */
    private static function expire(): void
    {
        $films = Replay::query()->where('source', KnowiiReplaySource::Recording)->orderBy('id')
            ->where(static fn (Builder $film): Builder => $film->whereIn('state', [KnowiiReplayState::Waiting, KnowiiReplayState::Making])
                ->orWhere(static fn (Builder $failed): Builder => $failed->where('state', KnowiiReplayState::Failed)->where('failed_reason', KnowiiFilmProblem::Broken)))
            ->whereRaw('NOT EXISTS (SELECT 1 FROM recordings WHERE recordings.event_id = replays.event_id AND started_at IS NOT NULL AND parts_deleted_at IS NULL '
                .'AND (replays.recordings IS NULL OR replays.recordings -> recordings.cuid IS NOT NULL))')->get();
        foreach ($films as $film) {
            self::change($film, ['state' => KnowiiReplayState::Failed, 'failed_reason' => KnowiiFilmProblem::Expired]);
        }
        $broken = Replay::query()->where('source', KnowiiReplaySource::Recording)->where('state', KnowiiReplayState::Failed)->where('failed_reason', KnowiiFilmProblem::Broken)->orderBy('id')
            ->whereRaw('NOT EXISTS (SELECT 1 FROM recordings WHERE recordings.event_id = replays.event_id AND started_at IS NOT NULL AND parts_deleted_at IS NULL AND (parts_checked_at IS NULL OR size_bytes > 0) '
                .'AND (replays.recordings IS NULL OR replays.recordings -> recordings.cuid IS NOT NULL))')->get();
        foreach ($broken as $film) {
            self::change($film, ['failed_reason' => KnowiiFilmProblem::Empty]);
        }
    }

    /**
     * Ask about the film that is made
     */
    private static function follow(Replay $film): void
    {
        try {
            $state = app(FilmMaker::class)->state($film->cuid);
        } catch (FilmMakerException) {
            self::change($film, ['state' => KnowiiReplayState::Waiting, 'failed_reason' => KnowiiFilmProblem::NoAnswer]);

            return;
        }
        self::take($film, $state);
    }

    /**
     * The film that waits longest gets its order, and one that failed comes after the others. A newer film of an event comes after all of them,
     * because its members have a replay
     */
    private static function orderNext(): void
    {
        $films = self::pending()->where('state', KnowiiReplayState::Waiting)
            ->where(static fn (Builder $due): Builder => $due->whereNull('next_try_at')->orWhere('next_try_at', '<=', now()))
            ->reorder('is_next')->orderBy('tries')->orderBy('waiting_since')->orderBy('id')->get();
        $end = now()->addSeconds(self::ORDER_SECONDS);
        foreach ($films as $film) {
            if (now()->gt($end)) {
                // The sessions wait for this step. A smaller film gets its try in the next minute
                return;
            }
            if (self::mustWait($film)) {
                continue;
            }
            if (FilmWork::isAway($film)) {
                self::change($film, ['failed_reason' => KnowiiFilmProblem::NoPlace]);

                continue;
            }
            if (self::isRecorded($film)) {
                continue;
            }
            try {
                if (self::order($film)) {
                    return;
                }
            } catch (BusinessException) {
                self::change($film, ['failed_reason' => KnowiiFilmProblem::NoSpace]);
            } catch (FilmMakerUnavailableException) {
                self::change($film, ['failed_reason' => KnowiiFilmProblem::NoAnswer]);

                return;
            }
        }
    }

    /**
     * @return bool Whether the film maker makes it now
     *
     * @throws BusinessException Too little space on the server
     * @throws FilmMakerUnavailableException
     */
    private static function order(Replay $film): bool
    {
        // The sum first: what changes after it is found before the film is stored
        $sum = FilmWork::sumOf($film);
        $order = FilmOrder::ofFilm($film);
        if ($order === null) {
            // An account that goes at this moment opens the check of the files again: then the film waits for it
            if (! self::isRecorded($film)) {
                self::change($film, ['state' => KnowiiReplayState::Failed, 'failed_reason' => FilmWork::recordingsOf($film)->exists() ? KnowiiFilmProblem::Empty : KnowiiFilmProblem::Expired]);
            }

            return false;
        }
        $bytes = 2 * intdiv($order->lengthMs * self::BYTES_PER_HOUR, 3_600_000);
        app(MediaDisk::class)->assertRoom($bytes);
        app(MediaDisk::class)->assertRoom($bytes, FilmWork::DISK);
        // Before the order goes out: its answer can be lost, and the folder is there all the same
        Replay::query()->whereKey($film->id)->where('state', KnowiiReplayState::Waiting)->update(['work_order' => $sum]);
        try {
            $state = self::send($film->cuid, $order);
        } catch (FilmMakerRejectedException $refusal) {
            if ($refusal->reason === KnowiiFilmRefusal::Space) {
                throw new BusinessException(MediaDisk::NO_ROOM);
            }
            if ($refusal->reason === KnowiiFilmRefusal::Busy) {
                return true;
            }
            if ($refusal->reason === KnowiiFilmRefusal::File) {
                // The rows say something else than the disk: the files are compared again
                FilmWork::recordingsOf($film)->whereNotNull('ended_at')->update(['parts_checked_at' => null]);
            }
            self::failed($film);

            return false;
        }
        if (! self::change($film, ['state' => KnowiiReplayState::Making, 'progress' => $state->progress(), 'work_order' => $sum, 'work_sum' => $state->order])) {
            // The replay is gone
            app(FilmMaker::class)->stop($film->cuid);

            return false;
        }
        Log::info('A film is made', ['replay' => $film->cuid, 'recordings' => count($order->content['recordings'])]);
        // A session can have opened since the last look, before there was something to stop
        if (self::mustWait($film)) {
            self::holdBack();
        }

        return true;
    }

    /**
     * @throws FilmMakerRejectedException|FilmMakerUnavailableException
     */
    private static function send(string $film, FilmOrder $order): FilmState
    {
        try {
            return app(FilmMaker::class)->make($film, $order);
        } catch (FilmMakerRejectedException $refusal) {
            if ($refusal->reason !== KnowiiFilmRefusal::Busy || $refusal->film === null) {
                throw $refusal;
            }
        }
        // No row says that this other film is made
        app(FilmMaker::class)->stop($refusal->film);

        return app(FilmMaker::class)->make($film, $order);
    }

    /**
     * Whether the live rooms come before this film
     */
    private static function mustWait(Replay $film): bool
    {
        $open = RoomSession::query()->open();

        return ! Recordings::exist()
            || ($film->recordings === null && $open->clone()->where('event_id', $film->event_id)->exists())
            || ($film->waiting_since?->gt(now()->subHours(self::WAITS_FOR_SESSIONS_HOURS)) === true && $open->exists());
    }

    /**
     * Whether a recording of this film is not over, or its files are not checked yet. The recordings of a film that was stored are over, and a
     * later session of the event is not in it
     */
    private static function isRecorded(Replay $film): bool
    {
        return ($film->recordings === null && (RoomSession::query()->open()->where('event_id', $film->event_id)->exists()
                || Recording::query()->where('event_id', $film->event_id)->whereNull('ended_at')->exists()))
            || FilmWork::recordingsOf($film)->whereNull('parts_checked_at')->exists();
    }

    /**
     * The film that an event without one would get
     */
    private static function firstOf(int $event): Replay
    {
        return new Replay(['event_id' => $event]);
    }

    /**
     * The replays that wait for a film of ours
     *
     * @return Builder<Replay>
     */
    private static function pending(): Builder
    {
        return Replay::query()->where('source', KnowiiReplaySource::Recording)->whereIn('state', [KnowiiReplayState::Waiting, KnowiiReplayState::Making])->orderBy('id');
    }
}
