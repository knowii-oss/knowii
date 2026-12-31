<?php

namespace App\Support\Films;

use App\Exceptions\BusinessException;
use App\Support\ByteSizes;
use App\Support\Files\FilePlaces;
use Illuminate\Support\Facades\Storage;

/**
 * Where the films of the replays lie (#1937, ADR 0096), and how much must stay free there: the storage of a community says how much
 * it can have, and this class says what the server can still take.
 *
 * Every writer of a large film asks `assertRoom` before it starts. The health check warns the operator at the same number.
 */
class MediaDisk
{
    /** The place of the films of today. The row of a community names the one of its new films, and the row of a film its own one (FilePlaces) */
    public const string DISK = 'replays';

    /** The folder of the films on that disk, then one for each community. WARNING: the Caddyfile and the guide for nginx name it */
    public const string FILMS = 'films';

    public const int MIN_FREE_BYTES = 15 * ByteSizes::GB;

    public const string NO_ROOM = 'The server has not enough space for this film. Ask the person who runs the instance.';

    /**
     * @param  int  $bytes  What the work needs until its end: two times the size of an upload, or of the film that is made
     * @param  string  $disk  Where the work is: the disk of the films, or the one where the film maker works
     *
     * @throws BusinessException
     */
    final public function assertRoom(int $bytes, string $disk = self::DISK): void
    {
        $free = $this->freeBytes($disk);
        if ($free !== null && $free - $bytes < self::MIN_FREE_BYTES) {
            throw new BusinessException(self::NO_ROOM);
        }
    }

    /**
     * The words for the operator, or null: there is enough space
     */
    final public function problem(): ?string
    {
        $free = $this->freeBytes();

        return $free === null || $free >= self::MIN_FREE_BYTES
            ? null
            : 'the disk of the films has '.ByteSizes::inWords($free).' free, and no new film is made or accepted under '.ByteSizes::limitInWords(self::MIN_FREE_BYTES);
    }

    /**
     * What this disk has left. Null when nobody knows: a storage service has no end
     */
    public function freeBytes(string $disk = self::DISK): ?int
    {
        $folder = $disk === self::DISK ? FilePlaces::pathOnThisServer($disk, '') : Storage::disk($disk)->path('');
        if ($folder === null) {
            return null;
        }
        // The folder is made with the first film: until then, the one above it is on the same disk
        while (! is_dir($folder) && $folder !== dirname($folder)) {
            $folder = dirname($folder);
        }
        $free = disk_free_space($folder);

        return $free === false ? null : (int) $free;
    }
}
