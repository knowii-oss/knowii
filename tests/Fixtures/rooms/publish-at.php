<?php

/*
 * One person who publishes an event with a live room at a given moment (#1932): RoomSlotTest starts several of these processes, so
 * the publications run at the same time on real connections, with the code of the application.
 *
 *   php publish-at.php <database> <user> <event> <moment> [<people>]
 *
 * Writes "published", or "refused". With the people of its open session, for RoomGroupsTest: the person opens small groups 20 times, half a second
 * apart, and closes them when somebody else was faster (#2048). Then it writes "new" or "there" for each time.
 */

use App\Contracts\Events\SetsEventStates;
use App\Contracts\Rooms\MediaServer;
use App\Contracts\Rooms\RunsRooms;
use App\Exceptions\BusinessException;
use App\Models\Event;
use App\Models\RoomSession;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Tests\Fakes\FakeMediaServer;

[, $database, $user, $event, $moment] = $argv;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config()->set('database.connections.pgsql.database', $database);
config()->set('queue.default', 'null');
config()->set('broadcasting.default', 'null');
config()->set('rooms', ['url' => 'wss://rooms.example.com', 'api_url' => 'http://livekit:7880', 'api_key' => 'knowii', 'api_secret' => str_repeat('a1B2', 16), 'max_people' => 12, 'max_cameras' => 12, 'max_minutes' => 240, 'max_sessions' => 1, 'max_booked' => 30]);
config()->set('cache.default', 'array');
app()->instance(MediaServer::class, $media = new FakeMediaServer);

[$user, $event] = [User::query()->findOrFail($user), Event::query()->findOrFail($event)];

$waitUntil = static function (float $moment): void {
    while (microtime(true) < $moment) {
        usleep(200);
    }
};
if (isset($argv[5])) {
    $room = RoomSession::query()->open()->sole()->room_name;
    $media->makeRoom($room, 100);
    array_map(static fn (string $person) => $media->arrive($room, $person), explode(',', $argv[5]));
    foreach (range(0, 19) as $time) {
        $waitUntil((float) $moment + $time / 2);
        $isNew = app(RunsRooms::class)->openGroups($user, $event, ['size' => 3, 'minutes' => 10]);
        echo $isNew ? 'new ' : 'there ';
        if (! $isNew) {
            app(RunsRooms::class)->closeGroups($user, $event);
        }
    }
    exit;
}
$waitUntil((float) $moment);

try {
    app(SetsEventStates::class)->setState($user, $event, ['state' => 'published']);
    echo 'published';
} catch (BusinessException $e) {
    echo str_starts_with($e->getMessage(), 'The rooms are not free at this time.') ? 'refused' : $e->getMessage();
}
