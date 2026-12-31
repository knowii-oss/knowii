<?php

namespace App\Support\Rooms;

use App\Support\ByteSizes;
use App\Support\Films\MediaDisk;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * The settings of the recorder (#1938, ADR 0094), read by config/recorder.php: its address and its secret, both or none, and only
 * on an instance with live rooms. A wrong one stops the start with a text that names the setting, and never its value.
 */
final class RecorderSettings
{
    /**
     * The shortest secret that the programs accept too (media/internal/web/web.go)
     */
    public const int SECRET_MIN_LENGTH = 32;

    /**
     * How much must stay free on the disk of the server while a recording runs, when the setting is empty
     */
    private const int MIN_FREE_GB = 5;

    /**
     * Below MediaDisk::MIN_FREE_BYTES, where no new film is made and the health check warns: a recording that runs uses what is between
     * the two, because nobody says a session again
     */
    private const int MOST_MIN_FREE_GB = MediaDisk::MIN_FREE_BYTES / ByteSizes::GB - 1;

    public const string HELP = ' See SELF_HOSTING.md, section "Recordings of live rooms".';

    /**
     * @param  array{RECORDER_URL: string|bool|null, MEDIA_SECRET: string|bool|null, MEDIA_MIN_FREE_GB: string|bool|null, ROOMS_URL: string|bool|null}  $settings
     * @return array{url: string|null, secret: string|null, min_free_gb: int}
     *
     * @throws InvalidArgumentException
     */
    public static function read(#[SensitiveParameter] array $settings): array
    {
        // env() gives true and false for these words: they are wrong values, not empty ones
        $values = array_map(static fn (string|bool|null $value): string => is_bool($value) ? 'a word' : trim((string) $value), $settings);
        $free = $values['MEDIA_MIN_FREE_GB'] === '' ? (string) self::MIN_FREE_GB : $values['MEDIA_MIN_FREE_GB'];
        if (preg_match('/^[1-9]\d?$/D', $free) !== 1 || (int) $free > self::MOST_MIN_FREE_GB) {
            throw new InvalidArgumentException('MEDIA_MIN_FREE_GB must be a whole number from 1 to '.self::MOST_MIN_FREE_GB.', or empty: '.self::MIN_FREE_GB.'.'.self::HELP);
        }
        if ($values['RECORDER_URL'] === '' && $values['MEDIA_SECRET'] === '') {
            return ['url' => null, 'secret' => null, 'min_free_gb' => (int) $free];
        }
        foreach (['RECORDER_URL', 'MEDIA_SECRET'] as $name) {
            if ($values[$name] === '') {
                throw new InvalidArgumentException("Recordings need RECORDER_URL and MEDIA_SECRET, and {$name} is empty. Set both, or none.".self::HELP);
            }
        }
        if ($values['ROOMS_URL'] === '') {
            throw new InvalidArgumentException('Recordings need the live rooms, and ROOMS_URL is empty. Set the live rooms first, or empty RECORDER_URL and MEDIA_SECRET.'.self::HELP);
        }

        return [
            'url' => self::address('RECORDER_URL', $values['RECORDER_URL'], 'the recorder', 'http://recorder:8090'),
            'secret' => self::secret('MEDIA_SECRET', $values['MEDIA_SECRET']),
            'min_free_gb' => (int) $free,
        ];
    }

    /**
     * The address of a program in the network of the media services, without its last "/"
     *
     * @throws InvalidArgumentException
     */
    public static function address(string $name, string $value, string $program, string $example): string
    {
        $url = str_ends_with($value, '/') ? substr($value, 0, -1) : $value;
        if (preg_match('~^https?://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::[1-9]\d{0,4})?$~Di', $url) !== 1) {
            throw new InvalidArgumentException("{$name} must be the address at which the application reaches {$program}: http:// or https:// and a host name, without a path, for example {$example}.".self::HELP);
        }

        return $url;
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function secret(string $name, #[SensitiveParameter] string $value): string
    {
        if (preg_match('/^[A-Za-z0-9_-]{'.self::SECRET_MIN_LENGTH.',256}$/D', $value) !== 1) {
            throw new InvalidArgumentException("{$name} must have ".self::SECRET_MIN_LENGTH.' characters at least: letters, digits, "-" and "_". Make one with: openssl rand -hex 32.'.self::HELP);
        }

        return $value;
    }

    /**
     * Whether the operator set the recorder
     */
    public static function areSet(): bool
    {
        return config('recorder.url') !== null;
    }

    /**
     * A recording ends when less than this is free on the disk of the server (MEDIA_MIN_FREE_GB)
     */
    public static function minFreeBytes(): int
    {
        return config()->integer('recorder.min_free_gb') * ByteSizes::GB;
    }
}
