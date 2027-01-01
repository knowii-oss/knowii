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
     * How long a person can be on the way in. The media server keeps the name of somebody whose connection broke off there, and after
     * this time nobody is behind it
     */
    public const int COMES_IN_SECONDS = 30;

    /**
     * @param  string  $session  The connection. The next one of the same person has another
     * @param  list<MediaTrack>  $tracks
     * @param  bool  $isHidden  A participant that the people do not see, for example a recorder. It is no person of the room
     * @param  list<KnowiiMediaSource>  $sources  What the person may send now
     * @param  string  $place  The name of the place that they came in with (MediaPlace). "": it had none
     * @param  int|null  $hand  Since when their hand is up, as everybody in the room sees it (#1935), in milliseconds since 1970. Null: it is down
     * @param  string  $room  The room in which they are. Only SessionRooms says it, because a session can have several (ADR 0106)
     */
    public function __construct(public string $identity, public string $session, public CarbonImmutable $joinedAt, public array $tracks, public bool $isHidden = false, public array $sources = [], public string $place = '', public ?int $hand = null, public string $room = '') {}

    public function in(string $room): self
    {
        return new self($this->identity, $this->session, $this->joinedAt, $this->tracks, $this->isHidden, $this->sources, $this->place, $this->hand, $room);
    }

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
}
