<?php

namespace App\Support\Files;

use Closure;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/**
 * Where the files of the members are stored (#1945). The row of a file names its disk: every reader and every delete asks the row,
 * so a change of the setting is for new files only.
 */
final class FilePlaces
{
    /**
     * The disk of a new image: an upload, an avatar, the cover and the icon of a resource, an image of a captured article
     */
    public static function diskOfNewImages(): string
    {
        $disk = config('filesystems.uploads_disk');

        return is_string($disk) && $disk !== '' ? $disk : 'public';
    }

    /**
     * The disks that can hold the images of a row that goes: the ones that the row names, and the one of new images, because an
     * image is written before its row names it
     *
     * @return list<string>
     */
    public static function disksOf(?string ...$named): array
    {
        $disks = array_filter([...array_values($named), self::diskOfNewImages()], static fn (?string $disk): bool => $disk !== null);

        return array_values(array_unique($disks));
    }

    /**
     * The disk with this name, or null when the configuration does not have it: one file is missing then, and nothing else stops.
     * A disk that the configuration has and that does not open (a driver without its package, a key that is missing) is a fault,
     * and it is thrown
     */
    public static function open(string $disk): ?FilesystemAdapter
    {
        try {
            return Storage::disk($disk);
        } catch (InvalidArgumentException $e) {
            // The same class says "no such disk" and "this disk has a wrong value"
            return config('filesystems.disks.'.$disk) === null ? null : throw $e;
        }
    }

    /**
     * Delete the image that a row held
     */
    public static function deleteFile(?string $disk, ?string $path): void
    {
        if ($disk !== null && $path !== null) {
            self::deleteFiles($disk, [$path]);
        }
    }

    /**
     * Delete the files that a row held
     *
     * @param  non-empty-list<string>  $paths
     * @return bool Whether the disk has none of them any more
     */
    public static function deleteFiles(string $disk, array $paths): bool
    {
        return self::deleteFrom($disk, $paths[0], static fn (FilesystemAdapter $storage): bool => $storage->delete($paths));
    }

    /**
     * Delete the folder of a row that goes, on each disk that can hold its images
     */
    public static function deleteFolder(string $folder, ?string ...$named): void
    {
        foreach (self::disksOf(...$named) as $disk) {
            self::deleteFolderOn($disk, $folder);
        }
    }

    public static function deleteFolderOn(string $disk, string $folder): bool
    {
        return self::deleteFrom($disk, $folder, static fn (FilesystemAdapter $storage): bool => $storage->deleteDirectory($folder));
    }

    /**
     * A disk that does not answer stops nothing: the log has the disk, the path and the reason for the operator. Most callers have
     * no row any more, so nothing else says it
     *
     * @param  Closure(FilesystemAdapter): bool  $delete
     */
    private static function deleteFrom(string $disk, string $path, Closure $delete): bool
    {
        try {
            $storage = self::open($disk);
            $reason = match (true) {
                $storage === null => 'The disk is not in the configuration',
                ! $delete($storage) => 'The disk refused',
                default => null,
            };
        } catch (Throwable $e) {
            $reason = $e->getMessage();
        }
        if ($reason !== null) {
            Log::error('Files that a delete could not take are still on their disk', ['disk' => $disk, 'path' => $path, 'reason' => $reason]);
        }

        return $reason === null;
    }
}
