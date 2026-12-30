<?php

namespace App\Support\Rooms;

use App\Enums\KnowiiMediaSource;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A person in a room of the media server. The identity is a cuid: the media server knows no name
 */
final readonly class MediaPerson
{
    /**
     * The longest identity that the media server takes
     */
    public const int IDENTITY_MAX_LENGTH = 256;

    /**
     * The names and the values of the attributes of a person together, in bytes
     */
    public const int ATTRIBUTES_MAX_BYTES = 64000;

    /**
     * How long a person can be on the way in. The media server keeps the name of somebody whose connection broke off there, and after
     * this time nobody is behind it
     */
    public const int COMES_IN_SECONDS = 30;

    /**
     * @param  string  $session  The connection. The next one of the same person has another
     * @param  array<string>  $attributes  The value of each attribute by its name
     * @param  list<MediaTrack>  $tracks
     * @param  bool  $isHidden  A participant that the people do not see, for example a recorder. It is no person of the room
     * @param  list<KnowiiMediaSource>  $sources  What the person may send now
     */
    public function __construct(public string $identity, public string $session, public CarbonImmutable $joinedAt, public array $attributes, public array $tracks, public bool $isHidden = false, public array $sources = []) {}

    /**
     * The accounts of the people who count: never a hidden participant
     *
     * @param  list<self>  $people
     * @return list<string>
     */
    public static function counted(array $people): array
    {
        return array_column(array_filter($people, static fn (self $person): bool => ! $person->isHidden), 'identity');
    }

    public function maySend(KnowiiMediaSource $source): bool
    {
        return in_array($source, $this->sources, true);
    }

    public function track(KnowiiMediaSource $source): ?MediaTrack
    {
        foreach ($this->tracks as $track) {
            if ($track->source === $source) {
                return $track;
            }
        }

        return null;
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function checkIdentity(string $identity): void
    {
        if ($identity === '' || strlen($identity) > self::IDENTITY_MAX_LENGTH || ! mb_check_encoding($identity, 'UTF-8')) {
            throw new InvalidArgumentException('The identity of a person has 1 to '.self::IDENTITY_MAX_LENGTH.' characters.');
        }
    }

    /**
     * @param  array<string, string>  $attributes
     *
     * @throws InvalidArgumentException
     */
    public static function checkAttributes(array $attributes): void
    {
        $bytes = 0;
        foreach ($attributes as $name => $value) {
            $bytes += strlen($name) + strlen($value);
            // The media server keeps the names with this start for itself, and people() does not give them back
            if (str_starts_with((string) $name, 'lk.') || ! mb_check_encoding($name.$value, 'UTF-8')) {
                throw new InvalidArgumentException('The attributes of a person are text, and no name starts with "lk.".');
            }
        }
        if ($attributes === [] || $bytes > self::ATTRIBUTES_MAX_BYTES) {
            throw new InvalidArgumentException('The attributes of a person take 1 to '.self::ATTRIBUTES_MAX_BYTES.' bytes.');
        }
    }
}
