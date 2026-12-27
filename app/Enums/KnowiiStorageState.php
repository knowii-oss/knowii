<?php

namespace App\Enums;

use App\Constants;

/**
 * Where a storage with a limit stands (#1909). Without a limit there is no state
 *
 * WARNING: aligned with STORAGE_STATES (community-storage.schema.ts)
 */
enum KnowiiStorageState: string
{
    case Room = 'room';

    case NearlyFull = 'nearly_full';

    /** An image of the largest size that a person can send finds no room */
    case Full = 'full';

    public static function of(int $used, int $limit): self
    {
        // Never more than a tenth of a small limit: an empty storage has room
        $needed = min(Constants::MAX_UPLOAD_SIZE_KILOBYTES * 1024, intdiv($limit, 10));

        return match (true) {
            $limit - $used < $needed => self::Full,
            $used * 100 >= $limit * Constants::STORAGE_NEARLY_FULL_PERCENT => self::NearlyFull,
            default => self::Room,
        };
    }
}
