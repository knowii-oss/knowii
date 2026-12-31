<?php

namespace App\Support;

use App\Exceptions\BusinessException;
use FilesystemIterator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use SplFileInfo;
use Throwable;

/**
 * The folder where an export makes its files, until they are one archive. Only the user of the application opens it.
 *
 * The process of the export holds a lock on it, and the system ends this lock with the process. So a folder whose lock is free is of an export
 * that stopped before its end, with its process or with the server: it goes with the next export, or with the next `storage:settle`.
 *
 * It is beside the archives, and not in the folder of the system for temporary files: the container of the scheduler has its own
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
     *
     * @param  ?int  $user  The user of this process. A test names another one
     */
    public static function open(?int $user = null): self
    {
        $owner = (int) @fileowner(Storage::disk(self::DISK)->path(''));
        if (($user ?? posix_geteuid()) === 0 && $owner !== 0) {
            throw new BusinessException("Run this command as the user of the application, not as root: the application can neither delete nor back up the files of root. Put this before it: sudo -u '#{$owner}'");
        }
        // An old folder that does not go is no reason to refuse an export
        rescue(self::deleteStopped(...));
        $work = Storage::disk(self::DISK)->path(self::WORK);
        // Another export can make it at the same moment
        @mkdir($work, 0700, true);
        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $path = $work.'/'.Str::random(16);
            if (! @mkdir($path, 0700)) {
                continue;
            }
            $lock = rescue(static fn () => self::lock($path), report: false);
            if ($lock !== null) {
                return new self($path, $lock);
            }
            // Without a lock, nobody could take it away later
            @unlink($path.self::LOCK);
            @rmdir($path);
        }

        throw new RuntimeException("Cannot make a folder for the files of the export in {$work}. Can the user of the application write there, is there space on the disk, and does its file system have locks (flock)?");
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
        self::delete($this->path, $this->lock);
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
            try {
                $lock = self::lock($path);
                $deleted += $lock !== null && self::delete($path, $lock) ? 1 : 0;
            } catch (Throwable $e) {
                // The ones after it go. This runs each minute, and one line in an hour is enough. A folder that is gone now was taken by its own export
                clearstatcache();
                if (is_dir($path) && Cache::add('export-folder:'.basename($path), true, now()->addHour())) {
                    Log::error('The files of an export that stopped do not go', ['folder' => $path, 'problem' => $e->getMessage()]);
                }
            }
        }
        if ($deleted > 0) {
            Log::warning('An export stopped before its end: its files are gone', ['exports' => $deleted]);
        }

        return $deleted;
    }

    /**
     * The files go first and the lock goes last: a folder that is half gone looks like the one of an export that stopped
     *
     * @param  resource  $lock
     * @return bool Whether it is gone, with files of an export in it
     */
    private static function delete(string $path, $lock): bool
    {
        $hadFiles = false;
        /** @var SplFileInfo $file */
        foreach (new FilesystemIterator($path) as $file) {
            if ('/'.$file->getFilename() !== self::LOCK) {
                $hadFiles = true;
                $file->isDir() ? File::deleteDirectory($file->getPathname()) : File::delete($file->getPathname());
            }
        }
        File::delete($path.self::LOCK);
        // A network disk keeps a deleted file until nobody has it open, and the folder with it
        fclose($lock);

        return @rmdir($path) && $hadFiles;
    }

    /**
     * @return ?resource Null: another process holds it, or took the folder away
     */
    private static function lock(string $path)
    {
        $lock = @fopen($path.self::LOCK, 'c');
        clearstatcache();
        if ($lock === false) {
            return is_dir($path) ? throw new RuntimeException("Cannot open {$path}".self::LOCK.': '.(error_get_last()['message'] ?? '')) : null;
        }
        // The lock of a file that somebody deleted since it was opened is no lock
        if (flock($lock, LOCK_EX | LOCK_NB) && @fileinode($path.self::LOCK) === (fstat($lock)['ino'] ?? null)) {
            return $lock;
        }
        fclose($lock);

        return null;
    }
}
