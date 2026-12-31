<?php

/**
 * Our server in the contract of the page of a live room (#1933): room-browser.mjs asks it for rooms, places and rights, and it answers
 * with the class that the application uses. So the test has no signature of its own, and the browser meets the places that people get.
 *
 * One question for each line of the input, `["sign", ["a-room", "ada", {}]]`, and one answer for each line of the output,
 * `{"answer": ...}` or `{"error": "..."}`. It needs ROOMS_TEST_API_URL, ROOMS_TEST_API_KEY and ROOMS_TEST_API_SECRET.
 */

use App\Enums\KnowiiMediaSource;
use App\Support\Rooms\LiveKitMediaServer;
use App\Support\Rooms\MediaPlace;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;

require __DIR__.'/../../vendor/autoload.php';

[$url, $key, $secret] = array_map(static fn (string $name): string => getenv($name) ?: exit("room-server.php: {$name} is needed\n"), ['ROOMS_TEST_API_URL', 'ROOMS_TEST_API_KEY', 'ROOMS_TEST_API_SECRET']);
$server = new LiveKitMediaServer(new Factory, $url, $key, $secret);
$stranger = new LiveKitMediaServer(new Factory, $url, $key, strrev($secret));

$calls = [
    'openRoom' => static function () use ($server): string {
        $room = 'contract-browser-'.bin2hex(random_bytes(8));
        $server->makeRoom($room, 12);

        return $room;
    },
    'sign' => static function (string $room, string $person, array $options = []) use ($server, $stranger): string {
        $place = new MediaPlace($room, $person, [KnowiiMediaSource::Microphone], hand: $options['hand'] ?? null);
        if ($options['isOld'] ?? false) {
            Carbon::setTestNow(Carbon::now()->subHour());
        }
        try {
            return ($options['isOurs'] ?? true ? $server : $stranger)->signPlace($place);
        } finally {
            Carbon::setTestNow();
        }
    },
    // The whole of what this person may send beside the microphone, as RoomSources gives it
    'allow' => static fn (string $room, string $person, array $what): bool => $server->allow(new MediaPlace($room, $person, [
        KnowiiMediaSource::Microphone,
        ...(in_array('camera', $what, true) ? [KnowiiMediaSource::Camera] : []),
        ...(in_array('screen', $what, true) ? [KnowiiMediaSource::Screen, KnowiiMediaSource::ScreenSound] : []),
    ])),
    'mute' => static fn (string $room, string $person): bool => $server->mute($room, $person, KnowiiMediaSource::Microphone),
    'hand' => static fn (string $room, string $person, ?int $raisedAt): bool => $server->showHand($room, $person, $raisedAt),
    'people' => static fn (string $room): array => array_column($server->people($room), 'identity'),
    'remove' => static fn (string $room, string $person) => $server->removePerson($room, $person),
    'mark' => static fn (string $room, string $mark) => $server->markRoom($room, $mark),
    'endRoom' => static fn (string $room) => $server->endRoom($room),
];

while (($line = fgets(STDIN)) !== false) {
    try {
        [$name, $given] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $answer = ['answer' => $calls[$name](...$given)];
    } catch (Throwable $exception) {
        $answer = ['error' => $exception::class.': '.$exception->getMessage()];
    }
    echo json_encode($answer, JSON_THROW_ON_ERROR), "\n";
}
