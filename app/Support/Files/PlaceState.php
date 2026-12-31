<?php

namespace App\Support\Files;

use App\Models\StoragePlace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * What a process can do at a place now (#1943, ADR 0100). FilePlaces asks it before each write, delete and list, and once more after a
 * write. The answer comes from the folder that this process sees, because two containers can see two folders under one name.
 *
 * | The mark in the folder    | Opens a file | Writes, deletes | A file that is not there |
 * | our address, our mark     | yes          | yes             | is missing               |
 * | another address, our mark | yes          | no              | is missing               |
 * | everything else           | yes          | no              | nobody knows             |
 */
final readonly class PlaceState
{
    /** How long a server that sees a closed place says it once */
    private const int SECONDS = 3600;

    /**
     * @param  bool  $opens  A file that is there can be read
     * @param  bool  $writes  New files and deletes
     * @param  bool  $knows  "The file is not there" is true
     * @param  ?string  $problem  For the operator: what is wrong and what to do
     */
    private function __construct(public string $place, public bool $opens, public bool $writes, public bool $knows, public ?string $problem) {}

    public static function of(string $place): self
    {
        /** @var array<string, array{holds: string, problem: ?string}> $added */
        $added = config('filesystems.added_places', []);
        if (! isset($added[$place])) {
            return FilePlaces::has($place)
                // The places of today have no mark: they are folders of the instance
                ? new self($place, true, true, true, null)
                : self::away($place, "The place \"{$place}\" is not in the settings. Write it in STORAGE_PLACES again: files are there. ".PlaceSettings::READ_AGAIN);
        }
        if ($added[$place]['problem'] !== null) {
            return self::away($place, "The place \"{$place}\" is closed: ".$added[$place]['problem']);
        }
        $folder = PlaceFolder::of($place);
        $problem = $folder === null ? 'the stored configuration has no disk for it. Run php artisan config:clear.' : $folder->problem();
        if ($folder === null || $problem !== null) {
            return self::away($place, "The place \"{$place}\" is closed: {$problem}");
        }

        return self::byItsMark($place, $added[$place]['holds'], PlaceMark::read($folder->root), StoragePlace::query()->where('name', $place)->first());
    }

    /**
     * Keep the problem for the operator: the log and `app:health` name the server or the container that found it, once an hour. A right
     * answer of another process does not take it away: a check does
     */
    public function tell(): self
    {
        if ($this->problem !== null && self::isNew($this->place, $this->problem)) {
            $host = (string) gethostname();
            Log::error('A place of files is closed', ['place' => $this->place, 'problem' => $this->problem, 'from' => $host]);
            StoragePlace::query()->where('name', $this->place)->update(['problem' => $this->problem, 'problem_at' => now(), 'problem_from' => $host]);
        }

        return $this;
    }

    /**
     * For the operator, when a file or a list does not come: the problem of a place that is closed, or what an open one did
     */
    public function problemOr(string $what): string
    {
        return $this->knows ? $what : (string) $this->tell()->problem;
    }

    /**
     * Whether this server says a problem for the first time in this hour. The same reason for another file is no new one: a full disk
     * refuses each file, and one line is enough
     */
    public static function isNew(string $place, string $problem): bool
    {
        return Cache::add('closed-place:'.gethostname().':'.hash('sha256', $place.preg_replace('~\S*/\S*~', '', $problem).Cache::string(self::checkOf($place), '')), true, self::SECONDS);
    }

    /**
     * A check found the place right: a server that still sees something else says it again, and not only an hour after its last word
     */
    public static function isRightNow(string $place): void
    {
        Cache::put(self::checkOf($place), Str::random(8), self::SECONDS);
    }

    private static function checkOf(string $place): string
    {
        return 'place-check:'.$place;
    }

    private static function byItsMark(string $place, string $holds, ?PlaceMark $mark, ?StoragePlace $row): self
    {
        $take = "php artisan storage:check {$place} --take";

        return match (true) {
            $mark?->isWhole() === false => self::closed($place, "The place \"{$place}\" is closed: its mark (".PlaceMark::FILE.") cannot be read. Look at the disk with findmnt and dmesg. When the disk works and the files are yours, {$take} writes a new mark."),
            $row === null && $mark === null => self::closed($place, "The place \"{$place}\" is closed until its check: php artisan storage:check {$place}"),
            // A database from before the first check
            $row === null => self::closed($place, "The place \"{$place}\" is closed: its folder has a mark that the database does not know.{$mark->whose()} When the files are yours, {$take} opens it."),
            $mark === null => self::closed($place, "The place \"{$place}\" is closed: this is not the place that holds your files, because its folder has no mark (".PlaceMark::FILE.'). Is its disk mounted? With Docker: stop the containers (down), mount the disk, start them again (up).'),
            $row->holds !== $holds => self::closed($place, "The place \"{$place}\" is closed: it holds {$row->holds} since its first check, and ".PlaceSettings::setting($place, 'HOLDS')." says {$holds}. A group never changes."),
            ! $mark->is($row->mark) => self::closed($place, "The place \"{$place}\" is closed: its folder has the mark of another place.{$mark->whose()} Is the right disk mounted there? When the files are yours, {$take} opens it."),
            ! $mark->isOfThisInstance() => new self($place, true, false, true, "The place \"{$place}\" belongs to {$mark->address}, and this instance is ".PlaceMark::here().": it only reads there. When this instance has a new address, {$take} opens it."),
            default => new self($place, true, true, true, null),
        };
    }

    /**
     * There is a folder, but not the right one for sure
     */
    private static function closed(string $place, string $problem): self
    {
        return new self($place, true, false, false, $problem);
    }

    /**
     * There is nothing to look into
     */
    private static function away(string $place, string $problem): self
    {
        return new self($place, false, false, false, $problem);
    }
}
