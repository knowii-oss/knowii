<?php

namespace App\Support\Films;

use App\Enums\KnowiiMediaSource;
use App\Models\Recording;
use App\Models\RecordingTrack;
use App\Models\Replay;
use App\Models\User;
use App\Support\Rooms\RecorderList;
use App\Support\Rooms\RecordingList;
use App\Support\Rooms\RecordingPart;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Str;

/**
 * The order of a film (#1939, documentation/architecture/film-maker.md): each file that the film maker may open, and until when. This class is
 * the whole protection of a person who did not agree: a file that is not in the order is not in the film.
 *
 * 1. A file has a row (RecordingParts::check), an account, and a proof of the yes for its list, asked again now.
 * 2. The last half second of each track is left out: somebody can say no just before they leave, and the recorder hears it a moment later.
 * 3. A no that nobody could confirm ends its recording one second before it.
 *
 * @phpstan-type Content array{version: int, min_free_bytes: int, width: int, height: int, people: list<array{key: string, name: string, letters: string}>, recordings: list<OrderedRecording>}
 * @phpstan-type OrderedRecording array{folder: string, end_ms: int, files: list<OrderedFile>}
 * @phpstan-type OrderedFile array{file: string, person: string, kind: string, codec: string, width?: int, height?: int, from_ms: int, to_ms: int, off: list<array{int, int}>}
 * @phpstan-type Source array{recording: string, list: RecordingList, unconfirmedAt: ?CarbonInterface, may: Closure(RecordingPart): bool}
 */
