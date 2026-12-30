<?php

namespace App\Support\Files;

use App\Enums\KnowiiFileKind;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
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
     * stays there: a part would keep the disk full
     */
    public function write(string|UploadedFile $contents): bool
    {
        try {
            $options = ['visibility' => $this->kind->isPrivate() ? 'private' : 'public'];
            $isWritten = is_string($contents)
                ? $this->disk->put($this->path, $contents, $options) !== false && $this->disk->size($this->path) === strlen($contents)
                : $this->disk->putFileAs(dirname($this->path), $contents, basename($this->path), $options) !== false && $this->disk->size($this->path) === filesize($contents->getRealPath());
        } catch (Throwable $e) {
            $this->giveUp();

            throw $e;
        }
        if (! $isWritten) {
            $this->giveUp();
        }

        return $isWritten;
    }

    /**
     * No row will name this file: it goes. A file of a course has a folder of its own, which goes with it
     */
    public function giveUp(): void
    {
        $this->kind === KnowiiFileKind::CourseFiles
            ? FilePlaces::deleteFolderOn($this->place, dirname($this->path))
            : FilePlaces::deleteFile($this->place, $this->path);
    }
}
