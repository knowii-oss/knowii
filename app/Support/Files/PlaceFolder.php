<?php

namespace App\Support\Files;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * The folder of a place on this server (#1943, ADR 0100): facts about it, without the database. PlaceState decides what they mean.
 */
final readonly class PlaceFolder
{
    /**
     * ENOENT of the system
     */
    private const int NO_SUCH_FILE = 2;

    private function __construct(private string $name, public string $root) {}

    /**
     * Null: the settings give this place no disk
     *
     * @param  ?string  $root  What its disk says that its folder is. Null: the settings say it
     */
    public static function of(string $name, ?string $root = null): ?self
    {
        $root ??= config("filesystems.disks.{$name}.root");

        return is_string($root) && $root !== '' ? new self($name, rtrim($root, '/')) : null;
    }

    /**
     * Why this folder can be no place, or null. It says what follows "The place ... is closed:"
     */
    public function problem(): ?string
    {
        clearstatcache(true, $this->root);
        $real = realpath($this->root);
        if ($real === false || ! is_dir($real)) {
            return "its folder {$this->root} is not there. Is its disk mounted? With Docker, KNOWII_PLACES_DIR in .env is the whole path of the folder above the disk, and compose.production.yaml needs its lines for storage/places.";
        }
        foreach ($this->others() as $what => $folder) {
            $other = realpath($folder);
            if ($other !== false && (self::isIn($real, $other) || self::isIn($other, $real))) {
                return "its folder {$this->root} leads to {$what}.";
            }
        }
        foreach ($this->addedOnes() as $place => $folder) {
            $other = realpath($folder);
            // Only the inner one is wrong. When both are one folder, its mark says whose it is
            if ($other !== false && $other !== $real && self::isIn($real, $other)) {
                return "its folder {$this->root} leads into the place \"{$place}\".";
            }
        }

        return null;
    }

    /**
     * Whether another disk is mounted at this folder itself. Only the check asks it: a server with one disk can go on with the files of a
     * backup, and an operator reads a warning then
     */
    public function isADiskOfItsOwn(): bool
    {
        $device = self::device($this->root);
        $others = [base_path(), storage_path('app'), storage_path(PlaceSettings::FOLDER), ...array_map(self::rootOf(...), array_keys(FilePlaces::OF_TODAY))];

        return $device !== null && ! in_array($device, array_map(self::device(...), array_filter($others, is_string(...))), true);
    }

    /**
     * Another added place on the disk of this one. Only the check asks it
     */
    public function placeOnTheSameDisk(): ?string
    {
        $device = self::device($this->root);

        return $device === null ? null : array_find_key($this->addedOnes(), static fn (string $folder): bool => self::device($folder) === $device);
    }

    /**
     * Whether a file or a folder is really in this place, also when a part of its path is a link. For a path that is not there yet, the
     * folder above it counts
     */
    public function holds(string $path): bool
    {
        $there = realpath($this->nearest($path));
        $root = realpath($this->root);

        return $there !== false && $root !== false && self::isIn($there, $root);
    }

    /**
     * Whether nothing is at this path, for sure: the folder above it gave its list, and the name is not in it. A disk with an error, or a
     * folder that nobody can read, gives no answer, and PHP says "there is no file" for both
     */
    public function isWithout(string $path): bool
    {
        return $this->without([$path]) !== [];
    }

    /**
     * The ones of these paths where nothing is, for sure (isWithout). A folder above some of them gives its list once
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    public function without(array $paths): array
    {
        clearstatcache();
        $lists = [];

        return array_values(array_filter($paths, function (string $path) use (&$lists): bool {
            $full = $this->root.'/'.rtrim($path, '/');
            $at = $this->nearest(rtrim($path, '/'));
            if ($at === $full) {
                return false;
            }
            $lists[$at] ??= array_flip(@scandir($at, SCANDIR_SORT_NONE) ?: []);

            // A list has at least "." and "..", so an empty one is no answer
            return $lists[$at] !== [] && ! isset($lists[$at][explode('/', substr($full, strlen($at) + 1))[0]]);
        }));
    }

    /**
     * As `without`, by the word of the system alone: "there is no such file". A folder that nobody can open and a disk with an error have
     * other words. Without the extension posix, the lists say it
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    public function lacks(array $paths): array
    {
        return function_exists('posix_access')
            ? array_values(array_filter($paths, fn (string $path): bool => ! posix_access($this->root.'/'.rtrim($path, '/')) && posix_get_last_error() === self::NO_SUCH_FILE))
            : $this->without($paths);
    }

    /**
     * Delete the files in a folder and below it, and no folder. A link goes, and what it leads to stays
     *
     * @param  int  $end  When to stop (LooseFiles::in)
     * @param  bool  $isAdded  What a link of an added place leads to is not of this place. On the disk of the server, an operator can have
     *                         moved a folder with a link: its files are ours, and only a person can delete them
     * @return bool False: the time was over before the last one
     *
     * @throws RuntimeException There is such a link
     */
    public function empty(string $path, int $end, bool $isAdded): bool
    {
        if (! is_dir($this->root.'/'.$path)) {
            return true;
        }
        if (! $isAdded && is_link($this->root.'/'.$path)) {
            throw new RuntimeException(self::movedBy($this->root.'/'.$path));
        }
        $link = null;
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root.'/'.$path, FilesystemIterator::SKIP_DOTS), flags: RecursiveIteratorIterator::CATCH_GET_CHILD);
        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if (hrtime(true) > $end) {
                return false;
            }
            if (! $isAdded && $file->isLink() && $file->isDir()) {
                $link = $file->getPathname();
            } elseif ($file->isLink() || ! $file->isDir()) {
                // What stays is for the library, which says why
                @unlink($file->getPathname());
            }
        }

        return $link === null ? true : throw new RuntimeException(self::movedBy($link));
    }

    private static function movedBy(string $link): string
    {
        return "{$link} is a link to a folder. Delete that folder by hand, then the link";
    }

    /**
     * Whether the file at this path opens and gives its first byte. A disk that died can still have the name of a file in the memory of
     * the server
     */
    public function gives(string $path): bool
    {
        $file = @fopen($this->onThisServer($path), 'rb');
        if ($file === false) {
            return false;
        }
        $first = @fread($file, 1);
        fclose($file);

        return $first !== false;
    }

    /**
     * Wait until the disk itself has a new file and its name, so the row never names a file that a loss of power took
     *
     * @param  bool  $isAdded  On the disk of the server, the answer for the file decides: some file systems have none for a folder
     */
    public function keep(string $path, bool $isAdded): bool
    {
        $file = $this->onThisServer($path);
        $isSafe = [];
        foreach ([$file, dirname($file)] as $at) {
            $handle = @fopen($at, 'r');
            $isSafe[] = $handle !== false && @fsync($handle);
            if ($handle !== false) {
                fclose($handle);
            }
        }

        return $isSafe[0] && ($isSafe[1] || ! $isAdded);
    }

    /**
     * The path begins with the folder of the place, so opening it never asks another server
     *
     * @psalm-taint-escape ssrf
     * @psalm-taint-escape url_path
     * @psalm-taint-escape url_component
     */
    private function onThisServer(string $path): string
    {
        return $this->root.'/'.$path;
    }

    public function freeBytes(): ?int
    {
        $bytes = is_dir($this->root) ? @disk_free_space($this->root) : false;

        return $bytes === false ? null : (int) $bytes;
    }

    public function totalBytes(): ?int
    {
        $bytes = is_dir($this->root) ? @disk_total_space($this->root) : false;

        return $bytes === false ? null : (int) $bytes;
    }

    /**
     * The path itself, or the folder above it that is there
     */
    private function nearest(string $path): string
    {
        $at = $this->root.'/'.$path;
        while ($at !== $this->root && ! file_exists($at) && ! is_link($at)) {
            $at = dirname($at);
        }

        return $at;
    }

    /**
     * The folders of the instance that no place shares, with their names for the operator
     *
     * @return array<string, string>
     */
    private function others(): array
    {
        $others = ['the folder that the web server sends' => public_path(), 'the folder storage/app' => storage_path('app')];
        foreach (array_keys(FilePlaces::OF_TODAY) as $place) {
            $root = self::rootOf($place);
            if ($root !== null) {
                $others["the place \"{$place}\""] = $root;
            }
        }

        return $others;
    }

    /**
     * The folders of the other added places
     *
     * @return array<string, string>
     */
    private function addedOnes(): array
    {
        /** @var array<string, array{holds: string, problem: ?string}> $added */
        $added = config('filesystems.added_places', []);
        $folders = [];
        foreach (array_keys($added) as $place) {
            $root = $place === $this->name ? null : self::rootOf($place);
            if ($root !== null) {
                $folders[$place] = $root;
            }
        }

        return $folders;
    }

    private static function rootOf(string $place): ?string
    {
        $root = config("filesystems.disks.{$place}.root");

        return is_string($root) && $root !== '' ? $root : null;
    }

    private static function isIn(string $folder, string $other): bool
    {
        return $folder === $other || str_starts_with($folder.'/', rtrim($other, '/').'/');
    }

    private static function device(string $folder): ?int
    {
        $facts = @stat($folder);

        return $facts === false ? null : $facts['dev'];
    }
}
