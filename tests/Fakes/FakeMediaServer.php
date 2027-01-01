<?php

namespace Tests\Fakes;

use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiMediaSource;
use App\Exceptions\MediaServerException;
use App\Exceptions\MediaServerRejectedException;
use App\Exceptions\MediaServerUnavailableException;
use App\Support\Rooms\LiveKitMediaServer;
use App\Support\Rooms\MediaPerson;
use App\Support\Rooms\MediaPlace;
use App\Support\Rooms\MediaRoom;
use App\Support\Rooms\MediaTrack;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\Factory;
use stdClass;

/**
 * The media server in memory (#1930, ADR 0092), for the tests. It follows the clock of the test, and it refuses what the real one
 * refuses: MediaServerContractTest runs the same cases against both, so change a rule here only with a case there.
 */
final class FakeMediaServer implements MediaServer
{
    private const string SECRET = 'the-secret-of-the-media-server-in-the-tests';

    /**
     * The clock of another server can differ: the real one accepts this much
     */
    private const int LEEWAY_SECONDS = 60;

    /**
     * @var array<string, array{room: MediaRoom, max: int, people: array<string, MediaPerson>}>
     */
    private array $rooms = [];

    /**
     * For each room and person, the first second whose places are good. It stays when the room ends
     *
     * @var array<string, array<string, int>>
     */
    private array $goodFrom = [];

    /**
     * Whose connection broke off on the way in
     *
     * @var array<string, array<string, true>>
     */
    private array $brokenOff = [];

    /**
     * Whose removal gets no answer
     *
     * @var array<string, array<string, true>>
     */
    private array $withoutAnswer = [];

    /**
     * The names of the calls that arrived, in their order, also the ones that got no answer. signPlace() is no call
     *
     * @var list<string>
     */
    public array $calls = [];

    private int $failures = 0;

    /**
     * Each connection and each track has its own name, as on the real one: the next of the same person has another
     */
    private int $connections = 0;

    private int $tracks = 0;

    /**
     * The calls that are refused for good
     *
     * @var list<string>
     */
    private array $rejected = [];

    /**
     * What happens at the moment when a call arrives, one time
     *
     * @var array<string, Closure(): void>
     */
    private array $before = [];

    /**
     * Something happens at the moment when the next call of this name arrives
     *
     * @param  Closure(): void  $do
     */
    public function before(string $call, Closure $do): void
    {
        $this->before[$call] = $do;
    }

    /**
     * The next calls get no answer
     */
    public function fail(int $times = 1): void
    {
        $this->failures = $times;
    }

    /**
     * From now on, the calls with these names are refused for good. Without a name: none is
     */
    public function reject(string ...$calls): void
    {
        $this->rejected = array_values($calls);
    }

    /**
     * The media server starts again: it holds its rooms, its people and the places that are worthless in its memory only
     */
    public function restart(): void
    {
        $this->rooms = [];
        $this->goodFrom = [];
    }

    /**
     * A person goes: they close the page, or lose the connection
     */
    public function leave(string $room, string $identity): void
    {
        unset($this->rooms[$room]['people'][$identity]);
    }

    /**
     * A connection that the media server let in before the removal of its person is there only now
     */
    public function arrive(string $room, string $identity): void
    {
        $this->rooms[$room]['people'][$identity] = new MediaPerson($identity, 'PA_'.++$this->connections, CarbonImmutable::now()->startOfSecond(), []);
    }

    /**
     * The connection of this person breaks off on the way in: their name stays in the room for a moment
     */
    public function breakOff(string $room, string $identity): void
    {
        $this->brokenOff[$room][$identity] = true;
    }

    /**
     * From now on, a removal of this person gets no answer, until they come in again
     */
    public function giveNoAnswerAbout(string $room, string $identity): void
    {
        $this->withoutAnswer[$room][$identity] = true;
    }

    /**
     * How many participants this room takes
     */
    public function sizeOf(string $room): int
    {
        return $this->rooms[$room]['max'];
    }

    public function makeRoom(string $room, int $maxPeople): void
    {
        MediaRoom::checkName($room);
        MediaRoom::checkSize($maxPeople);
        $this->answer('makeRoom');

        $this->rooms[$room] ??= ['room' => new MediaRoom($room, CarbonImmutable::now()->startOfSecond()), 'max' => $maxPeople, 'people' => []];
    }

