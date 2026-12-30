<?php

namespace App\Support\Files;

use App\Exceptions\StorageUnavailableException;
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
        return $this->disk->size($this->path);
    }

    /**
     * The whole file in memory: for an image
     */
    public function contents(): ?string
    {
        return $this->disk->get($this->path);
    }

    /**
     * @return resource|null
     */
    public function stream()
    {
        return $this->disk->readStream($this->path);
    }

    /**
     * Copy the file to a path of this server
     *
     * @throws RuntimeException When the copy cannot be written
     * @throws StorageUnavailableException When an added place does not give the whole file
     */
    public function copyTo(string $copy): void
    {
        $isAdded = FilePlaces::isAdded($this->place);
        try {
            [$size, $source] = [$isAdded ? $this->size() : null, $this->stream()];
        } catch (FilesystemException $e) {
            throw $isAdded ? StorageUnavailableException::toOpen($this->place, $e->getMessage()) : $e;
        }
        $target = fopen($copy, 'wb');
        if ($target === false) {
            throw new RuntimeException('Cannot write the export file');
        }
        $copied = $source === null ? 0 : stream_copy_to_stream($source, $target);
        fclose($target);
        if ($isAdded && $copied !== $size) {
            throw StorageUnavailableException::toOpen($this->place, "The place \"{$this->place}\" did not give the whole file {$this->path}. Look at its disk with dmesg.");
        }
    }

    /**
     * The file as an attachment. The caller asked the right
     *
     * @param  array<string, string>  $headers
     */
    public function download(string $name, array $headers): StreamedResponse
    {
        return $this->disk->download($this->path, $name, $headers);
    }
}
