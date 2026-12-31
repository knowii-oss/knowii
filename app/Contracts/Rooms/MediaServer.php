<?php

namespace App\Contracts\Rooms;

use App\Enums\KnowiiMediaSource;
use App\Exceptions\MediaServerException;
use App\Support\Rooms\MediaPerson;
use App\Support\Rooms\MediaPlace;
use App\Support\Rooms\MediaRoom;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * What the application asks of the media server (#1930, ADR 0092). The platform decides, the media server carries: it knows a
 * room by a random name and a person by a cuid, and nothing else.
 *
 * Every call but signPlace() and signRecorder() goes to the media server and throws MediaServerException when it gets no answer or a
 * refusal. A MediaServerRejectedException is a refusal for good: the same call gets the same answer the next time. No call is tried
 * again here. A room or a person in a wrong form is an InvalidArgumentException, before any call.
 *
 * Two implementations: App\Support\Rooms\LiveKitMediaServer, and Tests\Fakes\FakeMediaServer in memory. The same test runs
 * against both (tests/Unit/MediaServerContractTest.php).
 */
interface MediaServer
{
    /**
     * Make a room. A room with this name that exists already stays as it is, with its people and its size
     *
     * @throws MediaServerException|InvalidArgumentException
     */
    public function makeRoom(string $room, int $maxPeople): void;

    /**
     * End a room for everybody. A room that is gone already is fine
     *
     * @throws MediaServerException|InvalidArgumentException
     */
    public function endRoom(string $room): void;

    /**
     * @return list<MediaRoom>
     *
     * @throws MediaServerException
     */
    public function rooms(): array;

    /**
     * The people who are in the room now. A room that does not exist has none: rooms() tells the difference
     *
     * @return list<MediaPerson>
     *
     * @throws MediaServerException|InvalidArgumentException
     */
    public function people(string $room): array;

    /**
     * Take a person out of a room, and make the places that they got until now worthless there. This holds also for a person who
     * is not in the room. A place that is signed two seconds later opens again
     *
     * @throws MediaServerException|InvalidArgumentException
     */
    public function removePerson(string $room, string $identity): void;

    /**
     * Turn a track of a person off. Nobody turns the track of another person on: there is no call for it
     *
     * @return bool Whether the track is off now. False: the person is not there, or sends nothing of this kind
     *
     * @throws MediaServerException|InvalidArgumentException
     */
    public function mute(string $room, string $identity, KnowiiMediaSource $source): bool;

    /**
     * What a person who is in the room may send from now on, as in their place. A track that they may not send any more ends
     *
     * @return bool False when the person is not there
     *
     * @throws MediaServerException|InvalidArgumentException
     */
    public function allow(MediaPlace $place): bool;

    /**
     * Show everybody in the room since when the hand of a person is up (#1935): the pages that are there get it at once, and the next
     * ones when they come in. It changes nothing else about the person, and it goes with their connection: the next one has what its
     * place says
     *
     * @param  int|null  $raisedAt  In milliseconds since 1970. Null: the hand is down
     * @return bool False when the person is not there
     *
     * @throws MediaServerException|InvalidArgumentException
     */
    public function showHand(string $room, string $identity, ?int $raisedAt): bool;

    /**
     * Write what everybody in the room reads about it (#1939): the pages that are there get it at once, and the next ones when they
     * come in. An empty text takes it away
     *
     * @return bool False when the room is not there
     *
     * @throws MediaServerException|InvalidArgumentException
     */
    public function markRoom(string $room, string $mark): bool;

    /**
     * The signed place of one person in one room. The media server is not asked
     */
    public function signPlace(MediaPlace $place): string;

    /**
     * The signed place of the recorder in one room (#1938): it hears and sees, nobody sees it, and it sends nothing. It can write on its
     * own place, which nobody sees. The media server is not asked, and its secret stays with the application
     *
     * @throws InvalidArgumentException
     */
    public function signRecorder(string $room, string $identity): string;

    /**
     * What time it is on the media server
     *
     * @throws MediaServerException
     */
    public function clock(): CarbonImmutable;
}
