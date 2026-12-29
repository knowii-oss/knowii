<?php

namespace App\Support\Files;

/**
 * Where the images of the members are stored (#1945): the one place that knows it for a new image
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
}