final readonly class FilmOrder
{
    public const int VERSION = 1;

    private const int LAST_MS = 500;

    private const int BEFORE_A_NO_MS = 1000;

    /**
     * The limits of the film maker (media/internal/film/order.go)
     */
    private const int MOST_RECORDINGS = 20;

    private const int LONGEST_NAME = 1000;

    private const int LONGEST_LETTERS = 32;

    private const int LARGEST_SIDE = 8192;

    /**
     * @param  Content  $content
     * @param  int  $lengthMs  Of all its recordings together: the film has no more than this and one second between two of them
     * @param  int  $missingMs  What a no that nobody could confirm cut off, and the recordings that are left out as a whole: the film would be too
     *                          long, or their list is a newer one
     */
    private function __construct(public array $content, public int $lengthMs, public int $missingMs) {}

    /**
     * The order for the recordings of this film that are over and checked. Null: nobody would be in the film
     */
    public static function ofFilm(Replay $film): ?self
    {
        $sources = $names = [];
        foreach (FilmWork::recordingsOf($film)->whereNotNull('ended_at')->whereNotNull('parts_checked_at')->get() as $recording) {
            /** @var array<string, string> $files The account of each file */
            $files = RecordingTrack::query()->where('recording_id', $recording->id)->join('users', 'users.id', '=', 'recording_tracks.user_id')->pluck('users.cuid', 'file')->all();
            $proofs = RecorderList::proofsOf($recording);
            $names += array_flip($files);
            $sources[] = [
                'recording' => $recording->cuid,
                'list' => RecordingList::read($recording->cuid),
                'unconfirmedAt' => $recording->unconfirmed_at,
                'may' => static fn (RecordingPart $part): bool => ($files[$part->file] ?? null) === $part->person && RecorderList::isProven($proofs, $part->person, $part->list),
            ];
        }
        /** @var array<string, string> $people */
        $people = User::query()->whereIn('cuid', array_keys($names))->pluck('name', 'cuid')->all();

        return self::from($sources, $people);
    }

    /**
     * @param  list<Source>  $sources  In the order of the film
     * @param  array<string, string>  $names  The name of today of each account. Who has none is not in the film
     */
    public static function from(array $sources, array $names, int $minFreeBytes = MediaDisk::MIN_FREE_BYTES): ?self
    {
        $recordings = $people = [];
        $length = $missing = 0;
        foreach ($sources as $source) {
            if ($source['list']->isNewer || count($recordings) === self::MOST_RECORDINGS) {
                $missing += $source['list']->lengthMs;

                continue;
            }
            $end = max(0, self::endOf($source));
            $files = self::filesOf($source, $end, $names);
            if ($end < $source['list']->lengthMs && self::filesOf($source, $source['list']->lengthMs, $names) !== []) {
                $missing += $source['list']->lengthMs - $end;
            }
            if ($files === []) {
                continue;
            }
            $recordings[] = ['folder' => $source['recording'], 'end_ms' => $end, 'files' => $files];
            $length += $end;
            foreach ($files as $file) {
                $people[$file['person']] ??= [
                    'key' => $file['person'],
                    'name' => mb_strcut($names[$file['person']], 0, self::LONGEST_NAME),
                    'letters' => mb_strcut(self::letters($names[$file['person']]), 0, self::LONGEST_LETTERS),
                ];
            }
        }

        return $recordings === [] ? null : new self([
            'version' => self::VERSION,
            'min_free_bytes' => $minFreeBytes,
            'width' => 1600,
            'height' => 900,
            'people' => array_values($people),
            'recordings' => $recordings,
        ], $length, $missing);
    }

    /**
     * Where a recording ends in the film. Without its first line, nobody knows at which moment of the recording the no came: then nothing of
     * it is used
     *
     * @param  Source  $source
     */
    private static function endOf(array $source): int
    {
        ['list' => $list, 'unconfirmedAt' => $no] = $source;

        return match (true) {
            $no === null => $list->lengthMs,
            $list->startedAt === null => 0,
            default => min($list->lengthMs, (int) $no->getTimestampMs() - (int) $list->startedAt->getTimestampMs() - self::BEFORE_A_NO_MS),
        };
    }

    /**
     * @param  Source  $source
     * @param  array<string, string>  $names
     * @return list<OrderedFile>
     */
    private static function filesOf(array $source, int $end, array $names): array
    {
        $list = $source['list'];
        // A new size of a picture begins a new file, and nobody left then: the end of the track counts
        $ends = [];
        foreach ($list->parts as $part) {
            $ends[$part->track] = max($ends[$part->track] ?? 0, $part->toMs);
        }
        $offs = self::offs($list);
        $files = [];
        foreach ($list->parts as $part) {
            $to = min($part->toMs, $ends[$part->track] - self::LAST_MS, $end);
            $isPicture = $part->source === KnowiiMediaSource::Camera || $part->source === KnowiiMediaSource::Screen;
            $isKnown = $isPicture
                ? in_array($part->codec, ['vp8', 'h264'], true) && min($part->width, $part->height) > 0 && max($part->width, $part->height) <= self::LARGEST_SIDE
                : $part->codec === 'opus';
            if ($to <= $part->fromMs || ! $isKnown || ! isset($names[$part->person]) || ! $source['may']($part)) {
                continue;
            }
            $files[] = [
                'file' => $part->file,
                'person' => $part->person,
                'kind' => RecordingTrack::kindOf($part->source),
                'codec' => $part->codec,
                ...($isPicture ? ['width' => (int) $part->width, 'height' => (int) $part->height] : []),
                'from_ms' => $part->fromMs,
                'to_ms' => $to,
                // The last picture of a shared screen stays until its next file, so an off between the two counts for the first one
                'off' => array_values(array_filter($offs[$part->track] ?? [], static fn (array $off): bool => $off[0] < ($part->source === KnowiiMediaSource::Screen ? $ends[$part->track] : $to) && $off[1] > $part->fromMs)),
            ];
        }

        return $files;
    }

    /**
     * When each microphone and each camera was off
     *
     * @return array<string, list<array{int, int}>> By the track
     */
    private static function offs(RecordingList $list): array
    {
        $offs = $since = [];
        foreach ($list->switches as ['track' => $track, 'atMs' => $at, 'isOn' => $isOn]) {
            if (! $isOn) {
                $since[$track] ??= $at;
            } elseif (isset($since[$track])) {
                $offs[$track][] = [$since[$track], max($since[$track], $at)];
                unset($since[$track]);
            }
        }
        foreach ($since as $track => $at) {
            $offs[$track][] = [$at, max($at, $list->lengthMs)];
        }

        return $offs;
    }

    /**
     * WARNING: aligned with getInitials (Avatar.tsx): a card of the film shows what the avatar shows
     */
    private static function letters(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $first = array_first($words);

        return $first === null ? '?' : Str::upper(self::initial($first).(count($words) > 1 ? self::initial((string) array_last($words)) : ''));
    }

    /**
     * The first letter or digit of a word, or its first sign
     */
    private static function initial(string $word): string
    {
        /** @var non-empty-list<string> $signs */
        $signs = grapheme_str_split($word) ?: [''];

        return array_find($signs, static fn (string $sign): bool => preg_match('/\A[\p{L}\p{N}]/u', $sign) === 1) ?? $signs[0];
    }
}
