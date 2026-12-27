<?php

namespace App\Support;

use App\Constants;
use Illuminate\Support\Facades\Storage;

/**
 * Builds and stores the smaller versions of an uploaded image (#1207, ADR 0040), next to the original.
 */
final class UploadSizes
{
    /**
     * The widths that an image of this width gets: the wanted widths that are smaller than the image.
     *
     * @return list<int>
     */
    public static function widthsFor(int $imageWidth): array
    {
        return array_values(array_filter(Constants::UPLOAD_IMAGE_SIZES, static fn (int $width): bool => $width < $imageWidth));
    }

    /**
     * Write the versions of the image to the disk.
     *
     * @param  string  $contents  The original file, already processed
     * @return array{widths: list<int>, bytes: int} The widths that exist now (none when the image is small), and what they take together
     */
    public static function store(string $disk, string $path, string $contents, int $imageWidth): array
    {
        $widths = self::widthsFor($imageWidth);
        if ($widths === []) {
            return ['widths' => [], 'bytes' => 0];
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $stored = [];
        $bytes = 0;
        foreach (ImageProcessor::smallerVersions($contents, $widths, $extension) as $width => $version) {
            if (! Storage::disk($disk)->put(UploadFiles::sizePath($path, $width), $version, ['visibility' => 'public'])) {
                continue;
            }
            $stored[] = $width;
            $bytes += strlen($version);
        }

        return ['widths' => $stored, 'bytes' => $bytes];
    }
}
