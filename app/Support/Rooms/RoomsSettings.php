<?php

namespace App\Support\Rooms;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * The four settings of the media server (#1930, ADR 0092), read by config/rooms.php. Without any of them the instance has no
 * live rooms. With one of them it needs all four. Anything else stops the start with a text that names the setting, and never its
 * value: one of them is a secret.
 */
final class RoomsSettings
{
    /**
     * The shortest secret that is accepted: it signs every place in a room
     */
    public const int SECRET_MIN_LENGTH = 32;

    private const string HELP = ' See SELF_HOSTING.md, section "Live rooms".';

    private const string HOST_AND_PORT = '[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::[1-9]\d{0,4})?';

    /**
     * @param  array{ROOMS_URL: string|bool|null, ROOMS_API_URL: string|bool|null, ROOMS_API_KEY: string|bool|null, ROOMS_API_SECRET: string|bool|null}  $settings
     * @return array{url: string|null, api_url: string|null, api_key: string|null, api_secret: string|null}
     *
     * @throws InvalidArgumentException
     */
    public static function read(#[SensitiveParameter] array $settings): array
    {
        // env() gives true and false for these words: they are wrong values, not empty ones
        $values = array_map(static fn (string|bool|null $value): string => is_bool($value) ? 'a word' : trim((string) $value), $settings);
        $empty = array_keys($values, '', true);
        if (count($empty) === count($values)) {
            return ['url' => null, 'api_url' => null, 'api_key' => null, 'api_secret' => null];
        }
        if ($empty !== []) {
            throw new InvalidArgumentException('Live rooms need ROOMS_URL, ROOMS_API_URL, ROOMS_API_KEY and ROOMS_API_SECRET, and '.implode(' and ', $empty).(count($empty) === 1 ? ' is' : ' are').' empty. Set the four of them, or none.'.self::HELP);
        }

        $url = self::address($values['ROOMS_URL']);
        if (preg_match('~^(?:wss://'.self::HOST_AND_PORT.'|ws://(?:localhost|127\.0\.0\.1)(?::[1-9]\d{0,4})?)$~Di', $url) !== 1) {
            throw new InvalidArgumentException('ROOMS_URL must be the public address of the media server: wss:// and a host name, without a path, for example wss://rooms.example.com.'.self::HELP);
        }
        $apiUrl = self::address($values['ROOMS_API_URL']);
        if (preg_match('~^https?://'.self::HOST_AND_PORT.'$~Di', $apiUrl) !== 1) {
            throw new InvalidArgumentException('ROOMS_API_URL must be the address at which the application reaches the media server: http:// or https:// and a host name, without a path, for example http://livekit:7880.'.self::HELP);
        }
        if (preg_match('/^[A-Za-z0-9_-]{3,64}$/D', $values['ROOMS_API_KEY']) !== 1) {
            throw new InvalidArgumentException('ROOMS_API_KEY must have 3 to 64 characters: letters, digits, "-" and "_".'.self::HELP);
        }
        if (preg_match('/^[A-Za-z0-9_-]{'.self::SECRET_MIN_LENGTH.',256}$/D', $values['ROOMS_API_SECRET']) !== 1) {
            throw new InvalidArgumentException('ROOMS_API_SECRET must have '.self::SECRET_MIN_LENGTH.' characters at least: letters, digits, "-" and "_". Make one with: openssl rand -hex 32.'.self::HELP);
        }

        return ['url' => $url, 'api_url' => $apiUrl, 'api_key' => $values['ROOMS_API_KEY'], 'api_secret' => $values['ROOMS_API_SECRET']];
    }

    /**
     * Whether the operator set the media server. Only the class that answers which features exist asks it (ADR 0087)
     */
    public static function areSet(): bool
    {
        return config('rooms.url') !== null;
    }

    /**
     * The public address of the media server for a request, in place of a connection that stays open
     */
    public static function publicHttpUrl(): string
    {
        return (string) preg_replace('~^ws~i', 'http', config()->string('rooms.url'));
    }

    private static function address(string $value): string
    {
        return str_ends_with($value, '/') ? substr($value, 0, -1) : $value;
    }
}
