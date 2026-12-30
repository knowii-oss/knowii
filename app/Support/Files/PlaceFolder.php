<?php

namespace App\Support\Files;

/**
 * The folder of an added place on this server (#1943, ADR 0100): facts about it, without the database. PlaceState decides what they mean.
 */
final readonly class PlaceFolder
{
    private function __construct(private string $name, public string $root) {}

    /**
     * Null: the settings give this place no disk
     */
    public static function of(string $name): ?self
    {
        $root = config("filesystems.disks.{$name}.root");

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
        clearstatcache();
        $at = $this->nearest($path);
        $full = $this->root.'/'.$path;
        if ($at === $full) {
            return false;
        }
        $names = @scandir($at);

        return $names !== false && ! in_array(explode('/', substr($full, strlen($at) + 1))[0], $names, true);
    }

    /**
     * Whether the file at this path opens and gives its first byte. A disk that died can still have the name of a file in the memory of
     * the server
     */
    public function gives(string $path): bool
    {
        $file = @fopen($this->root.'/'.$path, 'rb');
        if ($file === false) {
            return false;
        }
        $first = @fread($file, 1);
        fclose($file);

        return $first !== false;
    }

    /**
     * Wait until the disk itself has a new file and its name
     */
    public function keep(string $path): bool
    {
        $file = $this->onThisServer($path);
        foreach ([$file, dirname($file)] as $at) {
            $handle = @fopen($at, 'r');
            if ($handle === false) {
                return false;
            }
            $isSafe = @fsync($handle);
            fclose($handle);
            if (! $isSafe) {
                return false;
            }
        }

        return true;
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
