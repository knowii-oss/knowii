<?php

namespace App\Support\Films;

use App\Constants;
use App\Models\Recording;
use App\Models\Replay;
use App\Support\Rooms\RecordingParts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;

/**
 * What a film is made from, and the folder where the film maker works on it (#1939): the volume `media-films`, with one folder for each
 * replay that waits for its film. The folder has the name of the replay.
 */
final class FilmWork
{
    /**
     * The disk of config/filesystems.php
     */
    public const string DISK = 'media-films';

    private const string FILM = 'film.mp4';

    /**
     * How far the length that the file says can be from the one that the film maker counted
     */
    private const int LENGTH_MS = 2000;

    /**
     * The part of a film that says what is in it comes first, and has about 1 MB for each hour
     */
    private const int HEAD_MAX_BYTES = 64_000_000;

    /**
     * What this film is made from, and still has its files: all recordings of the event that began, until the first film is stored. After it
     * the ones of that film (`replays.recordings`), so a later session is not in it
     *
     * @return Builder<Recording>
     */
    public static function recordingsOf(Replay $film): Builder
    {
        return Recording::query()->where('event_id', $film->event_id)->whereNotNull('started_at')->whereNull('parts_deleted_at')->orderBy('id')
            ->when($film->recordings !== null, static fn (Builder $its): Builder => $its->whereIn('cuid', array_keys($film->recordings ?? [])));
    }

    /**
     * The ones where something is stored, or where nobody looked yet: a recording to which nobody said yes has no file
     *
     * @return Builder<Recording>
     */
    public static function recordingsWithFiles(Replay $film): Builder
    {
        return self::recordingsOf($film)->where(static fn (Builder $files): Builder => $files->whereNull('parts_checked_at')->orWhere('size_bytes', '>', 0));
    }

    /**
     * Whether a session of this stored film could not be read, and still has files: nobody has watched it. When the film is made again it can
     * be in it, and then a person publishes it (FinishFilms)
     */
    public static function hasUnwatched(Replay $film): bool
    {
        $names = array_keys($film->recordings ?? [], null, true);

        return $names !== [] && self::recordingsWithFiles($film)->whereIn('cuid', $names)->exists();
    }

    /**
     * Whether files of this film are away for now (RecordingParts::areAway). It waits for all of them: a film of the rest would lose a session
     */
    public static function isAway(Replay $film): bool
    {
        return array_any(self::recordingsOf($film)->whereNotNull('ended_at')->get()->all(), RecordingParts::areAway(...));
    }

    /**
     * The sum of what this film is made from. Each check of the files writes new rows, so the sum is another one as soon as a file
     * went, a person deleted their account, a no counts, or a recording came. Ask it again under the locks before a film is stored
     */
    public static function sumOf(Replay $film): string
    {
        $rows = self::recordingsOf($film)->toBase()->select(['id', 'ended_at', 'unconfirmed_at', 'parts_checked_at'])
            ->selectRaw("(SELECT string_agg(recording_tracks.id::text, ',' ORDER BY recording_tracks.id) FROM recording_tracks WHERE recording_id = recordings.id) AS files")->get();

        return hash('sha256', $rows->toJson(JSON_THROW_ON_ERROR));
    }

    /**
     * Whether the film is made from what is there now
     */
    public static function isOfNow(Replay $film): bool
    {
        return hash_equals((string) $film->work_order, self::sumOf($film));
    }

    /**
     * Whether this server has the volume. An instance that never made a film does not get its folder from here
     */
    public static function isThere(): bool
    {
        return is_dir(config()->string('filesystems.disks.'.self::DISK.'.root'));
    }

    /**
     * @return list<string> The names of the folders
     */
    public static function folders(): array
    {
        /** @var list<string> $folders */
        $folders = Storage::disk(self::DISK)->directories();

        return array_values(array_filter($folders, static fn (string $name): bool => preg_match(Constants::CUID_PATTERN, $name) === 1));
    }

    public static function delete(string $film): void
    {
        Storage::disk(self::DISK)->deleteDirectory($film);
    }

    /**
     * The path of a film that is done, or null: the file is not the one that the film maker spoke of
     */
    public static function fileOf(string $film, FilmState $state): ?string
    {
        $path = Storage::disk(self::DISK)->path($film.'/'.self::FILM);

        return ! is_link($path) && is_file($path) && filesize($path) === $state->bytes && self::isFilm($path, $state->lengthMs) ? $path : null;
    }

    /**
     * Whether the head of an MP4 names a picture in H.264, a sound in AAC, and this length
     */
    private static function isFilm(string $path, int $lengthMs): bool
    {
        $file = fopen($path, 'rb');
        $head = '';
        while (is_resource($file) && $head === '' && strlen($box = (string) fread($file, 8)) === 8) {
            $size = self::number($box, 0);
            if (substr($box, 4) === 'moov') {
                $head = $size > 8 && $size <= self::HEAD_MAX_BYTES ? (string) stream_get_contents($file, $size - 8) : ' ';
            } elseif ($size < 8 || fseek($file, $size - 8, SEEK_CUR) !== 0) {
                break;
            }
        }
        if (is_resource($file)) {
            fclose($file);
        }
        // `mvhd`, its version 0 and two times, then how many units a second has, and the length in these units
        $at = strpos($head, "mvhd\0");
        if ($at === false || strlen($head) < $at + 24 || ! str_contains($head, 'avc1') || ! str_contains($head, 'mp4a')) {
            return false;
        }
        $units = self::number($head, $at + 16);

        return $units > 0 && abs(intdiv(self::number($head, $at + 20) * 1000, $units) - $lengthMs) <= self::LENGTH_MS;
    }

    private static function number(string $bytes, int $at): int
    {
        /** @var array{1: int} $number */
        $number = unpack('N', $bytes, $at);

        return $number[1];
    }
}
