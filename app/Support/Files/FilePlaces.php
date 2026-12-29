<?php

namespace App\Support\Files;

/**
 * Where the images of the members are stored (#1945). The row of an image names its disk: every reader and every delete asks
 * the row, so a change of the setting is for new images only.
 */
final class FilePlaces
{
    /**
     * The disk of a new image: an upload, an avatar, the cover and the icon of a resource, an image of a captured article
     */
    public static function diskOfNewImages(): string
    {
        $disk = config('filesystems.uploads_disk');

        return is_string($disk) && $disk !== '' ? $disk : 'public';
    }

    /**
     * The disks that can hold the images of a row that goes: the ones that the row names, and the one of new images, because an
     * image is written before its row names it
     *
     * @return list<string>
     */
    public static function disksOf(?string ...$named): array
    {
        $disks = array_filter([...array_values($named), self::diskOfNewImages()], static fn (?string $disk): bool => $disk !== null);

        return array_values(array_unique($disks));
    }
}
