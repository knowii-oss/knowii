<?php

namespace App\Support\Files;

use Closure;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/**
 * Where the images of the members are stored (#1945). The row of an image names its disk: every reader and every delete asks
 * the row, so a change of the setting is for new images only.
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
     * The disk with this name, or null when the configuration does not have it: one image is missing then, and nothing else stops.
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
     * The address of an image, or null without one
     */
    public static function url(?string $disk, ?string $path): ?string
    {
        return $disk === null || $path === null ? null : self::open($disk)?->url($path);
    }

    /**
     * Delete the image that a row held
     */
    public static function deleteFile(?string $disk, ?string $path): void
    {
        if ($disk !== null && $path !== null) {
            self::deleteFrom($disk, $path, static fn (FilesystemAdapter $storage): bool => $storage->delete($path));
        }
    }

    /**
     * Delete the folder of a row that goes, on each disk that can hold its images
     */
    public static function deleteFolder(string $folder, ?string ...$named): void
    {
        foreach (self::disksOf(...$named) as $disk) {
            self::deleteFrom($disk, $folder, static fn (FilesystemAdapter $storage): bool => $storage->deleteDirectory($folder));
        }
    }

    /**
     * The row is gone or names another file already, so a disk that does not answer stops nothing: the log has the disk, the path
     * and the reason for the operator
     *
     * @param  Closure(FilesystemAdapter): bool  $delete
     */
    private static function deleteFrom(string $disk, string $path, Closure $delete): void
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
            Log::error('Files of a row that is gone are still on their disk', ['disk' => $disk, 'path' => $path, 'reason' => $reason]);
        }
    }
}