    public function endRoom(string $room): void
    {
        MediaRoom::checkName($room);
        $this->answer('endRoom');

        unset($this->rooms[$room]);
    }

    public function rooms(): array
    {
        $this->answer('rooms');

        return array_column(array_values($this->rooms), 'room');
    }

    public function people(string $room): array
    {
        MediaRoom::checkName($room);
        $this->answer('people');

        return array_values(array_filter(
            $this->rooms[$room]['people'] ?? [],
            fn (MediaPerson $person): bool => ! isset($this->brokenOff[$room][$person->identity]) || $person->joinedAt->gte(now()->subSeconds(MediaPerson::COMES_IN_SECONDS)),
        ));
    }

    public function removePerson(string $room, string $identity): void
    {
        MediaRoom::checkName($room);
        MediaPerson::checkIdentity($identity);
        $this->answer('removePerson');

        if (isset($this->withoutAnswer[$room][$identity])) {
            throw new MediaServerUnavailableException('no connection to ROOMS_API_URL');
        }
        $this->goodFrom[$room][$identity] = now()->getTimestamp() + 1;
        unset($this->rooms[$room]['people'][$identity], $this->brokenOff[$room][$identity]);
    }

    public function mute(string $room, string $identity, KnowiiMediaSource $source): bool
    {
        MediaRoom::checkName($room);
        MediaPerson::checkIdentity($identity);
        $this->answer('mute');

        $person = $this->rooms[$room]['people'][$identity] ?? null;
        if ($person?->track($source) === null) {
            return false;
        }
        $this->rooms[$room]['people'][$identity] = self::with($person, tracks: array_map(
            static fn (MediaTrack $track): MediaTrack => $track->source === $source ? new MediaTrack($track->id, $source, true) : $track,
            $person->tracks,
        ));

        return true;
    }

    public function allow(MediaPlace $place): bool
    {
        $this->answer('allow');

        $person = $this->rooms[$place->room]['people'][$place->identity] ?? null;
        if ($person === null) {
            return false;
        }
        $this->rooms[$place->room]['people'][$place->identity] = self::with(
            $person,
            tracks: array_values(array_filter($person->tracks, static fn (MediaTrack $track): bool => in_array($track->source, $place->sources, true))),
            sources: $place->sources,
        );

        return true;
    }

    public function showHand(string $room, string $identity, ?int $raisedAt): bool
    {
        MediaRoom::checkName($room);
        MediaPerson::checkIdentity($identity);
        $this->answer('showHand');

        $person = $this->rooms[$room]['people'][$identity] ?? null;
        if ($person === null) {
            return false;
        }
        $this->rooms[$room]['people'][$identity] = new MediaPerson($person->identity, $person->session, $person->joinedAt, $person->tracks, $person->isHidden, $person->sources, $person->place, $raisedAt);

        return true;
    }

    public function markRoom(string $room, string $mark): bool
    {
        MediaRoom::checkName($room);
        $this->answer('markRoom');
        if (! isset($this->rooms[$room])) {
            return false;
        }
        $this->rooms[$room]['room'] = new MediaRoom($room, $this->rooms[$room]['room']->madeAt, $mark);

        return true;
    }

    public function signPlace(MediaPlace $place): string
    {
        // The same signature as the real client
        return new LiveKitMediaServer(new Factory, 'http://fake', 'fake', self::SECRET)->signPlace($place);
    }

    public function signRecorder(string $room, string $identity): string
    {
        return new LiveKitMediaServer(new Factory, 'http://fake', 'fake', self::SECRET)->signRecorder($room, $identity);
    }

    /**
     * The room and the identity of a place, for the recorder in memory
     *
     * @return array{string, string}
     */
    public static function placeOf(string $place): array
    {
        $claims = json_decode((string) base64_decode(strtr(explode('.', $place)[1] ?? '', '-_', '+/')));

        return [$claims->video->room, $claims->sub];
    }

