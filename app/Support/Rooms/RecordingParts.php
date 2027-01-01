<?php

namespace App\Support\Rooms;

use App\Contracts\Rooms\Recorder;
use App\Enums\KnowiiRecorderPhase;
use App\Events\Events\ReplayChanged;
use App\Exceptions\RecorderException;
use App\Jobs\CheckRecordingParts;
use App\Models\Event;
use App\Models\Recording;
use App\Models\RecordingPerson;
use App\Models\RecordingTrack;
use App\Models\Replay;
use App\Models\ReplayPerson;
use App\Models\User;
use App\Support\Films\FilmMaking;
use App\Support\Films\FilmWork;
use App\Support\Retention;
use App\Support\StorageUse;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * The files of the recordings (#1939, ADR 0094, 0095 and 0101), on the volume that the application shares with the recorder. This class is
 * the only one that keeps or deletes them.
 *
 * A file stays when its person has an account and a proof of their yes for the list that allowed the track. Every other file goes. The
 * numbers of the lists decide, and no clock. The clock says one thing more: a no counts from the moment when it came in, and the recorder
 * has it a moment later. A track that ended between the two ends at the no.
 */
final class RecordingParts
{
    /**
     * A folder without a row can be of a recording that begins now
     */
    private const int YOUNG_MINUTES = 10;

    /**
     * A track can end so long after our server read the answer of the recorder: their clocks are not the same to the millisecond
     */
    private const int CLOCKS_MS = 500;

    /**
     * Compare the files of a recording that is over with the proofs, and write a row for each one that stays. A second run gives the same
     */
    public static function check(Recording $recording): void
    {
        if ($recording->ended_at === null) {
            return;
        }
        if ($recording->started_at === null || $recording->parts_deleted_at !== null) {
            // It never began, or its time is over
            self::delete($recording);

            return;
        }
        if (self::areAway($recording)) {
            // Nothing is compared, and the rows stay: `tidy` asks again each minute
            return;
        }
        $list = RecordingList::read($recording->cuid);
        $proofs = RecorderList::proofsOf($recording);
        $noes = $recording->noes ?? [];
        $parts = array_values(array_filter(self::untilTheNo($list, $noes), static fn (RecordingPart $part): bool => RecorderList::isProven($proofs, $part->person, $part->list)));
        $disk = self::disk();
        $folder = self::folder($recording->cuid);
        $kept = array_flip(array_column($parts, 'file'));
        $deleted = 0;
        foreach ($disk->files($folder) as $file) {
            if (basename($file) !== RecordingList::NAME && ! isset($kept[basename($file)])) {
                $disk->delete($file);
                $deleted++;
            }
        }
        RecordingList::keepOnly($recording->cuid, array_column($parts, 'toMs', 'file'));

        $isWhole = false;
        StorageUse::record($recording->community, static function () use ($recording, $parts, $proofs, $disk, $folder, $list, $noes, &$isWhole): ?Recording {
            if (Recording::query()->whereKey($recording->id)->whereNull('parts_deleted_at')->lockForUpdate()->doesntExist()) {
                // The replay was removed meanwhile, with these files
                $isWhole = true;

                return null;
            }
            $people = array_values(array_unique(array_column($parts, 'person')));
            // An account that goes at this moment comes before this lock, or after it
            $users = User::query()->whereIn('cuid', $people)->orderBy('id')->lock('for key share')->pluck('id', 'cuid');
            // Somebody can be taken out while the files were compared (#1941): the next check deletes theirs
            $isWhole = $users->count() === count($people) && RecorderList::proofsOf($recording) === $proofs;
            $recording->tracks()->delete();
            $bytes = 0;
            foreach ($parts as $part) {
                $size = $disk->exists("{$folder}/{$part->file}") ? $disk->size("{$folder}/{$part->file}") : null;
                if ($size === null || ! isset($users[$part->person])) {
                    continue;
                }
                $bytes += $size;
                RecordingTrack::query()->create([
                    'community_id' => $recording->community_id,
                    'recording_id' => $recording->id,
                    'user_id' => $users[$part->person],
                    'kind' => RecordingTrack::kindOf($part->source),
                    'start_ms' => $part->fromMs,
                    'end_ms' => $part->toMs,
                    'file' => $part->file,
                    'size_bytes' => $size,
                ]);
            }
            // Nothing of them is stored, so there is nothing to prove. The yes of who was taken out stays, and of who is in the film: these
            // people read about it in their list
            RecordingPerson::query()->where('recording_id', $recording->id)->whereNotNull('user_id')->whereNull('taken_out_at')->whereNotIn('user_id', $users->values())
                ->whereNotIn('user_id', ReplayPerson::query()->whereNotNull('user_id')->whereIn('replay_id', Replay::query()->where('event_id', $recording->event_id)->select('id'))->select('user_id'))->delete();
            $recording->update([
                'size_bytes' => $bytes, 'parts_checked_at' => $isWhole ? now() : null,
                'noes' => null, 'unconfirmed_at' => self::unconfirmedAt($recording, $noes, $list->startedAt !== null),
            ]);

            return $recording;
        });
        if (! $isWhole) {
            CheckRecordingParts::dispatch($recording->cuid);
        } elseif ($recording->size_bytes === 0 || $recording->event->replay()->exists()) {
            // No replay comes of it, or the team can ask for a newer one: the people who run the event read it on the open page too
            event(ReplayChanged::for($recording->event));
        }
        Log::info('The files of a recording were checked', ['recording' => $recording->cuid, 'kept' => count($parts), 'deleted' => $deleted]);
    }

    /**
     * The files of a list, each until the no that ended its track. What came after a no goes
     *
     * @param  array<string, array{int, ?int}>  $noes
     * @return list<RecordingPart>
     */
    private static function untilTheNo(RecordingList $list, array $noes): array
    {
        $ends = [];
        foreach ($list->parts as $part) {
            $ends[$part->track] = max($ends[$part->track] ?? 0, $part->toMs);
        }
        $start = (int) $list->startedAt?->getTimestampMs();
        $until = [];
        foreach ($ends as $track => $end) {
            foreach ($noes as [$saidMs, $heardMs]) {
                if ($heardMs !== null && $end >= $saidMs - $start && $end <= $heardMs - $start + self::CLOCKS_MS) {
                    $until[$track] = min($until[$track] ?? $end, max(0, $saidMs - $start));
                }
            }
        }
        $parts = array_filter($list->parts, static fn (RecordingPart $part): bool => ! isset($until[$part->track]) || $part->fromMs < $until[$part->track]);

        return array_values(array_map(static fn (RecordingPart $part): RecordingPart => $part->until($until[$part->track] ?? $part->toMs), $parts));
    }

    /**
     * A no without a second moment is one that nobody confirmed: its process was stopped. Without the moment where the recording begins, no
     * no has a place in it
     *
     * @param  array<string, array{int, ?int}>  $noes
     */
    private static function unconfirmedAt(Recording $recording, array $noes, bool $hasStart): ?CarbonInterface
    {
        $open = array_column(array_filter($noes, static fn (array $no): bool => $no[1] === null || ! $hasStart), 0);
        $first = $open === [] ? null : CarbonImmutable::createFromTimestampMsUTC(min($open))->startOfSecond();

        return $first === null || $recording->unconfirmed_at?->lte($first) === true ? $recording->unconfirmed_at : $first;
    }

    /**
     * This account goes, in the transaction of the caller: its files go after the commit
     */
    public static function accountGoes(User $user): void
    {
        self::checkAgain(RecordingPerson::query()->where('user_id', $user->id));
    }

    /**
     * Somebody does not count any more in these recordings, in the transaction of the caller: their files go after the commit. The check of
     * a recording that is not over comes with its end
     *
     * @param  Builder<RecordingPerson>  $yeses  Their yes to these recordings
     */
    public static function checkAgain(Builder $yeses): void
    {
        $recordings = Recording::query()->whereIn('id', $yeses->select('recording_id'))->whereNotNull('ended_at')->whereNull('parts_deleted_at')->orderBy('id')->get();
        foreach ($recordings as $recording) {
            $recording->update(['parts_checked_at' => null]);
            CheckRecordingParts::dispatch($recording->cuid);
        }
        if ($recordings->isNotEmpty()) {
            FilmMaking::holdBackNow();
        }
    }

    /**
     * When the first files that this film is made from go by themselves (`prune`). Null: there are none
     */
    public static function lastDayOf(Replay $film): ?CarbonInterface
    {
        return FilmWork::recordingsWithFiles($film)->whereNotNull('ended_at')->reorder('ended_at')->first(['ended_at'])?->ended_at?->addDays(Retention::recordingPartsDays());
    }

    /**
     * The replay of this event is removed, in the transaction of the caller: the files that could make it again go with it
     */
    public static function removeWithReplay(Event $event): void
    {
        $recordings = Recording::query()->where('event_id', $event->id)->whereNotNull('ended_at')->whereNull('parts_deleted_at')->orderBy('id')->lockForUpdate()->get();
        foreach ($recordings as $recording) {
            $recording->tracks()->delete();
            $recording->update(['size_bytes' => 0, 'noes' => null, 'parts_checked_at' => now(), 'parts_deleted_at' => now()]);
        }
        self::deleteFoldersLater($recordings->map(static fn (Recording $recording): string => $recording->cuid)->all());
    }

    /**
     * These events are deleted now, in the transaction of the caller: their folders go after the commit. The one of a recording that is
     * not over goes after the recorder stopped (Recordings::letGo)
     *
     * @param  Builder<Event>  $events
     */
    public static function deleteWith(Builder $events): void
    {
        /** @var list<string> $names */
        $names = Recording::query()->whereNotNull('ended_at')->whereNull('parts_deleted_at')->whereIn('event_id', $events->select('id'))->pluck('cuid')->all();
        self::deleteFoldersLater($names);
    }

    /**
     * @param  array<string>  $names
     */
    private static function deleteFoldersLater(array $names): void
    {
        // The rows are gone: an error here is no error of the delete, and `rooms:settle` takes a folder that stays (tidy)
        DB::afterCommit(static fn () => array_map(static fn (string $name) => rescue(static fn () => self::deleteFolder($name)), $names));
        FilmMaking::holdBackNow();
    }

    /**
     * Whether the list and each file of this recording are on the disk now, whatever its row says: no backup has them
     */
    public static function isWhole(string $name): bool
    {
        // The files first: a check deletes them before their rows. While one is on its way, the rows say nothing
        $files = array_map(basename(...), self::disk()->files(self::folder($name)));
        /** @var list<string> $known */
        $known = RecordingTrack::query()->whereIn('recording_id', Recording::query()->where('cuid', $name)->whereNotNull('parts_checked_at')->select('id'))->pluck('file')->all();

        return array_diff([RecordingList::NAME, ...$known], $files) === [];
    }

    /**
     * Whether the files of a recording are away for now: its row says that there are some (from the recorder, or from the last check), its
     * list is not there, and nor is the mark of the volume. So nobody can say that they are gone. With the mark, they are
     */
    public static function areAway(Recording $recording): bool
    {
        return $recording->size_bytes > 0 && ! self::disk()->exists(self::folder($recording->cuid).'/'.RecordingList::NAME) && ! self::disk()->exists(RecorderCheck::MARK);
    }

    public static function deleteFolder(string $name): void
    {
        self::disk()->deleteDirectory(self::folder($name));
    }

    /**
     * Whether a folder is there, also without a row
     */
    public static function areThere(): bool
    {
        return self::disk()->directories(RecordingList::FOLDER) !== [];
    }

    /**
     * Each minute: the files whose time is over, the checks that have to be done again, and the folders without a row
     */
    public static function tidy(): void
    {
        self::prune(false);
        $folders = array_map(basename(...), self::disk()->directories(RecordingList::FOLDER));
        // After a restore of the database the files are not there: no backup has them. Without the mark of the volume, nobody knows
        if (self::disk()->exists(RecorderCheck::MARK)) {
            Recording::query()->whereNotNull('ended_at')->whereNotNull('parts_checked_at')->whereNull('parts_deleted_at')->where('size_bytes', '>', 0)->whereNotIn('cuid', $folders)
                ->update(['parts_checked_at' => null]);
        }
        foreach (Recording::query()->whereNotNull('ended_at')->whereNull('parts_checked_at')->whereNull('parts_deleted_at')->get(['cuid']) as $recording) {
            CheckRecordingParts::dispatch($recording->cuid);
        }

        $known = Recording::query()->whereIn('cuid', $folders)->whereNull('parts_deleted_at')->get(['cuid'])->keyBy('cuid');
        foreach ($folders as $name) {
            if (! isset($known[$name]) && self::isOld($name) && ! self::isStoring($name)) {
                self::deleteFolder($name);
                Log::warning('A folder that no recording needs was deleted', ['recording' => $name]);
            }
        }
    }

    /**
     * The raw files whose time is over (RETENTION_RECORDING_PARTS_DAYS). The row and the proofs stay. A recorder that never says that it
     * stopped keeps no file: the end of the session counts then
     *
     * @return int How many recordings
     */
    public static function prune(bool $isDryRun): int
    {
        $before = now()->subDays(Retention::recordingPartsDays());
        $recordings = Recording::query()->whereNull('parts_deleted_at')
            ->where(static fn (Builder $over): Builder => $over->where('ended_at', '<', $before)->orWhere(static fn (Builder $silent): Builder => $silent->whereNull('ended_at')->whereRelation('roomSession', 'ended_at', '<', $before)))
            ->orderBy('id')->get();
        if (! $isDryRun) {
            $recordings->each(self::delete(...));
        }

        return $recordings->count();
    }

    private static function delete(Recording $recording): void
    {
        self::deleteFolder($recording->cuid);
        DB::transaction(static function () use ($recording): void {
            // The recording before its files, as in `check`: the two can run at the same moment
            Recording::query()->whereKey($recording->id)->lockForUpdate()->first(['id']);
            $recording->tracks()->delete();
            if ($recording->started_at === null) {
                $recording->people()->delete();
            }
            $recording->update(['size_bytes' => 0, 'noes' => null, 'parts_checked_at' => now(), 'parts_deleted_at' => $recording->parts_deleted_at ?? now()]);
        });
    }

    private static function isOld(string $name): bool
    {
        $disk = self::disk();
        $times = array_map($disk->lastModified(...), $disk->files(self::folder($name)));

        return ($times === [] ? (int) filemtime(Storage::disk(RecordingList::DISK)->path(self::folder($name))) : max($times)) < now()->subMinutes(self::YOUNG_MINUTES)->getTimestamp();
    }

    /**
     * Without an answer of the recorder, the folder stays
     */
    private static function isStoring(string $name): bool
    {
        if (! RecorderSettings::areSet()) {
            return false;
        }
        try {
            $state = app(Recorder::class)->stop($name);
        } catch (RecorderException) {
            return true;
        }

        return $state !== null && $state->phase !== KnowiiRecorderPhase::Stopped;
    }

    private static function folder(string $name): string
    {
        RecorderStart::checkRecording($name);

        return RecordingList::FOLDER.'/'.$name;
    }

    private static function disk(): Filesystem
    {
        return Storage::disk(RecordingList::DISK);
    }
}
