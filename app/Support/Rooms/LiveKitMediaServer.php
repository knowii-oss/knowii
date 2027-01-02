<?php

namespace App\Support\Rooms;

use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiMediaServerRefusal;
use App\Enums\KnowiiMediaSource;
use App\Exceptions\MediaServerException;
use App\Exceptions\MediaServerRefusedException;
use App\Exceptions\MediaServerRejectedException;
use App\Exceptions\MediaServerUnavailableException;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use SensitiveParameter;
use stdClass;

/**
 * The client of LiveKit (#1930, ADR 0092): its room service, over HTTP and JSON. Each call has a token of its own, with the one
 * right that it needs, for one room.
 *
 * Only the fields that this class names leave it, and nothing of a request or of an answer goes to a log or into an exception.
 */
final readonly class LiveKitMediaServer implements MediaServer
{
    public const int CONNECT_TIMEOUT_SECONDS = 2;

    /**
     * A healthy media server answers in some milliseconds. A person and the worker of the live updates wait this long at most for a
     * call
     */
    public const int TIMEOUT_SECONDS = 2;

    /**
     * How long the token of a call of our server holds
     */
    private const int CALL_SECONDS = 30;

    /**
     * How long the place holds that our server takes to end the one of a person
     */
    private const int REMOVAL_SECONDS = 10;

    /**
     * How long each try of a removal waits: together as long as two normal calls
     */
    private const array REMOVAL_TRIES_SECONDS = [0.5, 0.5, 0.5, 0.5, 2];

    /**
     * After so long, the next try of a removal is the last one: the calls between two tries wait too when the media server is slow
     */
    private const int REMOVAL_LAST_TRY_SECONDS = 2;

    /**
     * The attribute of a person that says since when their hand is up. WARNING: aligned with HAND_ATTRIBUTE in livekit-connection.ts
     */
    private const string HAND = 'hand';

    public function __construct(
        private Factory $http,
        private string $apiUrl,
        private string $apiKey,
        #[SensitiveParameter] private string $apiSecret,
    ) {}

    public function makeRoom(string $room, int $maxPeople): void
    {
        MediaRoom::checkName($room);
        MediaRoom::checkSize($maxPeople);

        $this->ask('CreateRoom', ['name' => $room, 'max_participants' => $maxPeople], ['roomCreate' => true]);
    }

    public function endRoom(string $room): void
    {
        MediaRoom::checkName($room);

        $this->ask('DeleteRoom', ['room' => $room], ['roomCreate' => true]);
    }

    public function rooms(): array
    {
        $rooms = [];
        foreach ($this->answeredRows($this->ask('ListRooms', [], ['roomList' => true]) ?? new stdClass, 'rooms') as $row) {
            $rooms[] = new MediaRoom(self::text($row, 'name'), self::time($row, 'creation_time'), self::text($row, 'metadata'));
        }

        return $rooms;
    }

    public function people(string $room): array
    {
        MediaRoom::checkName($room);

        $people = [];
        foreach ($this->answeredRows($this->askAbout($room, 'ListParticipants', []), 'participants') as $row) {
            $state = self::text($row, 'state');
            $joinedAt = is_numeric($row->joined_at_ms ?? null) && (int) $row->joined_at_ms > 0 ? CarbonImmutable::createFromTimestampMsUTC((int) $row->joined_at_ms) : self::time($row, 'joined_at');
            // Somebody whose connection ended is not there any more, or it broke off on the way in
            if ($state === 'DISCONNECTED' || ($state === 'JOINING' && $joinedAt->lt(now()->subSeconds(MediaPerson::COMES_IN_SECONDS)))) {
                continue;
            }
            $tracks = [];
            foreach ($this->rows($row, 'tracks') as $track) {
                $source = KnowiiMediaSource::tryFrom(strtolower(self::text($track, 'source')));
                if ($source !== null) {
                    $tracks[] = new MediaTrack(self::text($track, 'sid'), $source, ($track->muted ?? false) === true);
                }
            }
            $permission = $row->permission ?? null;
            $people[] = new MediaPerson(
                self::text($row, 'identity'),
                self::text($row, 'sid'),
                $joinedAt,
                $tracks,
                $permission instanceof stdClass && ($permission->hidden ?? false) === true,
                self::sourcesOf($permission instanceof stdClass ? $permission : new stdClass),
                self::text($row, 'metadata'),
                self::handIn($row),
            );
        }

        return $people;
    }

    public function removePerson(string $room, string $identity): void
    {
        MediaRoom::checkName($room);
        MediaPerson::checkIdentity($identity);

        // The media server answers about a name with an open connection. Our server holds one for a moment, and asks again. A browser that
        // comes back at the same moment closes ours, or is gone for a moment: so there are some short tries
        $connection = null;
        $tries = self::REMOVAL_TRIES_SECONDS;
        $longest = array_pop($tries);
        $lastFrom = now()->addSeconds(self::REMOVAL_LAST_TRY_SECONDS);
        do {
            $seconds = now()->lt($lastFrom) ? array_shift($tries) : null;
            try {
                $this->remove($room, $identity, $seconds ?? $longest);

                return;
            } catch (MediaServerUnavailableException $exception) {
                throw_if($seconds === null, $exception);
            } finally {
                $connection?->toPsrResponse()->getBody()->close();
            }
            $connection = $this->comeInAs($room, $identity);
        } while (true);
    }

    public function mute(string $room, string $identity, KnowiiMediaSource $source): bool
    {
        MediaPerson::checkIdentity($identity);

        // The media server waits 3 seconds for a person who is not there, so the list comes first
        $person = array_find($this->people($room), static fn (MediaPerson $person): bool => $person->identity === $identity);
        $track = $person?->track($source);
        if ($track === null) {
            return false;
        }

        $answer = $this->askAbout($room, 'MutePublishedTrack', ['identity' => $identity, 'track_sid' => $track->id, 'muted' => true]);

        return ($answer->track ?? null) instanceof stdClass;
    }

    public function allow(MediaPlace $place): bool
    {
        // The media server replaces the whole permission: a field that is not here is a "no"
        return $this->askAbout($place->room, 'UpdateParticipant', ['identity' => $place->identity, 'permission' => (object) [
            'can_subscribe' => true,
            // An empty list of sources means every source for the media server
            'can_publish' => $place->sources !== [],
            'can_publish_sources' => array_map(static fn (KnowiiMediaSource $source): string => strtoupper($source->value), $place->sources),
            'can_publish_data' => false,
            'can_update_metadata' => false,
        ]]) !== null;
    }

    public function showHand(string $room, string $identity, ?int $raisedAt): bool
    {
        MediaRoom::checkName($room);
        MediaPerson::checkIdentity($identity);

        // An empty text takes the attribute away. What is not here stays: the permission and the name of the place
        return $this->askAbout($room, 'UpdateParticipant', ['identity' => $identity, 'attributes' => (object) [self::HAND => (string) $raisedAt]]) !== null;
    }

    public function markRoom(string $room, string $mark): bool
    {
        MediaRoom::checkName($room);

        return $this->askAbout($room, 'UpdateRoomMetadata', ['metadata' => $mark]) !== null;
    }

    public function signPlace(MediaPlace $place): string
    {
        return $this->sign([
            'roomJoin' => true,
            'room' => $place->room,
            // An empty list of sources means every source for the media server
            'canPublish' => $place->sources !== [],
            'canPublishSources' => array_map(static fn (KnowiiMediaSource $source): string => $source->value, $place->sources),
            'canSubscribe' => true,
            'canPublishData' => false,
            'canUpdateOwnMetadata' => false,
        ], MediaPlace::SECONDS, $place->identity, $place->id, $place->hand);
    }

    public function signRecorder(string $room, string $identity): string
    {
        MediaRoom::checkName($room);
        MediaPerson::checkIdentity($identity);

        return $this->sign([
            'roomJoin' => true,
            'room' => $room,
            'hidden' => true,
            'recorder' => true,
            'canPublish' => false,
            'canSubscribe' => true,
            'canPublishData' => false,
            // After an outage it writes a word on its own place, and what comes back says that it has every answer again
            'canUpdateOwnMetadata' => true,
        ], MediaPlace::SECONDS, $identity);
    }

    public function clock(): CarbonImmutable
    {
        $answer = $this->send(static fn (PendingRequest $request): Response => $request->get('/'));
        $date = DateTimeImmutable::createFromFormat(DateTimeInterface::RFC7231, $answer->header('Date'), new DateTimeZone('UTC'));
        if (! $answer->ok() || $date === false) {
            throw new MediaServerUnavailableException('the address answered with the status '.$answer->status().' and no time of the media server');
        }

        return CarbonImmutable::instance($date);
    }

    private function remove(string $room, string $identity, int|float $seconds): void
    {
        // The media server compares in whole seconds: from the next one on, so that a place of this second is refused too
        $this->askAbout($room, 'RemoveParticipant', ['identity' => $identity, 'revoke_token_ts' => now()->getTimestamp() + 1], $seconds);
    }

    /**
     * Open the room under the name of a person, who goes out by it: nobody sees this connection, and it can neither send nor hear
     *
     * @return Response|null The open connection. Null: the media server does not let it in, or the name is not in the room
     *
     * @throws MediaServerException
     */
    private function comeInAs(string $room, string $identity): ?Response
    {
        $rows = $this->answeredRows($this->askAbout($room, 'ListParticipants', []), 'participants');
        if (! array_any($rows, static fn (stdClass $row): bool => self::text($row, 'identity') === $identity)) {
            return null;
        }
        $place = $this->sign([
            'roomJoin' => true,
            'room' => $room,
            'hidden' => true,
            'canPublish' => false,
            'canSubscribe' => false,
            'canPublishData' => false,
            'canUpdateOwnMetadata' => false,
        ], self::REMOVAL_SECONDS, $identity);
        $answer = $this->send(static fn (PendingRequest $request): Response => $request
            ->withToken($place)
            ->withHeaders([
                'Connection' => 'Upgrade',
                'Upgrade' => 'websocket',
                'Sec-WebSocket-Version' => '13',
                'Sec-WebSocket-Key' => base64_encode(random_bytes(16)),
            ])
            // The answer of an open connection has no end
            ->withOptions(['stream' => true])
            ->get('/rtc', ['protocol' => 15]));

        return $answer->status() === 101 ? $answer : null;
    }

    /**
     * @param  array<string, string|int|bool|stdClass>  $body
     */
    private function askAbout(string $room, string $method, array $body, int|float $seconds = self::TIMEOUT_SECONDS): ?stdClass
    {
        return $this->ask($method, ['room' => $room, ...$body], ['roomAdmin' => true, 'room' => $room], $seconds);
    }

    /**
     * @param  array<string, string|int|bool|stdClass>  $body
     * @param  array<string, string|bool>  $right
     * @return stdClass|null The answer, or null when the room or the person does not exist
     */
    private function ask(string $method, array $body, array $right, int|float $seconds = self::TIMEOUT_SECONDS): ?stdClass
    {
        $token = $this->sign($right, self::CALL_SECONDS);
        $answer = $this->send(static fn (PendingRequest $request): Response => $request
            ->withToken($token)
            // An object, also when it is empty or has numbers as names
            ->withBody(json_encode((object) $body, JSON_THROW_ON_ERROR), 'application/json')
            ->post('/twirp/livekit.RoomService/'.$method), $seconds);

        if ($answer->unauthorized()) {
            throw new MediaServerRefusedException(self::refusal($answer->body()));
        }
        $content = $answer->object();
        if ($answer->notFound() && $content instanceof stdClass && ($content->code ?? null) === 'not_found') {
            return null;
        }
        // Only an answer of the room service itself: a proxy in front can answer 400 too
        if ($answer->badRequest() && $content instanceof stdClass && is_string($content->code ?? null)) {
            throw new MediaServerRejectedException;
        }
        if (! $answer->ok() || ! $content instanceof stdClass) {
            throw new MediaServerUnavailableException('it answered with the status '.$answer->status());
        }

        return $content;
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call, int|float $seconds = self::TIMEOUT_SECONDS): Response
    {
        try {
            return $call($this->http->baseUrl($this->apiUrl)
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout($seconds)
                ->withoutRedirecting()
                ->acceptJson());
        } catch (HttpClientException) {
            // No connection, or an answer that breaks off. Without the first exception: it holds the request or the text of the answer
            throw new MediaServerUnavailableException('no connection to ROOMS_API_URL');
        }
    }

    /**
     * @param  array<string, string|bool|list<string>>  $rights
     */
    private function sign(array $rights, int $seconds, ?string $identity = null, string $metadata = '', ?int $hand = null): string
    {
        $now = now()->getTimestamp();

        return JWT::encode([
            'iss' => $this->apiKey,
            ...($identity === null ? [] : ['sub' => $identity]),
            ...($metadata === '' ? [] : ['metadata' => $metadata]),
            ...($hand === null ? [] : ['attributes' => [self::HAND => (string) $hand]]),
            'nbf' => $now,
            'exp' => $now + $seconds,
            'video' => $rights,
        ], $this->apiSecret, 'HS256');
    }

    private static function refusal(string $text): KnowiiMediaServerRefusal
    {
        return match (true) {
            str_contains($text, 'invalid API key') => KnowiiMediaServerRefusal::Key,
            str_contains($text, 'signature is invalid') => KnowiiMediaServerRefusal::Secret,
            str_contains($text, 'token is expired'), str_contains($text, 'token is not valid yet') => KnowiiMediaServerRefusal::Clock,
            default => KnowiiMediaServerRefusal::Other,
        };
    }

    /**
     * The rows of an answer. The media server always sends its list, also an empty one: without it, somebody else answered
     *
     * @param  stdClass|null  $answer  Null: what was asked about does not exist, so it has no rows
     * @return list<stdClass>
     */
    private function answeredRows(?stdClass $answer, string $name): array
    {
        if ($answer !== null && ! is_array($answer->{$name} ?? null)) {
            throw new MediaServerUnavailableException('its answer has no list of the '.$name);
        }

        return $this->rows($answer, $name);
    }

    /**
     * @return list<stdClass>
     */
    private function rows(?stdClass $answer, string $name): array
    {
        $rows = $answer->{$name} ?? null;

        return is_array($rows) ? array_values(array_filter($rows, static fn ($row): bool => $row instanceof stdClass)) : [];
    }

    /**
     * What the person may send now
     *
     * @return list<KnowiiMediaSource>
     */
    private static function sourcesOf(stdClass $permission): array
    {
        if (($permission->can_publish ?? false) !== true) {
            return [];
        }
        $names = is_array($permission->can_publish_sources ?? null) ? array_filter($permission->can_publish_sources, is_string(...)) : [];

        // Without a list, the person may send everything
        return $names === []
            ? KnowiiMediaSource::cases()
            : array_values(array_filter(KnowiiMediaSource::cases(), static fn (KnowiiMediaSource $source): bool => in_array(strtoupper($source->value), $names, true)));
    }

    private static function handIn(stdClass $row): ?int
    {
        $attributes = $row->attributes ?? null;
        $hand = $attributes instanceof stdClass ? self::text($attributes, self::HAND) : '';

        return ctype_digit($hand) ? (int) $hand : null;
    }

    private static function text(stdClass $row, string $name): string
    {
        $value = $row->{$name} ?? null;

        return is_string($value) ? $value : '';
    }

    private static function time(stdClass $row, string $name): CarbonImmutable
    {
        $value = $row->{$name} ?? null;

        return CarbonImmutable::createFromTimestampUTC(is_numeric($value) ? (int) $value : 0);
    }
}
