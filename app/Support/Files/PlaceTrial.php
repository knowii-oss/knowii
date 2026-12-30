<?php

namespace App\Support\Files;

use Closure;

/**
 * Everything that the application does at an added place, tried once (#1943): make a folder, write a small file and a large one, read them
 * back, list them and delete them. The files are in a folder of their own with names that never change, so the next trial takes away what a
 * trial that stopped left there.
 */
final class PlaceTrial
{
    public const string FOLDER = '.knowii-check';

    private const array FILES = ['small', 'large'];

    private const int PART = 1024 * 1024;

    /** What the system said last */
    private string $refusal = '';

    /**
     * @param  ?Closure(string): void  $before
     */
    private function __construct(private readonly string $folder, private readonly int $bytes, private readonly ?Closure $before) {}

    /**
     * @param  int  $bytes  The size of the large file
     * @param  ?Closure(string): void  $before  For a test: called before each step with its name, so that it can be the disk that fails
     * @return array{problem: ?string, seconds: float} What does not work, as the system says it, and the time that the large file took to be safe on the disk
     */
    public static function run(PlaceFolder $folder, int $bytes, ?Closure $before = null): array
    {
        $trial = new self($folder->root.'/'.self::FOLDER, $bytes, $before);
        set_error_handler(static function (int $level, string $message) use ($trial): bool {
            $trial->refusal = trim(substr($message, (int) strrpos($message, ':') + 1));

            return true;
        });
        try {
            $trial->clean();

            return $trial->tryAll();
        } finally {
            $trial->clean();
            restore_error_handler();
        }
    }

    /**
     * @return array{problem: ?string, seconds: float}
     */
    private function tryAll(): array
    {
        if (! mkdir($this->folder, 0700)) {
            return $this->refused('no folder can be made there');
        }
        if ($this->write('small', 64) === null) {
            return $this->refused('no file can be written there');
        }
        $start = hrtime(true);
        $written = $this->write('large', $this->bytes);
        $seconds = (hrtime(true) - $start) / 1e9;
        if ($written === null) {
            return $this->refused('it did not take a file of '.intdiv($this->bytes, 1024 * 1024).' MB');
        }
        $this->isAt('read');
        if (hash_file('sha256', $this->folder.'/large') !== $written) {
            return $this->refused('a file that was read back is not the one that was written');
        }
        $this->isAt('list');
        $names = scandir($this->folder);
        if ($names === false || array_diff(self::FILES, $names) !== []) {
            return $this->refused('its list of files is not complete');
        }
        $this->isAt('delete');
        if (! $this->clean()) {
            return $this->refused('a file cannot be deleted there');
        }

        return ['problem' => null, 'seconds' => max($seconds, 0.001)];
    }

    private function isAt(string $step): void
    {
        if ($this->before !== null) {
            ($this->before)($step);
        }
    }

    /**
     * @return ?string The hash of what was written. Null: the disk refused a part of it
     */
    private function write(string $name, int $bytes): ?string
    {
        $file = fopen($this->folder.'/'.$name, 'x');
        if ($file === false) {
            return null;
        }
        $hash = hash_init('sha256');
        for ($left = $bytes, $isWhole = true; $left > 0 && $isWhole; $left -= self::PART) {
            $part = random_bytes(min(self::PART, $left));
            hash_update($hash, $part);
            $isWhole = fwrite($file, $part) === strlen($part);
        }
        $isWhole = $isWhole && fflush($file) && fsync($file);
        fclose($file);

        return $isWhole ? hash_final($hash) : null;
    }

    /**
     * @return bool Whether nothing of a trial is there
     */
    private function clean(): bool
    {
        if (is_link($this->folder)) {
            return unlink($this->folder);
        }
        foreach (is_dir($this->folder) ? self::FILES : [] as $name) {
            if (file_exists($this->folder.'/'.$name)) {
                unlink($this->folder.'/'.$name);
            }
        }

        return ! is_dir($this->folder) || rmdir($this->folder);
    }

    /**
     * @return array{problem: string, seconds: float}
     */
    private function refused(string $what): array
    {
        return ['problem' => $what.($this->refusal === '' ? '' : " ({$this->refusal})"), 'seconds' => 0.0];
    }
}
