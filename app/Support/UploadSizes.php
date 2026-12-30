<?php

namespace App\Support;

use App\Constants;
use App\Support\Files\NewFile;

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
     * Write the versions of the image beside it.
     *
     * @param  NewFile  $image  The original: a new one, or the one of a row (FilePlaces::beside)
     * @param  string  $contents  The original file, already processed
     * @return array{widths: list<int>, bytes: int} The widths that exist now (none when the image is small), and what they take together
     */
    public static function store(NewFile $image, string $contents, int $imageWidth): array
    {
        $widths = self::widthsFor($imageWidth);
        if ($widths === []) {
            return ['widths' => [], 'bytes' => 0];
        }

        $extension = strtolower(pathinfo($image->path, PATHINFO_EXTENSION));
        $stored = [];
        $bytes = 0;
        foreach (ImageProcessor::smallerVersions($contents, $widths, $extension) as $width => $version) {
            if (! $image->also(UploadFiles::sizePath($image->path, $width))->write($version)) {
                continue;
            }
            $stored[] = $width;
            $bytes += strlen($version);
        }

        return ['widths' => $stored, 'bytes' => $bytes];
    }
}
