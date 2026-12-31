<?php

namespace App\Support\Rooms;

use App\Contracts\Rooms\Recorder;
use App\Enums\KnowiiRecorderPhase;
use App\Exceptions\RecorderException;
use App\Jobs\CheckRecordingParts;
use App\Models\Event;
use App\Models\Recording;
use App\Models\RecordingPerson;
use App\Models\RecordingTrack;
use App\Models\User;
use App\Support\Films\FilmMaking;
use App\Support\Retention;
use App\Support\StorageUse;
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
 * numbers of the lists decide, and no clock.
 */
final class RecordingParts
{
    /**
     * A folder without a row can be of a recording that begins now
     */
    private const int YOUNG_MINUTES = 10;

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
        $list = RecordingList::read($recording->cuid);
        $proofs = RecorderList::proofsOf($recording);
        $parts = array_values(array_filter($list->parts, static fn (RecordingPart $part): bool => RecorderList::isProven($proofs, $part->person, $part->list)));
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
        RecordingList::keepOnly($recording->cuid, array_keys($kept));

        $isWhole = false;
        StorageUse::record($recording->community, static function () use ($recording, $parts, $disk, $folder, &$isWhole): ?Recording {
            if (Recording::query()->whereKey($recording->id)->whereNull('parts_deleted_at')->lockForUpdate()->doesntExist()) {
                // The replay was removed meanwhile, with these files
                $isWhole = true;

                return null;
            }
            $people = array_values(array_unique(array_column($parts, 'person')));
            // An account that goes at this moment comes before this lock, or after it
            $users = User::query()->whereIn('cuid', $people)->orderBy('id')->lock('for key share')->pluck('id', 'cuid');
            $isWhole = $users->count() === count($people);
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
            // Nothing of them is stored, so there is nothing to prove
            RecordingPerson::query()->where('recording_id', $recording->id)->whereNotNull('user_id')->whereNotIn('user_id', $users->values())->delete();
            $recording->update(['size_bytes' => $bytes, 'parts_checked_at' => $isWhole ? now() : null]);

            return $recording;
        });
        if (! $isWhole) {
            CheckRecordingParts::dispatch($recording->cuid);
        }
        Log::info('The files of a recording were checked', ['recording' => $recording->cuid, 'kept' => count($parts), 'deleted' => $deleted]);
    }

    /**
     * This account goes, in the transaction of the caller: its files go after the commit
     */
    public static function accountGoes(User $user): void
    {
        $recordings = Recording::query()->whereNotNull('ended_at')->whereNull('parts_deleted_at')
            ->whereIn('id', RecordingPerson::query()->where('user_id', $user->id)->select('recording_id'))->orderBy('id')->get();
        foreach ($recordings as $recording) {
            $recording->update(['parts_checked_at' => null]);
            CheckRecordingParts::dispatch($recording->cuid);
        }
        if ($recordings->isNotEmpty()) {
            FilmMaking::holdBackNow();
        }
    }

    /**
     * The replay of this event is removed, in the transaction of the caller: the files that could make it again go with it
     */
    public static function removeWithReplay(Event $event): void
    {
        $recordings = Recording::query()->where('event_id', $event->id)->whereNotNull('ended_at')->whereNull('parts_deleted_at')->orderBy('id')->lockForUpdate()->get();
        foreach ($recordings as $recording) {
            $recording->tracks()->delete();
            $recording->update(['size_bytes' => 0, 'parts_checked_at' => now(), 'parts_deleted_at' => now()]);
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
            $recording->tracks()->delete();
            if ($recording->started_at === null) {
                $recording->people()->delete();
            }
            $recording->update(['size_bytes' => 0, 'parts_checked_at' => now(), 'parts_deleted_at' => $recording->parts_deleted_at ?? now()]);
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
