<?php

namespace App\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The folder where an export makes its files, until they are one archive. Only the user of the application opens it.
 *
 * The process of the export holds a lock on it, and the system ends this lock with the process. So a folder whose lock is free is of an export
 * that stopped before its end, with its process or with the server: it goes with the next export, or within a minute with `storage:settle`.
 *
 * It is beside the archives, and not in the folder of the system for temporary files: in a container, the scheduler has another one of these
 */
final class ExportFolder
{
    public const string DISK = 'local';

    public const string DIRECTORY = 'exports';

    private const string WORK = self::DIRECTORY.'/work';

    private const string LOCK = '/.lock';

    private const string ARCHIVE = '/archive.zip';

    private const int ATTEMPTS = 5;

    /**
     * @param  resource  $lock
     */
    private function __construct(public readonly string $path, private $lock) {}

    /**
     * A new one for this process, after the ones of the exports that stopped went
     */
    public static function open(): self
    {
        // An old folder that does not go is no reason to refuse an export
        rescue(self::deleteStopped(...));
        $work = Storage::disk(self::DISK)->path(self::WORK);
        File::ensureDirectoryExists($work, 0700);
        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $path = $work.'/'.Str::random(16);
            $lock = @mkdir($path, 0700) ? self::lock($path) : null;
            if ($lock !== null) {
                return new self($path, $lock);
            }
        }

        throw new RuntimeException("Cannot make a folder for the files of the export in {$work}. Can the user of the application write there, and does this file system have locks?");
    }

    /**
     * Where the export writes its archive: it is whole when it leaves this folder
     */
    public function archive(): string
    {
        return $this->path.self::ARCHIVE;
    }

    /**
     * The archive is done: it goes beside the other ones, and only the user of the application reads it
     *
     * @return string Its path on this server
     */
    public function finish(string $name): string
    {
        $path = Storage::disk(self::DISK)->path(self::DIRECTORY.'/'.$name);
        if (! chmod($this->archive(), 0600) || ! rename($this->archive(), $path)) {
            throw new RuntimeException('Cannot write the export file');
        }

        return $path;
    }

    /**
     * The end of the export, with or without an archive
     */
    public function close(): void
    {
        File::deleteDirectory($this->path);
        fclose($this->lock);
    }

    /**
     * The folders of the exports that stopped before their end go. An export that still works keeps its own, however long it takes
     */
    public static function deleteStopped(): int
    {
        $deleted = 0;
        $work = Storage::disk(self::DISK)->path(self::WORK);
        /** @var list<string> $folders */
        $folders = is_dir($work) ? File::directories($work) : [];
        foreach ($folders as $path) {
            $lock = self::lock($path);
            if ($lock === null) {
                continue;
            }
            $deleted += File::deleteDirectory($path) ? 1 : 0;
            fclose($lock);
        }
        if ($deleted > 0) {
            Log::warning('An export stopped before its end: its files are gone', ['exports' => $deleted]);
        }

        return $deleted;
    }

    /**
     * @return ?resource Null: another process holds it, or took the folder away
     */
    private static function lock(string $path)
    {
        $lock = @fopen($path.self::LOCK, 'c');
        if ($lock === false) {
            return null;
        }
        clearstatcache();
        // The lock of a file that somebody deleted since it was opened is no lock
        if (flock($lock, LOCK_EX | LOCK_NB) && @fileinode($path.self::LOCK) === (fstat($lock)['ino'] ?? null)) {
            return $lock;
        }
        fclose($lock);

        return null;
    }
}
