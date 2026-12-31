<?php

namespace Tests;

use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * A folder of this computer behind an address of its own (`hooked://`): a test does something in the moment before a lock or after a delete,
 * where another process can come in between. It has only what the folder of an export uses
 */
final class HookedDisk
{
    /** @var (Closure(string): bool)|null Gets the path. False: this disk has no locks */
    public static ?Closure $beforeALock = null;

    /** @var (Closure(string): void)|null Gets the path */
    public static ?Closure $afterADelete = null;

    /** @var resource|null */
    public $context;

    /** @var resource */
    private $file;

    /** @var list<string> */
    private array $names = [];

    private int $read = 0;

    private string $path = '';

    /**
     * The disk with this name is a new, empty folder behind the address
     */
    public static function use(string $disk): Filesystem
    {
        self::forget();
        stream_wrapper_register('hooked', self::class);
        $hooked = Storage::build(['driver' => 'local', 'root' => 'hooked://'.Storage::fake($disk)->path('')]);
        Storage::set($disk, $hooked);

        return $hooked;
    }

    public static function forget(): void
    {
        self::$beforeALock = self::$afterADelete = null;
        if (in_array('hooked', stream_get_wrappers(), true)) {
            stream_wrapper_unregister('hooked');
        }
    }

    private static function onDisk(string $address): string
    {
        return substr($address, strlen('hooked://'));
    }

    public function stream_open(string $address, string $mode): bool
    {
        $this->path = self::onDisk($address);
        $file = @fopen($this->path, $mode);
        if ($file !== false) {
            $this->file = $file;
        }

        return $file !== false;
    }

    public function stream_lock(int $operation): bool
    {
        return (self::$beforeALock === null || (self::$beforeALock)($this->path)) && flock($this->file, $operation);
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return fstat($this->file);
    }

    public function stream_write(string $data): int
    {
        return (int) fwrite($this->file, $data);
    }

    public function stream_close(): void
    {
        fclose($this->file);
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $address): array|false
    {
        clearstatcache();

        return @stat(self::onDisk($address));
    }

    public function unlink(string $address): bool
    {
        $isGone = @unlink(self::onDisk($address));
        if (self::$afterADelete !== null) {
            (self::$afterADelete)(self::onDisk($address));
        }

        return $isGone;
    }

    public function mkdir(string $address, int $mode, int $options): bool
    {
        return @mkdir(self::onDisk($address), $mode, ($options & STREAM_MKDIR_RECURSIVE) !== 0);
    }

    public function rmdir(string $address): bool
    {
        return @rmdir(self::onDisk($address));
    }

    public function dir_opendir(string $address): bool
    {
        $names = @scandir(self::onDisk($address));
        // The lock comes first here. A disk gives the names in an order of its own
        $this->names = $names === false ? [] : array_values(array_diff($names, ['.', '..']));

        return $names !== false;
    }

    public function dir_readdir(): string|false
    {
        return $this->names[$this->read++] ?? false;
    }

    public function dir_rewinddir(): bool
    {
        $this->read = 0;

        return true;
    }

    public function dir_closedir(): bool
    {
        return true;
    }
}
