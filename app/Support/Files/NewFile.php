<?php

namespace App\Support\Files;

use App\Enums\KnowiiFileKind;
use App\Exceptions\StorageUnavailableException;
use App\Exceptions\TechnicalException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;
use NoDiscard;
use Throwable;

/**
 * A file that a writer is about to add (#1943, ADR 0100). FilePlaces makes it, says where it goes, and gives it a line. The writer keeps it
 * until its row is written, and writes `place` and `path` into the row:
 *
 * 1. `write`, outside the transaction of the row.
 * 2. `named`, in that transaction, after the last write.
 * 3. `giveUp`, after a refusal or an error.
 */
final readonly class NewFile
{
    private const int PART_BYTES = 16 * 1024 * 1024;

    /**
     * Only FilePlaces has the disk of a place, so nobody else makes a new file
     */
    public function __construct(private FilesystemAdapter $disk, public string $place, public string $path, private KnowiiFileKind $kind, private NewLines $lines) {}

    /**
     * One more file that belongs to this one, at the same place and in the same folder: a smaller version of an image, another image of an
     * article. `named` and `giveUp` of one are for all of them
     */
    public function also(string $path): self
    {
        if (! $this->lines->has($path)) {
            $this->announce($path);
        }

        return new self($this->disk, $this->place, $path, $this->kind, $this->lines);
    }

    /**
     * These files have a line from here, before their first byte. Only FilePlaces and `also` call it
     */
    public function announce(string ...$paths): void
    {
        foreach ($paths as $path) {
            if (dirname($path) !== dirname($this->path)) {
                throw new InvalidArgumentException("The file {$path} is not beside {$this->path}");
            }
        }
        $this->lines->add(...array_map($this->line(...), array_values($paths)));
    }

    /**
     * Whether the place has the whole file now. When the place refuses, for example because its disk is full, nothing of the file
     * stays there, and the log has the reason. Look at the answer: after a "no", `named` has nothing of this file to end, so it refuses no row
     *
     * @throws StorageUnavailableException When an added place refuses, or when another folder is there after the last byte
     */
    #[NoDiscard('no row may name a file that is not there')]
    public function write(string|File|UploadedFile $contents): bool
    {
        $isAdded = FilePlaces::isAdded($this->place);
        try {
            $options = ['visibility' => $this->kind->isPrivate() ? 'private' : 'public'];
            $isWritten = is_string($contents)
                ? $this->disk->put($this->path, $contents, $options) !== false && $this->disk->size($this->path) === strlen($contents)
                : $this->copy($contents, $options) && $this->disk->size($this->path) === filesize($contents->getRealPath());
            $problem = match (true) {
                ! $isWritten => 'The disk did not take the whole file',
                // The system says "written" when the bytes are in its memory: a disk that died still takes them for a while
                FilePlaces::folderOnThisServer($this->place)?->keep($this->path, $isAdded) === false => 'The disk does not say that it has the file. Look at it with dmesg.',
                default => FilePlaces::whyNot($this->place, $this->path),
            };
        } catch (Throwable $e) {
            $this->takeBack();

            throw $isAdded && $e instanceof FilesystemException ? StorageUnavailableException::toStore($this->place, $e->getMessage()) : $e;
        }
        if ($problem !== null) {
            $this->takeBack();
        }
        if ($problem !== null && ! $isAdded) {
            // The exception of an added place says it by itself
            Log::error('The disk of the server did not take a new file', ['place' => $this->place, 'path' => $this->path, 'problem' => $problem]);
        }

        return match (true) {
            $problem === null => true,
            $isAdded => throw StorageUnavailableException::toStore($this->place, $problem),
            default => false,
        };
    }

    /**
     * A large file goes to a disk of this server in parts, and each part is on the disk before the next one is read. The small file of
     * somebody else, which has to be on the same disk before its row, then waits for one part and never for a whole film
     *
     * @param  array{visibility: string}  $options
     */
    private function copy(File|UploadedFile $file, array $options): bool
    {
        if ($file->getSize() <= self::PART_BYTES || FilePlaces::folderOnThisServer($this->place) === null) {
            return $this->disk->putFileAs(dirname($this->path), $file, basename($this->path), $options) !== false;
        }
        // The disk makes the file, with the rights of its kind
        if ($this->disk->put($this->path, '', $options) === false) {
            return false;
        }
        $from = @fopen($file->getRealPath(), 'rb');
        $to = @fopen($this->disk->path($this->path), 'ab');
        if ($from === false || $to === false) {
            return false;
        }
        do {
            $bytes = @stream_copy_to_stream($from, $to, self::PART_BYTES);
            $isSafe = $bytes !== false && @fdatasync($to);
        } while ($isSafe && $bytes === self::PART_BYTES);
        fclose($from);
        fclose($to);

        return $isSafe;
    }

    /**
     * The row names this file now, and the ones beside it. Call it in the transaction of the row, after its last write
     *
     * @throws TechnicalException When the file had to go in between, for example with its community: the row is refused
     */
    public function named(): void
    {
        $this->lines->named();
    }

    /**
     * No row will name this file, nor the ones beside it: they go. When the row was written after all, they stay
     */
    public function giveUp(): void
    {
        $this->lines->giveUp();
    }

    /**
     * The writer still has this file for itself, so no row can name it: what it wrote goes, and its line says so.
     *
     * At an added place, this process deletes it itself first, whatever folder is there now: when the disk went away, a part of the file can
     * be in the empty folder of the server, where nobody looks later. The folders that it made go too when they are empty
     */
    private function takeBack(): void
    {
        if (FilePlaces::isAdded($this->place)) {
            // The disk says "deleted" also when it gives no answer
            $isDeleted = rescue(fn (): bool => $this->disk->delete($this->path), false, false) && PlaceFolder::of($this->place)?->isWithout($this->path) === true;
            for ($folder = dirname($this->path); $isDeleted && $folder !== '.' && @rmdir($this->disk->path($folder)); $folder = dirname($folder)) {
                // The next one above it
            }
            if (! $isDeleted) {
                Log::error('A file that no row names can still be at its place', ['place' => $this->place, 'path' => $this->path]);
            }
        }
        $this->lines->giveUp($this->line($this->path));
    }

    /**
     * What the line of a file names: a file of a course has a folder of its own, which goes with it
     */
    private function line(string $path): string
    {
        return $this->kind === KnowiiFileKind::CourseFiles ? dirname($path).'/' : $path;
    }
}
