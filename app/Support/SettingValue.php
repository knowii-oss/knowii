<?php

namespace App\Support;

/**
 * The reading of the raw value of an instance setting (a value of `env()`), for the configuration files
 */
final class SettingValue
{
    /**
     * A setting that is on unless it says otherwise: `false`, `0`, `off` and `no` (any case, spaces around) turn it off; no
     * value, an empty value and any other value keep it on
     */
    public static function onUnlessOff(string|bool|int|null $value): bool
    {
        if ($value === null) {
            return true;
        }
        if (is_bool($value)) {
            return $value;
        }

        return ! in_array(strtolower(trim((string) $value)), ['false', '0', 'off', 'no'], true);
    }
}
