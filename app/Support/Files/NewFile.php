<?php

namespace App\Support\Files;

use App\Enums\KnowiiFileKind;
use App\Exceptions\StorageUnavailableException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;
use Throwable;

/**
 * A file that a writer is about to add (#1943, ADR 0100). FilePlaces makes it and says where it goes. The writer keeps it until its row
 * is written, and writes `place` and `path` into the row.
 */
final readonly class NewFile
{
    /**
     * Only FilePlaces has the disk of a place, so nobody else makes a new file
     */
    public function __construct(private FilesystemAdapter $disk, public string $place, public string $path, private KnowiiFileKind $kind) {}

    /**
     * One more file that belongs to this one, at the same place and in the same folder: a smaller version of an image
     */
    public function also(string $path): self
    {
        if (dirname($path) !== dirname($this->path)) {
            throw new InvalidArgumentException("The file {$path} is not beside {$this->path}");
        }

        return new self($this->disk, $this->place, $path, $this->kind);
    }

    /**
     * Whether the place has the whole file now. When the place refuses, for example because its disk is full, nothing of the file
     * stays there
     *
     * @throws StorageUnavailableException When an added place refuses, or when another folder is there after the last byte
     */
    public function write(string|UploadedFile $contents): bool
    {
        $isAdded = FilePlaces::isAdded($this->place);
        try {
            $options = ['visibility' => $this->kind->isPrivate() ? 'private' : 'public'];
            $isWritten = is_string($contents)
                ? $this->disk->put($this->path, $contents, $options) !== false && $this->disk->size($this->path) === strlen($contents)
                : $this->disk->putFileAs(dirname($this->path), $contents, basename($this->path), $options) !== false && $this->disk->size($this->path) === filesize($contents->getRealPath());
            $problem = match (true) {
                ! $isWritten => 'The disk did not take the whole file',
                // The system says "written" when the bytes are in its memory: a disk that died still takes them for a while
                $isAdded && PlaceFolder::of($this->place)?->keep($this->path) !== true => 'The disk does not say that it has the file. Look at it with dmesg.',
                default => FilePlaces::whyNot($this->place, $this->path),
            };
        } catch (Throwable $e) {
            $this->giveUp();

            throw $isAdded && $e instanceof FilesystemException ? StorageUnavailableException::toStore($this->place, $e->getMessage()) : $e;
        }
        if ($problem !== null) {
            $this->giveUp();
        }

        return match (true) {
            $problem === null => true,
            $isAdded => throw StorageUnavailableException::toStore($this->place, $problem),
            default => false,
        };
    }

    /**
     * No row will name this file: it goes. A file of a course has a folder of its own, which goes with it
     */
    public function giveUp(): void
    {
        if (FilePlaces::isAdded($this->place)) {
            $this->takeBack();

            return;
        }
        $this->kind === KnowiiFileKind::CourseFiles
            ? FilePlaces::deleteFolderOn($this->place, dirname($this->path))
            : FilePlaces::deleteFile($this->place, $this->path);
    }

    /**
     * At an added place, this process takes back what it wrote, whatever folder is there now: the name is new, so the file is its own. The
     * folders that it made go too when they are empty, so nothing stays in the folder of a disk that is away
     */
    private function takeBack(): void
    {
        // The disk says "deleted" also when it gives no answer
        $isDeleted = rescue(fn (): bool => $this->disk->delete($this->path), false, false) && PlaceFolder::of($this->place)?->isWithout($this->path) === true;
        for ($folder = dirname($this->path); $isDeleted && $folder !== '.' && @rmdir($this->disk->path($folder)); $folder = dirname($folder)) {
            // The next one above it
        }
        // The empty folder of a disk that is away has nothing: the file can be on the disk
        if (! $isDeleted || ! rescue(fn (): bool => PlaceState::of($this->place)->writes, false, false)) {
            Log::error('A file that no row names can still be at its place', ['place' => $this->place, 'path' => $this->path]);
        }
    }
}
