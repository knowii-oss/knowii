<?php

namespace App\Support\Files;

use App\Enums\KnowiiFileKind;
use App\Exceptions\StorageUnavailableException;
use App\Models\Community;
use Closure;
use Generator;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use League\Flysystem\FileAttributes;
use League\Flysystem\UnableToListContents;
use Throwable;

/**
 * The one door to the files of the members (#1943, ADR 0100). The row of a community says where its new files go: a writer asks
 * `forNew`. The row of a file says where the file is (#1945): every reader and every delete asks the row.
 *
 * A place is a disk of the list `places` in config/filesystems.php. An added place is asked for its mark each time (PlaceState): a place
 * that is closed takes no file and gives none away, and "the file is not there" is said only when it is true.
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
     * @throws StorageUnavailableException When the place is closed. The file goes to no other one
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
        // First: the settings of a place that is closed can say something else than what it holds
        $problem = self::whyNot($place, $path);
        if ($problem !== null) {
            throw StorageUnavailableException::toStore($place, $problem);
        }
        $kinds = self::places()[$place] ?? [];
        // The list of an operator can be wrong after the update that looked at it
        $isMixed = array_any($kinds, static fn (string $other): bool => KnowiiFileKind::tryFrom($other)?->isPrivate() === ! $kind->isPrivate());
        if (! in_array($kind->value, $kinds, true) || $isMixed || ($kind->isPrivate() && $place === self::PUBLIC)) {
            throw new InvalidArgumentException("The place \"{$place}\" does not hold files of the kind {$kind->value}");
        }

        return new NewFile(Storage::disk($place), $place, $path, $kind);
    }

    /**
     * Why nobody can write or delete at this path of a place now, or null. A writer asks it a second time after its last byte: another
     * folder can be at the place by then
     */
    public static function whyNot(string $place, string $path): ?string
    {
        $state = PlaceState::of($place);
        if (! $state->writes) {
            return $state->tell()->problem;
        }

        return self::folderOf($place)?->holds($path) === false ? "The path {$path} leads out of the place \"{$place}\"" : null;
    }

    /**
     * Whether an operator added this place: it can be away, and the places of today cannot
     */
    public static function isAdded(string $place): bool
    {
        return array_key_exists($place, config()->array('filesystems.added_places', [])) || ! self::has($place);
    }

    /**
     * Whether a place says for sure which files it has. Where it does not, a row goes on naming it
     */
    public static function knows(string $place): bool
    {
        return PlaceState::of($place)->tell()->knows;
    }

    /**
     * The folder of an added place. Null for a place of today: an operator can have moved a part of it with a link
     */
    private static function folderOf(string $place): ?PlaceFolder
    {
        return self::isAdded($place) ? PlaceFolder::of($place) : null;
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
     * Whether the settings have this place. A row can name a place that is gone from them: nobody knows its file then
     */
    public static function has(string $place): bool
    {
        return array_key_exists($place, self::places());
    }

    /**
     * The file that a row names, or null: it is not there, for sure
     *
     * @throws StorageUnavailableException When nobody knows whether it is there
     */
    public static function find(string $place, string $path): ?PlacedFile
    {
        $state = PlaceState::of($place);
        $folder = self::folderOf($place);
        if ($state->opens && $folder?->holds($path) !== false) {
            $disk = Storage::disk($place);
            if ($disk->exists($path) && $folder?->gives($path) !== false) {
                return new PlacedFile($disk, $place, $path);
            }
            // The mark is right before the list and after it: a disk that left or came back in between says nothing about the file
            if ($folder === null || ($state->knows && $folder->isWithout($path) && ($state = PlaceState::of($place))->knows)) {
                return null;
            }
        }

        throw self::notGiven($place, $path, $state);
    }

    /**
     * A file is at an added place, or nobody knows whether it is, and the place does not give it
     *
     * @param  ?PlaceState  $state  What the caller knows of the place. Null: ask now
     */
    public static function notGiven(string $place, string $path, ?PlaceState $state = null): StorageUnavailableException
    {
        return StorageUnavailableException::toOpen($place, ($state ?? PlaceState::of($place))->problemOr("The place \"{$place}\" is open, and it does not give the file {$path}. Look at its disk with dmesg, at the rights of this file and its folders, and for a link in its path."));
    }

    /**
     * The path of a file or of a folder on this server, for a program that reads it by itself (the web server, a zip file). It can lead
     * to nothing. Null: the place is not on this server, or the path leads out of it
     */
    public static function pathOnThisServer(string $place, string $path): ?string
    {
        return config("filesystems.disks.{$place}.driver") === 'local' && PlaceState::of($place)->opens && self::folderOf($place)?->holds($path) !== false
            ? Storage::disk($place)->path($path)
            : null;
    }

    /**
     * The path of a file that is there, for a program that reads it by itself. Null: it is not there, or a place of today does not give it
     *
     * @throws StorageUnavailableException When nobody knows whether it is there, or when an added place does not give it
     */
    public static function readablePath(string $place, string $path): ?string
    {
        if (self::find($place, $path) === null) {
            return null;
        }
        $file = self::pathOnThisServer($place, $path);

        return match (true) {
            $file !== null && is_file($file) && is_readable($file) => $file,
            // It was there a moment ago
            self::isAdded($place) => throw self::notGiven($place, $path),
            default => null,
        };
    }

    /**
     * The files in a folder of a place and below it, with their size and their time. One after the other: a folder can hold the images
     * of all articles of the instance
     *
     * @return Generator<int, FileAttributes>
     *
     * @throws StorageUnavailableException When the place does not give its whole list: also after the last file, when the place went away
     */
    public static function files(string $place, string $folder): Generator
    {
        try {
            foreach (self::open($place, $folder)->getDriver()->listContents($folder, true) as $file) {
                if ($file instanceof FileAttributes) {
                    yield $file;
                }
            }
        } catch (UnableToListContents $e) {
            throw self::isAdded($place) ? StorageUnavailableException::toOpen($place, $e->getMessage()) : $e;
        }
        self::open($place, $folder);
    }

    /**
     * @return list<string> The names of the folders in a folder of a place
     *
     * @throws StorageUnavailableException When the place does not give its list
     */
    public static function folders(string $place, string $folder): array
    {
        try {
            $folders = array_map(basename(...), self::open($place, $folder)->directories($folder));
        } catch (UnableToListContents $e) {
            throw self::isAdded($place) ? StorageUnavailableException::toOpen($place, $e->getMessage()) : $e;
        }
        self::open($place, $folder);

        return $folders;
    }

    /**
     * The disk of a place for a list, for this class alone: everybody else gets a file, never a disk, so nobody writes beside the door. A
     * disk that does not open (a driver without its package, a key that is missing) is a fault, and it is thrown
     *
     * @throws StorageUnavailableException
     */
    private static function open(string $place, string $path): FilesystemAdapter
    {
        $state = PlaceState::of($place);
        $folder = self::folderOf($place);
        // A folder that is not there has an empty list only when this is sure
        if (! $state->knows || $folder?->holds($path) === false || ($folder !== null && ! is_dir($folder->root.'/'.$path) && ! $folder->isWithout($path))) {
            throw StorageUnavailableException::toOpen($place, $state->problemOr("The place \"{$place}\" is open, and it does not give the list of {$path}. Look at its disk with dmesg, and at the rights of this folder."));
        }

        return Storage::disk($place);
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
    private static function deleteFrom(string $place, string $path, Closure $delete): bool
    {
        try {
            $reason = self::whyNot($place, $path) ?? match (true) {
                ! $delete(Storage::disk($place)) => 'The disk refused',
                // The library says "it is gone" also for a disk that gives no answer, and for a disk that went away in between
                self::folderOf($place)?->isWithout($path) === false => 'The disk does not say that they are gone',
                default => self::whyNot($place, $path),
            };
        } catch (Throwable $e) {
            $reason = $e->getMessage();
        }
        if ($reason !== null) {
            self::tell($place, $path, $reason);
        }

        return $reason === null;
    }

    private static function tell(string $disk, string $path, string $reason): void
    {
        Log::error('Files that a delete could not take are still on their disk', ['disk' => $disk, 'path' => $path, 'reason' => $reason]);
    }
}