    /**
     * The people of a room as the recorder sees them, which is no call of the application. Null: the room is not there
     *
     * @return list<MediaPerson>|null
     */
    public function peopleIn(string $room): ?array
    {
        return isset($this->rooms[$room]) ? array_values($this->rooms[$room]['people']) : null;
    }

    public function clock(): CarbonImmutable
    {
        $this->answer('clock');

        return CarbonImmutable::now()->startOfSecond();
    }

    /**
     * A person opens the room with a place, as a browser does
     *
     * @return int The status of the answer: 101 in the room, 401 the place is no good, 404 no such room, 500 the room is full
     */
    public function join(string $place): int
    {
        [$header, $body, $signature] = [...explode('.', $place), '', ''];
        $claims = json_decode((string) base64_decode(strtr($body, '-_', '+/')));
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', "{$header}.{$body}", self::SECRET, true)), '+/', '-_'), '=');
        $now = now()->getTimestamp();
        if (! hash_equals($expected, $signature) || ! $claims instanceof stdClass || $claims->exp + self::LEEWAY_SECONDS < $now || $claims->nbf - self::LEEWAY_SECONDS > $now) {
            return 401;
        }
        $room = $claims->video->room;
        if ($claims->nbf < ($this->goodFrom[$room][$claims->sub] ?? 0)) {
            return 401;
        }
        if (! isset($this->rooms[$room])) {
            return 404;
        }
        // The second connection of a person takes the place of the first
        unset($this->rooms[$room]['people'][$claims->sub], $this->brokenOff[$room][$claims->sub], $this->withoutAnswer[$room][$claims->sub]);
        // The recorder does not count for the size of the room. It is the only one that nobody sees
        $isRecorder = ($claims->video->recorder ?? false) === true;
        if (! $isRecorder && count(MediaPerson::counted(array_values($this->rooms[$room]['people']))) >= $this->rooms[$room]['max']) {
            return 500;
        }
        $this->rooms[$room]['people'][$claims->sub] = new MediaPerson(
            $claims->sub,
            'PA_'.++$this->connections,
            CarbonImmutable::now()->startOfSecond(),
            [],
            isHidden: $isRecorder,
            // The place of a recorder names none: it sends nothing
            sources: array_map(KnowiiMediaSource::from(...), $claims->video->canPublishSources ?? []),
            place: $claims->metadata ?? '',
            hand: isset($claims->attributes->hand) ? (int) $claims->attributes->hand : null,
        );

        return 101;
    }

    /**
     * A person who is in the room starts to send
     *
     * @return bool False: they may not send this
     */
    public function publish(string $room, string $identity, KnowiiMediaSource $source): bool
    {
        $person = $this->rooms[$room]['people'][$identity];
        if (! $person->maySend($source)) {
            return false;
        }
        $track = new MediaTrack('TR_'.++$this->tracks, $source, false);
        $this->rooms[$room]['people'][$identity] = self::with($person, tracks: [...$person->tracks, $track]);

        return true;
    }

    /**
     * A person stops to send
     */
    public function unpublish(string $room, string $identity, KnowiiMediaSource $source): void
    {
        $person = $this->rooms[$room]['people'][$identity];
        $this->rooms[$room]['people'][$identity] = self::with($person, tracks: array_values(array_filter($person->tracks, static fn (MediaTrack $track): bool => $track->source !== $source)));
    }

    /**
     * The same person, with something else
     *
     * @param  list<MediaTrack>|null  $tracks
     * @param  list<KnowiiMediaSource>|null  $sources
     */
    private static function with(MediaPerson $person, ?array $tracks = null, ?array $sources = null): MediaPerson
    {
        return new MediaPerson($person->identity, $person->session, $person->joinedAt, $tracks ?? $person->tracks, $person->isHidden, $sources ?? $person->sources, $person->place, $person->hand);
    }

    /**
     * @throws MediaServerException
     */
    private function answer(string $call): void
    {
        $do = $this->before[$call] ?? null;
        unset($this->before[$call]);
        if ($do !== null) {
            $do();
        }
        $this->calls[] = $call;
        if ($this->failures > 0) {
            $this->failures--;
            throw new MediaServerUnavailableException('no connection to ROOMS_API_URL');
        }
        if (in_array($call, $this->rejected, true)) {
            throw new MediaServerRejectedException;
        }
    }
}
