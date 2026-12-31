<?php

namespace App\Support\Rooms;

use App\Enums\KnowiiMediaSource;
use App\Enums\KnowiiRecorderEnd;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Facades\Storage;
use stdClass;

/**
 * The list of a recording (#1938, ADR 0094): what the recorder stored, line by line, in the volume that it shares with the
 * application. The page documentation/architecture/recorder.md describes each line.
 *
 * Reading never fails because of what a list holds. A recorder that was stopped by force leaves a list without an end, and another
 * version can write lines that this one does not know: what can be read is read, and the flags say the rest.
 */
final readonly class RecordingList
{
    /**
     * The disk of config/filesystems.php, and the folder of the recordings in it
     */
    public const string DISK = 'media-work';

    public const string FOLDER = 'recordings';

    public const string NAME = 'list.jsonl';

    /**
     * The version that this class knows. A newer one can give another meaning to a line
     */
    public const int VERSION = 1;

    private const int LINE_MAX_BYTES = 65_536;

    /**
     * Four hours with twelve people take about 9 MB in 47,000 lines. Three times that is still read in less than 200 MB of memory,
     * whatever the lines say: one test holds both
     */
    private const int MAX_BYTES = 27_000_000;

    private const int MAX_LINES = 150_000;

    /**
     * @param  list<RecordingPart>  $parts  In the order in which they began
     * @param  list<array{track: string, atMs: int, isOn: bool}>  $switches  When a microphone or a camera went off and on again
     * @param  list<array{atMs: int, people: list<string>}>  $speaking  Who spoke from this moment on, only people who are stored
     * @param  list<array{fromMs: int, toMs: int}>  $gaps  When the recorder had no connection to the room
     * @param  int  $lengthMs  The last moment that the list knows
     * @param  KnowiiRecorderEnd|null  $end  Why the recording stopped. Null: the list has no end
     * @param  bool  $isMissing  There is no list, or an empty one
     * @param  bool  $isDamaged  A line could not be read, or says something that cannot be. It is left out
     * @param  bool  $isNewer  Another version of the recorder wrote it
     */
    private function __construct(
        public array $parts,
        public array $switches,
        public array $speaking,
        public array $gaps,
        public ?CarbonImmutable $startedAt,
        public int $lengthMs,
        public ?KnowiiRecorderEnd $end,
        public bool $isMissing,
        public bool $isDamaged,
        public bool $isNewer,
    ) {}

    /**
     * Whether the recorder ended it by itself, and closed every file
     */
    public function isComplete(): bool
    {
        return $this->end !== null && array_all($this->parts, static fn (RecordingPart $part): bool => $part->isClosed);
    }

    /**
     * How long the recorder stored, without its gaps. A moment that is in two of them counts once
     */
    public function storedMs(): int
    {
        $gaps = $this->gaps;
        usort($gaps, static fn (array $one, array $other): int => $one['fromMs'] <=> $other['fromMs']);
        $away = $end = 0;
        foreach ($gaps as $gap) {
            $away += max(0, $gap['toMs'] - max($end, $gap['fromMs']));
            $end = max($end, $gap['toMs']);
        }

        return max(0, $this->lengthMs - $away);
    }

    public static function read(string $recording): self
    {
        RecorderStart::checkRecording($recording);

        $stream = Storage::disk(self::DISK)->readStream(self::FOLDER."/{$recording}/".self::NAME);
        $tracks = $people = $files = $switches = $speaking = $gaps = [];
        $isDamaged = $isNewer = $isStarted = false;
        $startedAt = $end = null;
        $lengthMs = $bytes = $lines = 0;
        while (is_resource($stream) && ($text = fgets($stream, self::LINE_MAX_BYTES + 2)) !== false) {
            $bytes += strlen($text);
            if (strlen($text) > self::LINE_MAX_BYTES || $bytes > self::MAX_BYTES || ++$lines > self::MAX_LINES) {
                $isDamaged = true;
                break;
            }
            $line = json_decode($text, flags: JSON_BIGINT_AS_STRING);
            $type = $line instanceof stdClass ? self::text($line, 'type') : null;
            if (! $line instanceof stdClass || $type === null) {
                $isDamaged = true;

                continue;
            }

            $at = self::number($line, $type === 'file' || $type === 'file_end' ? 'from' : 'at');
            $isGood = true;
            switch ($type) {
                case 'start':
                    $version = self::number($line, 'version');
                    $isNewer = $version !== null && $version > self::VERSION;
                    $startedAt = self::time($line);
                    $isGood = ! $isStarted && $version !== null && $startedAt !== null;
                    $isStarted = true;
                    break;
                case 'track':
                    $track = self::text($line, 'track');
                    $person = self::text($line, 'person');
                    $source = self::source($line);
                    if ($isGood = $track !== null && $person !== null && $source !== null && $at !== null && ! isset($tracks[$track])) {
                        $tracks[$track] = [$person, $source, self::number($line, 'list') ?? 0];
                        $people[$person] = $person;
                    }
                    break;
                case 'file':
                    $file = self::fileName($line);
                    [$person, $source, $allowedBy] = $tracks[self::text($line, 'track') ?? ''] ?? [null, null, 0];
                    $codec = self::text($line, 'codec');
                    $isSound = $source === KnowiiMediaSource::Microphone || $source === KnowiiMediaSource::ScreenSound;
                    $width = $isSound ? null : self::number($line, 'width');
                    $height = $isSound ? null : self::number($line, 'height');
                    if ($isGood = $file !== null && $person !== null && $codec !== null && $at !== null && ($isSound || $width > 0 && $height > 0) && ! isset($files[$file])) {
                        $files[$file] = new RecordingPart($file, (string) self::text($line, 'track'), $person, $source, $codec, $width, $height, $at, $at, 0, false, $allowedBy);
                    }
                    break;
                case 'file_end':
                    $isGood = self::extend($files, $line, true);
                    $at = self::number($line, 'to');
                    break;
                case 'stored':
                    $stored = $line->files ?? null;
                    $isGood = $at !== null && is_array($stored);
                    foreach (is_array($stored) ? $stored : [] as $one) {
                        $isGood = $one instanceof stdClass && self::extend($files, $one, false) && $isGood;
                    }
                    break;
                case 'off':
                case 'on':
                    $track = self::text($line, 'track');
                    if ($isGood = $at !== null && isset($tracks[$track ?? ''])) {
                        $switches[] = ['track' => (string) $track, 'atMs' => (int) $at, 'isOn' => $type === 'on'];
                    }
                    break;
                case 'speaking':
                    $speakers = $line->people ?? null;
                    // Only somebody with a track can speak. The names are the ones of the tracks, so a long list takes little memory
                    if ($isGood = $at !== null && is_array($speakers) && array_all($speakers, static fn ($person): bool => is_string($person) && isset($people[$person]))) {
                        $speaking[] = ['atMs' => (int) $at, 'people' => array_values(array_filter(array_map(static fn ($person): ?string => is_string($person) ? $people[$person] : null, $speakers), is_string(...)))];
                    }
                    break;
                case 'gap':
                    $from = self::number($line, 'from');
                    $at = self::number($line, 'to');
                    if ($isGood = $from !== null && $at !== null && $from <= $at) {
                        $gaps[] = ['fromMs' => (int) $from, 'toMs' => (int) $at];
                    }
                    break;
                case 'stop':
                    $isGood = $at !== null;
                    $end = KnowiiRecorderEnd::tryFrom(self::text($line, 'why') ?? '') ?? KnowiiRecorderEnd::Other;
                    break;
            }
            $isDamaged = $isDamaged || ! $isGood;
            $lengthMs = $isGood ? max($lengthMs, $at ?? 0) : $lengthMs;
        }
        if (is_resource($stream)) {
            fclose($stream);
        }

        $parts = array_values($files);
        usort($parts, static fn (RecordingPart $one, RecordingPart $other): int => $one->fromMs <=> $other->fromMs);

        return new self($parts, $switches, $speaking, $gaps, $startedAt, $lengthMs, $end, $bytes === 0, $isDamaged || $bytes > 0 && ! $isStarted, $isNewer);
    }

    /**
     * Write the list again with these files only: nothing of another person stays in it. No file ends later than it says here
     *
     * @param  array<string, int>  $files  The end of each file, in milliseconds
     */
    public static function keepOnly(string $recording, array $files): void
    {
        RecorderStart::checkRecording($recording);
        $path = self::FOLDER."/{$recording}/".self::NAME;
        $tracks = $people = [];
        // The file of a track comes after it, so the names need a pass of their own
        foreach (self::lines($path) as $line) {
            if (self::text($line, 'type') === 'file' && isset($files[self::fileName($line) ?? ''])) {
                $tracks[self::text($line, 'track') ?? ''] = true;
            }
        }
        foreach (self::lines($path) as $line) {
            if (self::text($line, 'type') === 'track' && isset($tracks[self::text($line, 'track') ?? ''])) {
                $people[self::text($line, 'person') ?? ''] = true;
            }
        }

        $kept = fopen('php://temp', 'w+b');
        if ($kept === false) {
            return;
        }
        foreach (self::lines($path) as $line) {
            $isKept = match (self::text($line, 'type')) {
                'track', 'on', 'off' => isset($tracks[self::text($line, 'track') ?? '']),
                'file', 'file_end' => isset($files[self::fileName($line) ?? '']),
                'refused' => isset($people[self::text($line, 'person') ?? '']),
                default => true,
            };
            if (! $isKept) {
                continue;
            }
            if (is_array($line->files ?? null)) {
                $line->files = array_values(array_filter($line->files, static fn ($one): bool => $one instanceof stdClass && isset($files[self::fileName($one) ?? ''])));
            }
            foreach (is_array($line->files ?? null) ? $line->files : [$line] as $one) {
                if ($one instanceof stdClass && is_int($one->to ?? null)) {
                    $one->to = min($one->to, $files[self::fileName($one) ?? ''] ?? $one->to);
                }
            }
            if (is_array($line->people ?? null)) {
                $line->people = array_values(array_filter($line->people, static fn ($person): bool => is_string($person) && isset($people[$person])));
            }
            fwrite($kept, json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        }
        if (ftell($kept) > 0) {
            rewind($kept);
            Storage::disk(self::DISK)->put($path, $kept);
        }
        fclose($kept);
    }

    /**
     * The lines that can be read, one at a time
     *
     * @return Generator<int, stdClass>
     */
    private static function lines(string $path): Generator
    {
        $stream = Storage::disk(self::DISK)->readStream($path);
        if (! is_resource($stream)) {
            return;
        }
        $bytes = $lines = 0;
        while (($text = fgets($stream, self::LINE_MAX_BYTES + 2)) !== false) {
            $bytes += strlen($text);
            if (strlen($text) > self::LINE_MAX_BYTES || $bytes > self::MAX_BYTES || ++$lines > self::MAX_LINES) {
                break;
            }
            $line = json_decode($text, flags: JSON_BIGINT_AS_STRING);
            if ($line instanceof stdClass) {
                yield $line;
            }
        }
        fclose($stream);
    }

    /**
     * Give a file a later end. An end before its start, or a file that did not begin, says nothing
     *
     * @param  array<string, RecordingPart>  $files
     */
    private static function extend(array &$files, stdClass $line, bool $isClosed): bool
    {
        $part = $files[self::fileName($line) ?? ''] ?? null;
        $to = self::number($line, 'to');
        $bytes = self::number($line, 'bytes');
        if ($part === null || $to === null || $to < $part->fromMs || $bytes === null || $part->isClosed && $isClosed) {
            return false;
        }
        if ($part->isClosed) {
            // The line of what is safe on the disk can come after the file was closed, and then it says less
            return true;
        }
        $files[$part->file] = new RecordingPart($part->file, $part->track, $part->person, $part->source, $part->codec, $part->width, $part->height, $part->fromMs, max($part->toMs, $to), max($part->bytes, $bytes), $isClosed, $part->list);

        return true;
    }

    /**
     * The name in the form that the recorder gives. It becomes a part of a path, so no other form is read
     */
    private static function fileName(stdClass $line): ?string
    {
        $name = self::text($line, 'file') ?? '';

        return preg_match('/^t\d{1,9}-\d{1,9}\.mkv$/D', $name) === 1 ? $name : null;
    }

    private static function source(stdClass $line): ?KnowiiMediaSource
    {
        return match (self::text($line, 'kind')) {
            'microphone' => KnowiiMediaSource::Microphone,
            'camera' => KnowiiMediaSource::Camera,
            'screen' => KnowiiMediaSource::Screen,
            'screen_sound' => KnowiiMediaSource::ScreenSound,
            default => null,
        };
    }

    private static function time(stdClass $line): ?CarbonImmutable
    {
        $text = self::text($line, 'started_at') ?? '';
        // Carbon throws for another form
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/D', $text) !== 1) {
            return null;
        }
        $time = CarbonImmutable::createFromFormat('Y-m-d\TH:i:s.vp', $text);

        // And it makes a later day of one that is not there
        return $time instanceof CarbonImmutable && $time->utc()->format('Y-m-d\TH:i:s.v\Z') === $text ? $time->utc() : null;
    }

    private static function text(stdClass $line, string $name): ?string
    {
        $value = $line->{$name} ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * A whole number that is not below zero
     */
    private static function number(stdClass $line, string $name): ?int
    {
        $value = $line->{$name} ?? null;

        return is_int($value) && $value >= 0 ? $value : null;
    }
}
