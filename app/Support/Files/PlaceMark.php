<?php

namespace App\Support\Files;

/**
 * The mark of an added place (#1943, ADR 0100): a small file with random words and the address of the instance. The same words are in the
 * database. A folder without them is not the place: its disk is not mounted, or it is another disk.
 */
final readonly class PlaceMark
{
    /** WARNING: aligned with the backup in SELF_HOSTING.md */
    public const string FILE = '.knowii-place.json';

    private const int MAX_BYTES = 2048;

    /**
     * @param  ?string  $mark  Null with the address: the file is no whole mark, or nobody can read it
     */
    private function __construct(private ?string $mark, public ?string $address) {}

    /**
     * What is in a folder. Null: it has no mark
     */
    public static function read(string $folder): ?self
    {
        $file = $folder.'/'.self::FILE;
        clearstatcache(true, $file);
        $text = @file_get_contents($file, length: self::MAX_BYTES);
        if ($text === false) {
            return file_exists($file) ? new self(null, null) : null;
        }
        $data = json_decode($text, true);
        [$mark, $address] = is_array($data) ? [$data['mark'] ?? null, $data['address'] ?? null] : [null, null];

        return is_string($mark) && $mark !== '' && is_string($address) ? new self($mark, $address) : new self(null, null);
    }

    /**
     * Whether the file gave its words. A disk with an error does not, and a file that somebody changed has none
     */
    public function isWhole(): bool
    {
        return $this->mark !== null;
    }

    public function is(string $mark): bool
    {
        return $this->mark !== null && hash_equals($this->mark, $mark);
    }

    /**
     * Whether the file names this instance. A copy of the instance has the same words in its database, and another address
     */
    public function isOfThisInstance(): bool
    {
        return $this->address === self::here();
    }

    /**
     * For the operator, when the file names another instance: a sentence with both addresses, after a space. Else nothing
     */
    public function whose(): string
    {
        return $this->address === null || $this->isOfThisInstance() ? '' : " Its mark names {$this->address}, and this instance is ".self::here().'.';
    }

    /**
     * The address of this instance, as each mark has it
     */
    public static function here(): string
    {
        return mb_strtolower(TextAddresses::instance());
    }

    /**
     * The first mark of a folder, safe on its disk
     *
     * @return bool False: there is a file already, or the disk refused. The disk keeps no part
     */
    public static function make(string $folder, string $mark): bool
    {
        return self::write($folder.'/'.self::FILE, $mark, 'x') && self::settle($folder);
    }

    /**
     * Another mark in place of the one that is there. The old one stays until the new one is whole
     */
    public static function replace(string $folder, string $mark): bool
    {
        $new = $folder.'/'.self::FILE.'.new';
        if (! self::write($new, $mark, 'w') || ! @rename($new, $folder.'/'.self::FILE)) {
            @unlink($new);

            return false;
        }

        return self::settle($folder);
    }

    /**
     * Take back a mark that this process made
     */
    public static function remove(string $folder): void
    {
        @unlink($folder.'/'.self::FILE);
    }

    private static function write(string $file, string $mark, string $mode): bool
    {
        $handle = @fopen($file, $mode);
        if ($handle === false) {
            return false;
        }
        $text = json_encode(['mark' => $mark, 'address' => self::here(), 'about' => 'Knowii keeps files of its members here. Do not delete this file.'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
        $isWhole = @fwrite($handle, $text) === strlen($text) && @fflush($handle) && @fsync($handle);
        fclose($handle);
        if (! $isWhole) {
            @unlink($file);

            return false;
        }

        // Each user of the server can read it, whatever the umask of who runs the check: PHP-FPM can be another user
        return @chmod($file, 0644);
    }

    /**
     * The name of a new file is safe when its folder is
     */
    private static function settle(string $folder): bool
    {
        $handle = @fopen($folder, 'r');
        if ($handle === false) {
            return false;
        }
        $isSafe = @fsync($handle);
        fclose($handle);

        return $isSafe;
    }
}
