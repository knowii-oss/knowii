<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * The two settings of the storage (#1909, ADR 0089), read by config/communities.php: a number of gigabytes above 0, also with a
 * decimal point (1 GB is 1024 MB). Without a value there is no limit. Anything else stops the start of the instance, so that a
 * typing mistake never becomes "no limit" or "no room" in silence.
 */
final class StorageLimits
{
    /**
     * The limit in bytes, or null: no limit
     *
     * @throws InvalidArgumentException
     */
    public static function bytes(string $name, string|bool|null $setting): ?int
    {
        // env() gives true and false for these words: they are not a number
        $value = is_bool($setting) ? 'a word' : trim((string) $setting);
        if ($value === '') {
            return null;
        }

        $bytes = preg_match('/^\d{1,9}(\.\d{1,3})?$/', $value) === 1 ? (int) round((float) $value * ByteSizes::GB) : 0;
        if ($bytes === 0) {
            throw new InvalidArgumentException($name.' must be a number of gigabytes above 0, for example 10 or 0.5. Leave it empty for no limit. See SELF_HOSTING.md, section "Storage of a community".');
        }

        return $bytes;
    }
}
