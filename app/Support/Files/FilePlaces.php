<?php

namespace App\Support\Files;

use App\Enums\KnowiiFileKind;
use App\Models\Community;
use Closure;
use Generator;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use League\Flysystem\FileAttributes;
use Throwable;

/**
 * The one door to the files of the members (#1943, ADR 0100). The row of a community says where its new files go: a writer asks
 * `forNew`. The row of a file says where the file is (#1945): every reader and every delete asks the row.
 *
 * A place is a disk of the list `places` in config/filesystems.php.
 */
final class FilePlaces
{
    /**
     * The place that the web server sends by itself: the images, and the pictures of the instance
     */
    public const string PUBLIC = 'public';

    /**
     * The places that each instance has, with the kinds of files (KnowiiFileKind) that each one holds. WARNING: aligned with the disks of
     * config/filesystems.php and with the defaults of the columns of `communities`
     */
    public const array OF_TODAY = [
        self::PUBLIC => ['images', 'pictures'],
        'local' => ['course_files'],
        'replays' => ['films'],
    ];

    /**
     * The folders that a delete takes: the one of an item (a file of a course, an article or its images, a web page, an account), and
     * the one of the films of a community. A folder goes with all that is in it, so no other one ever does
     */
    private const string FOLDERS = '~\A(course-materials/[a-z0-9]+/[a-z0-9]+|films/[a-z0-9]+|community-resources/[a-z0-9]+(/images)?|resources/[a-z0-9]+|avatars/[a-z0-9]+)\z~i';

    /**
     * Where a new file of a community goes. Ask once, and keep the answer until the row of the file is written
     *
     * @throws InvalidArgumentException When this kind cannot have the path, or when the place of the community does not hold this kind
     */
    public static function forNew(Community $community, KnowiiFileKind $kind, string $path): NewFile
    {
        $column = $kind->column() ?? throw new InvalidArgumentException('A picture belongs to the instance: ask forNewPicture');
        // Not the model of the caller: the place can be another one since it was read
        $place = Community::query()->whereKey($community->id)->valueOrFail($column);

        return self::newFile(is_string($place) ? $place : '', $kind, $path, $community->cuid);
    }

    /**
     * Where a new picture goes: of an account, or the cover or the icon of a web page. Communities share them
     */
    public static function forNewPicture(string $path): NewFile
    {
        return self::newFile(self::PUBLIC, KnowiiFileKind::Pictures, $path, null);
    }

    /**
     * An image that has its row: its smaller versions go where the row says that it is (NewFile::also)
     */
    public static function beside(string $place, string $path): NewFile
    {
        return self::atPlace($place, KnowiiFileKind::Images, $path);
    }

    /**
     * The places that hold this kind of file
     *
     * @return list<string>
     */
    public static function holding(KnowiiFileKind $kind): array
    {
        return array_keys(array_filter(self::places(), static fn (array $kinds): bool => in_array($kind->value, $kinds, true)));
    }

    private static function newFile(string $place, KnowiiFileKind $kind, string $path, ?string $community): NewFile
    {
        if (! $kind->takes($path, $community)) {
            throw new InvalidArgumentException("A new file of the kind {$kind->value} cannot have the path {$path}");
        }

        return self::atPlace($place, $kind, $path);
    }

    private static function atPlace(string $place, KnowiiFileKind $kind, string $path): NewFile
    {
        $kinds = self::places()[$place] ?? [];
        // The list of an operator can be wrong after the update that looked at it
        $isMixed = array_any($kinds, static fn (string $other): bool => KnowiiFileKind::tryFrom($other)?->isPrivate() === ! $kind->isPrivate());
        if (! in_array($kind->value, $kinds, true) || $isMixed || ($kind->isPrivate() && $place === self::PUBLIC)) {
            throw new InvalidArgumentException("The place \"{$place}\" does not hold files of the kind {$kind->value}");
        }

        return new NewFile(Storage::disk($place), $place, $path, $kind);
    }

    /**
     * @return array<string, list<string>>
     */
    private static function places(): array
    {
        // During an update, the stored configuration can be the one of the release before, which has no list
        /** @var array<string, list<string>> $places */
        $places = config('filesystems.places', self::OF_TODAY);

        return $places;
    }

    /**
     * The places that can hold the images of a row that goes: the ones that the caller names, and the public one, because an image is
     * written before its row names it
     *
     * @return list<string>
     */
    public static function disksOf(?string ...$named): array
    {
        $disks = array_filter([...array_values($named), self::PUBLIC], static fn (?string $disk): bool => $disk !== null);

        return array_values(array_unique($disks));
    }

    /**
     * Whether the configuration has this place. A row can name a place that is gone from it: its file is missing then, and nothing
     * else stops
     */
    public static function has(string $place): bool
    {
        return array_key_exists($place, self::places());
    }

    /**
     * The file that a row names, or null: it is not there
     */
    public static function find(string $place, string $path): ?PlacedFile
    {
        $disk = self::open($place);

        return $disk?->exists($path) === true ? new PlacedFile($disk, $path) : null;
    }

    /**
     * The path of a file or of a folder on this server, for a program that reads it by itself (the web server, a zip file). It can lead
     * to nothing. Null: the place is not on this server
     */
    public static function pathOnThisServer(string $place, string $path): ?string
    {
        return config("filesystems.disks.{$place}.driver") === 'local' ? self::open($place)?->path($path) : null;
    }

    /**
     * The files in a folder of a place and below it, with their size and their time. One after the other: a folder can hold the images
     * of all articles of the instance
     *
     * @return Generator<int, FileAttributes>
     */
    public static function files(string $place, string $folder): Generator
    {
        foreach (self::open($place)?->getDriver()->listContents($folder, true) ?? [] as $file) {
            if ($file instanceof FileAttributes) {
                yield $file;
            }
        }
    }

    /**
     * @return list<string> The names of the folders in a folder of a place
     */
    public static function folders(string $place, string $folder): array
    {
        return array_map(basename(...), self::open($place)?->directories($folder) ?? []);
    }

    /**
     * The disk of a place, for this class alone: everybody else gets a file, never a disk, so nobody writes beside the door. A disk
     * that does not open (a driver without its package, a key that is missing) is a fault, and it is thrown
     */
    private static function open(string $place): ?FilesystemAdapter
    {
        return self::has($place) ? Storage::disk($place) : null;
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

    /**
     * @return bool Whether the disk has the folder no more
     */
    public static function deleteFolderOn(string $disk, string $folder): bool
    {
        if (preg_match(self::FOLDERS, $folder) !== 1) {
            self::tell($disk, $folder, 'This is not the folder of one item');

            return false;
        }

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
            self::tell($disk, $path, $reason);
        }

        return $reason === null;
    }

    private static function tell(string $disk, string $path, string $reason): void
    {
        Log::error('Files that a delete could not take are still on their disk', ['disk' => $disk, 'path' => $path, 'reason' => $reason]);
    }
}
