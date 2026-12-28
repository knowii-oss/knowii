<?php

namespace App\Support\Rooms;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * The four settings of the media server (#1930, ADR 0092), read by config/rooms.php. Without any of them the instance has no
 * live rooms. With one of them it needs all four. Anything else stops the start with a text that names the setting, and never its
 * value: one of them is a secret. And the limits of a session (#1931), which have a default.
 */
final class RoomsSettings
{
    /**
     * The shortest secret that is accepted: it signs every place in a room
     */
    public const int SECRET_MIN_LENGTH = 32;

    /**
     * No room holds more, whatever the setting says
     */
    public const int MOST_PEOPLE = 100;

    /**
     * The size of every room on the media server: ten more than our door ever lets in. The media server never changes the size of a
     * room, and the size of an event changes with its answers, so our door alone counts the people (RoomSize). The ten are for
     * participants that nobody sees and our door does not count, for example a recorder: they always find a place
     */
    public const int MEDIA_ROOM_PLACES = self::MOST_PEOPLE + 10;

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
     * The limits of a session (#1931) and of the booking (#1932): the default for an empty setting. A slot is at least the two
     * margins and ten minutes, so the longest session is not under half an hour
     *
     * @param  array{ROOMS_MAX_PEOPLE: string|bool|null, ROOMS_MAX_CAMERAS: string|bool|null, ROOMS_MAX_MINUTES: string|bool|null, ROOMS_MAX_SESSIONS: string|bool|null, ROOMS_MAX_BOOKED: string|bool|null}  $settings
     * @return array{max_people: int, max_cameras: int, max_minutes: int, max_sessions: int, max_booked: int}
     *
     * @throws InvalidArgumentException
     */
    public static function limits(array $settings): array
    {
        return [
            'max_people' => self::number('ROOMS_MAX_PEOPLE', $settings['ROOMS_MAX_PEOPLE'], 12, 2, self::MOST_PEOPLE),
            // More cameras than people is no mistake: there is no limit then
            'max_cameras' => self::number('ROOMS_MAX_CAMERAS', $settings['ROOMS_MAX_CAMERAS'], 12, 1, self::MOST_PEOPLE),
            'max_minutes' => self::number('ROOMS_MAX_MINUTES', $settings['ROOMS_MAX_MINUTES'], 240, 30, 1440),
            'max_sessions' => self::number('ROOMS_MAX_SESSIONS', $settings['ROOMS_MAX_SESSIONS'], 1, 1, 20),
            'max_booked' => self::number('ROOMS_MAX_BOOKED', $settings['ROOMS_MAX_BOOKED'], 30, 1, 1000),
        ];
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function number(string $name, string|bool|null $value, int $default, int $least, int $most): int
    {
        $text = is_bool($value) ? 'a word' : trim((string) $value);
        if ($text === '') {
            return $default;
        }
        $number = preg_match('/^\d{1,5}$/D', $text) === 1 ? (int) $text : 0;
        if ($number < $least || $number > $most) {
            throw new InvalidArgumentException("{$name} must be a whole number from {$least} to {$most}, or empty: {$default}.".self::HELP);
        }

        return $number;
    }

    /**
     * Whether the operator set the media server. Only the class that answers which features exist asks it (ADR 0087)
     */
    public static function areSet(): bool
    {
        return config('rooms.url') !== null;
    }

    /**
     * How many people a room holds (ROOMS_MAX_PEOPLE)
     */
    public static function maxPeople(): int
    {
        return config()->integer('rooms.max_people');
    }

    /**
     * How many cameras are on in one session at most (ROOMS_MAX_CAMERAS)
     */
    public static function maxCameras(): int
    {
        return config()->integer('rooms.max_cameras');
    }

    /**
     * How long a session lasts at most, and a slot (ROOMS_MAX_MINUTES)
     */
    public static function maxMinutes(): int
    {
        return config()->integer('rooms.max_minutes');
    }

    /**
     * How long an event in a live room lasts at most: its slot has a margin before and after it
     */
    public static function longestEventMinutes(): int
    {
        return self::maxMinutes() - 2 * RoomSlot::MARGIN_MINUTES;
    }

    /**
     * How many slots can overlap on the whole instance (ROOMS_MAX_SESSIONS)
     */
    public static function maxSessions(): int
    {
        return config()->integer('rooms.max_sessions');
    }

    /**
     * How many events with a slot one community has ahead at most (ROOMS_MAX_BOOKED)
     */
    public static function maxBooked(): int
    {
        return config()->integer('rooms.max_booked');
    }

    /**
     * The address that a browser opens
     */
    public static function publicUrl(): string
    {
        return config()->string('rooms.url');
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
