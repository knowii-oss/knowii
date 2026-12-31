<?php

namespace App\Support;

use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\Storage;

/**
 * The space that an export needs on the disk where it works, before it starts: what it copies (an image, a course file, an avatar) is
 * there two times until its end, as a copy and in the archive. A film is there once: it goes into the archive from its own place.
 */
class ExportRoom
{
    /** What stays free after an export, for its texts and for the rest of the server. An export with films leaves what a new film asks for */
    public const int STAYS_FREE_BYTES = ByteSizes::GB;

    public const string NO_ROOM = 'The server has not enough space for this export: it needs %s, and %s must stay free. Make room first.';

    /**
     * @throws BusinessException
     */
    final public function assertRoom(int $copied, int $films = 0, int $staysFree = self::STAYS_FREE_BYTES): void
    {
        $needs = 2 * $copied + $films;
        $free = $this->freeBytes();
        if ($free !== null && $free - $needs < $staysFree) {
            throw new BusinessException(sprintf(self::NO_ROOM, ByteSizes::inWords($needs), ByteSizes::limitInWords($staysFree)));
        }
    }

    /**
     * Null when the disk does not say it
     */
    public function freeBytes(): ?int
    {
        $free = disk_free_space(Storage::disk(ExportFolder::DISK)->path(''));

        return $free === false ? null : (int) $free;
    }
}
