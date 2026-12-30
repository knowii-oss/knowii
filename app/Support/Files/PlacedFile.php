<?php

namespace App\Support\Files;

use Illuminate\Filesystem\FilesystemAdapter;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A file that is at the place that its row names, for a reader (#1943, ADR 0100). FilePlaces::find makes it
 */
final readonly class PlacedFile
{
    /**
     * Only FilePlaces has the disk of a place, so a reader cannot write there
     */
    public function __construct(private FilesystemAdapter $disk, private string $path) {}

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
     * The file as an attachment. The caller asked the right
     *
     * @param  array<string, string>  $headers
     */
    public function download(string $name, array $headers): StreamedResponse
    {
        return $this->disk->download($this->path, $name, $headers);
    }
}
