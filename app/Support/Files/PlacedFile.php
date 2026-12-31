<?php

namespace App\Support\Files;

use App\Exceptions\StorageUnavailableException;
use Closure;
use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\FilesystemException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A file that is at the place that its row names, for a reader (#1943, ADR 0100). FilePlaces::find makes it
 */
final readonly class PlacedFile
{
    /**
     * Only FilePlaces has the disk of a place, so a reader cannot write there
     */
    public function __construct(private FilesystemAdapter $disk, private string $place, private string $path) {}

    public function size(): int
    {
        return $this->ask(fn (): int => $this->disk->size($this->path));
    }

    /**
     * The whole file in memory: for an image
     */
    public function contents(): ?string
    {
        return $this->ask(fn (): ?string => $this->disk->get($this->path));
    }

    /**
     * Copy the file to a path of this server
     *
     * @return bool False: a place of today does not give the file, and there is no copy
     *
     * @throws RuntimeException When the copy cannot be written
     * @throws StorageUnavailableException When an added place does not give the whole file
     */
    public function copyTo(string $copy): bool
    {
        $size = FilePlaces::isAdded($this->place) ? $this->size() : null;
        $source = $this->stream();
        if ($source === null) {
            return false;
        }
        $target = fopen($copy, 'wb');
        if ($target === false) {
            throw new RuntimeException('Cannot write the export file');
        }
        // For an added place, the sizes say what went wrong, and not the warning of PHP
        $copied = $size === null ? stream_copy_to_stream($source, $target) : @stream_copy_to_stream($source, $target);
        fclose($target);
        fclose($source);
        if ($size !== null && $copied !== $size) {
            // The disk of the copy can be the full one: the place of the file is not to blame then
            if (@file_put_contents($copy, str_repeat('0', 1024 * 1024), FILE_APPEND) !== 1024 * 1024) {
                throw new RuntimeException('Cannot write the export file: the disk of its work folder is full');
            }

            throw FilePlaces::notGiven($this->place, $this->path);
        }

        return true;
    }

    /**
     * The file as an attachment. The caller asked the right
     *
     * @param  array<string, string>  $headers
     */
    public function download(string $name, array $headers): StreamedResponse
    {
        if (! FilePlaces::isAdded($this->place)) {
            return $this->disk->download($this->path, $name, $headers);
        }
        // Opened before the answer: after "200", nobody can say that the disk went away
        $file = $this->stream();
        $answer = $this->ask(fn (): StreamedResponse => $this->disk->download($this->path, $name, $headers));

        $size = (int) $answer->headers->get('Content-Length');

        return $answer->setCallback(function () use ($file, $size): void {
            if ($file !== null) {
                $sent = @fpassthru($file);
                fclose($file);
                if ($sent < $size) {
                    // The browser sees a transfer that broke. The operator reads which place it was
                    FilePlaces::notGiven($this->place, $this->path)->report();
                }
            }
        });
    }

    /**
     * @return resource|null Null at a place of today only
     */
    private function stream()
    {
        return $this->ask(fn () => $this->disk->readStream($this->path));
    }

    /**
     * An added place can go away after the file was found: then the file is not missing, and it is not empty
     *
     * @template T
     *
     * @param  Closure(): T  $question
     * @return T A resource has no type that PHP can write here
     *
     * @throws StorageUnavailableException
     */
    private function ask(Closure $question)
    {
        if (! FilePlaces::isAdded($this->place)) {
            return $question();
        }
        try {
            return $question() ?? throw FilePlaces::notGiven($this->place, $this->path);
        } catch (FilesystemException) {
            throw FilePlaces::notGiven($this->place, $this->path);
        }
    }
}
