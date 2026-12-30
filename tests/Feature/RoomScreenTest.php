<?php

use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiMediaSource;
use App\Models\RoomSession;
use App\Support\Rooms\MediaPlace;
use App\Support\Rooms\RoomPlaces;
use App\Support\Rooms\RoomSources;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;

/*
 * The shared screen of a live room (#1934): one in one session. Our server gives the right, as it does for a camera, and both are
 * parts of one permission.
 */

beforeEach(fn () => roomsSetUp($this));

/**
 * This person asks for the right to share a screen, or gives it back
 */
function screenCall(string $reader, bool $isOn = true, ?string $insteadOf = null): TestResponse
{
    return roomCall('PATCH', '/place', $reader, ['screen' => $isOn, ...($insteadOf === null ? [] : ['instead_of' => test()->c[$insteadOf]->cuid])]);
}

function screenSends(string $reader, KnowiiMediaSource $source = KnowiiMediaSource::Screen): bool
{
    return test()->media->publish(RoomSession::query()->open()->sole()->room_name, test()->c[$reader]->cuid, $source);
}

/**
 * What each person who is there may send now
 *
 * @return array<string, list<string>>
 */
function screenRights(): array
{
    $rights = [];
    foreach (test()->media->people(RoomSession::query()->open()->sole()->room_name) as $person) {
        $rights[(string) array_find_key(test()->c, static fn ($account): bool => $account->cuid === $person->identity)] = array_column($person->sources, 'value');
    }
    ksort($rights);

    return $rights;
}

function screenRoom(string ...$people): RoomSession
{
    $session = roomOpen();
    foreach ($people as $person) {
        roomEnter($person);
    }

    return $session;
}

/**
 * Something happens in place of the next change of a permission at the media server
 *
 * @param  Closure(MediaPlace, Closure(): bool): bool  $do  Gets the change, and the call itself
 */
function whenARightChanges(Closure $do, int $after = 0): void
{
    $media = test()->media;
    $mock = Mockery::mock(MediaServer::class);
    foreach (['rooms', 'people', 'makeRoom', 'endRoom', 'removePerson', 'signPlace', 'mute'] as $call) {
        $mock->allows($call)->andReturnUsing($media->$call(...));
    }
    $calls = 0;
    $mock->allows('allow')->andReturnUsing(static function (MediaPlace $place) use ($media, $do, $after, &$calls): bool {
        return $calls++ === $after ? $do($place, static fn (): bool => $media->allow($place)) : $media->allow($place);
    });
    app()->instance(MediaServer::class, $mock);
}

const SCREEN = ['microphone', 'screen_share', 'screen_share_audio'];

test('a place gives no screen, and our server gives it with its sound to a person who is there', function () {
    screenRoom('member');
    expect(screenSends('member'))->toBeFalse();

    screenCall('member')->assertNoContent();
    expect(screenRights())->toBe(['member' => SCREEN])
        ->and(screenSends('member'))->toBeTrue()
        ->and(screenSends('member', KnowiiMediaSource::ScreenSound))->toBeTrue();
    roomCall('GET', '', 'member')->assertOk()->assertJsonPath('data.people.0.screen', true);

    screenCall('member', false)->assertNoContent();
    expect(screenRights())->toBe(['member' => ['microphone']])->and(screenSends('member'))->toBeFalse();
    roomCall('GET', '', 'member')->assertOk()->assertJsonPath('data.people.0.screen', false);
});

test('a change of the camera leaves the screen as it is, and a change of the screen leaves the camera', function () {
    screenRoom('member', 'other');
    screenCall('member')->assertNoContent();
    roomCall('PATCH', '/place', 'member', ['camera' => true])->assertNoContent();
    expect(screenRights()['member'])->toBe(['microphone', 'camera', 'screen_share', 'screen_share_audio']);
    roomCall('PATCH', '/place', 'member', ['camera' => false])->assertNoContent();
    expect(screenRights()['member'])->toBe(SCREEN);

    roomCall('PATCH', '/place', 'member', ['camera' => true])->assertNoContent();
    screenCall('member', false)->assertNoContent();
    expect(screenRights()['member'])->toBe(['microphone', 'camera']);

    // Also when somebody else takes the screen, or the last camera
    screenCall('member')->assertNoContent();
    screenCall('other', insteadOf: 'member')->assertNoContent();
    expect(screenRights())->toBe(['member' => ['microphone', 'camera'], 'other' => SCREEN]);
    config()->set('rooms.max_cameras', 1);
    $this->travel(RoomSources::SECONDS_TO_START)->seconds();
    screenSends('other');
    roomCall('PATCH', '/place', 'other', ['camera' => true])->assertNoContent();
    expect(screenRights())->toBe(['member' => ['microphone'], 'other' => ['microphone', 'camera', 'screen_share', 'screen_share_audio']]);
});

test('while somebody shares, the next person reads who it is', function (bool $isSent) {
    screenRoom('member', 'other');
    screenCall('member')->assertNoContent();
    if ($isSent) {
        screenSends('member');
        $this->travel(RoomSources::SECONDS_TO_START)->seconds();
    }

    screenCall('other')->assertConflict()
        ->assertJsonPath('category', 'business')
        ->assertJsonPath('message', $this->c['member']->name.' is sharing the screen.')
        ->assertJsonPath('metadata', ['shared_by' => ['cuid' => $this->c['member']->cuid, 'name' => $this->c['member']->name]]);
    expect(screenRights())->toBe(['member' => SCREEN, 'other' => ['microphone']]);
    // Again, for the one who shares: a page that lost the answer asks a second time
    screenCall('member')->assertNoContent();
})->with(['the picture is on its way' => [false], 'the picture is there' => [true]]);

test('a person takes the place of the one whom they named, and of nobody else', function () {
    screenRoom('host', 'member', 'other');
    screenCall('member')->assertNoContent();
    screenSends('member');

    // Meanwhile somebody else took it
    screenCall('host', insteadOf: 'member')->assertNoContent();
    expect(screenRights())->toBe(['host' => SCREEN, 'member' => ['microphone'], 'other' => ['microphone']])->and(screenSends('member'))->toBeFalse();
    screenCall('other', insteadOf: 'member')->assertConflict()->assertJsonPath('metadata.shared_by.cuid', $this->c['host']->cuid);
    expect(screenRights())->toBe(['host' => SCREEN, 'member' => ['microphone'], 'other' => ['microphone']]);

    // Nobody shares any more: the named person has nothing to lose
    screenCall('host', false)->assertNoContent();
    screenCall('other', insteadOf: 'host')->assertNoContent();
    expect(screenRights()['other'])->toBe(SCREEN);
});

test('two people who ask at the same moment never share both', function (?string $insteadOf) {
    Sleep::fake(syncWithCarbon: true);
    screenRoom('host', 'member', 'other');
    if ($insteadOf !== null) {
        screenCall($insteadOf)->assertNoContent();
    }
    // The first one was counted, and the media server did not get the change yet: here comes the second one
    $second = null;
    whenARightChanges(function (MediaPlace $place, Closure $allow) use (&$second, $insteadOf): bool {
        $second = screenCall('other', insteadOf: $insteadOf)->status();

        return $allow();
    });
    screenCall('member', insteadOf: $insteadOf)->assertNoContent();
    expect($second)->toBe(503)
        ->and(screenRights())->toBe(['host' => ['microphone'], 'member' => SCREEN, 'other' => ['microphone']]);
    screenCall('other', insteadOf: $insteadOf)->assertConflict()->assertJsonPath('metadata.shared_by.cuid', $this->c['member']->cuid);
})->with(['nobody shared' => [null], 'both take the place of the same person' => ['host']]);

test('a camera and a screen that one person asks for at the same moment lose nothing', function () {
    Sleep::fake(syncWithCarbon: true);
    screenRoom('member');
    $second = null;
    whenARightChanges(function (MediaPlace $place, Closure $allow) use (&$second): bool {
        $second = roomCall('PATCH', '/place', 'member', ['camera' => true])->status();

        return $allow();
    });
    screenCall('member')->assertNoContent();
    expect($second)->toBe(503);
    roomCall('PATCH', '/place', 'member', ['camera' => true])->assertNoContent();
    expect(screenRights()['member'])->toBe(['microphone', 'camera', 'screen_share', 'screen_share_audio']);
});

test('the first person loses the right before the next one gets it, so there are never two', function () {
    screenRoom('member', 'other');
    screenCall('member')->assertNoContent();
    screenSends('member');
    // The change that gives it gets no answer
    whenARightChanges(function (): bool {
        $this->media->fail();

        return $this->media->allow(new MediaPlace('x', 'x', []));
    }, after: 1);
    screenCall('other', insteadOf: 'member')->assertServiceUnavailable();
    app()->instance(MediaServer::class, $this->media);
    expect(screenRights())->toBe(['member' => ['microphone'], 'other' => ['microphone']]);

    // The change that takes it gets no answer: nobody got a second one
    $this->travel(RoomSources::SECONDS_TO_START)->seconds();
    screenCall('member')->assertNoContent();
    screenSends('member');
    whenARightChanges(function (): bool {
        $this->media->fail();

        return $this->media->allow(new MediaPlace('x', 'x', []));
    });
    screenCall('other', insteadOf: 'member')->assertServiceUnavailable();
    app()->instance(MediaServer::class, $this->media);
    expect(screenRights())->toBe(['member' => SCREEN, 'other' => ['microphone']]);
});

test('a screen that ends is free for the next person at once', function (Closure $ends) {
    $session = screenRoom('host', 'member', 'other');
    screenCall('member')->assertNoContent();
    screenSends('member');
    $ends->call($this, $session);
    screenCall('other')->assertNoContent();
    expect(screenRights()['other'])->toBe(SCREEN)->and(screenRights()['member'] ?? ['microphone'])->toBe(['microphone']);
})->with([
    'the person stops' => [fn () => screenCall('member', false)->assertNoContent()],
    'the team ends it' => [fn () => roomCall('PATCH', '/people/'.$this->c['member']->cuid, 'host', ['screen' => false])->assertOk()],
    'the person leaves' => [fn () => roomCall('DELETE', '/place', 'member')->assertNoContent()],
    'the team removes the person' => [fn () => roomCall('DELETE', '/people/'.$this->c['member']->cuid, 'host')->assertNoContent()],
    'the connection ends' => [function (RoomSession $session) {
        $this->travel(RoomSources::SECONDS_TO_START)->seconds();
        $this->media->leave($session->room_name, $this->c['member']->cuid);
    }],
]);

test('a right that nobody uses is free after half a minute', function () {
    screenRoom('member', 'other');
    screenCall('member')->assertNoContent();
    $this->travel(RoomSources::SECONDS_TO_START - 1)->seconds();
    screenCall('other')->assertConflict();
    $this->travel(1)->seconds();
    screenCall('other')->assertNoContent();
    expect(screenRights())->toBe(['member' => ['microphone'], 'other' => SCREEN])->and(screenSends('member'))->toBeFalse();
});

test('the team ends a shared screen with its right, also before the picture is there', function (bool $isSent) {
    screenRoom('host', 'member');
    roomCall('PATCH', '/place', 'member', ['camera' => true])->assertNoContent();
    screenCall('member')->assertNoContent();
    if ($isSent) {
        screenSends('member');
        screenSends('member', KnowiiMediaSource::ScreenSound);
    }
    roomCall('PATCH', '/people/'.$this->c['member']->cuid, 'host', ['screen' => false])->assertOk()->assertJsonPath('data.people.1.screen', false);
    expect(screenRights()['member'])->toBe(['microphone', 'camera'])->and(screenSends('member'))->toBeFalse();

    // The person asks again, as anybody else
    screenCall('member')->assertNoContent();
    expect(screenSends('member'))->toBeTrue();
})->with([[false], [true]]);

test('a person who comes back with the screen that somebody else got meanwhile does not keep it', function () {
    $session = screenRoom('member', 'other');
    screenCall('member')->assertNoContent();
    screenSends('member');
    $this->media->leave($session->room_name, $this->c['member']->cuid);
    $this->travel(RoomSources::SECONDS_TO_START)->seconds();
    screenCall('other')->assertNoContent();
    screenSends('other');
    $this->travel(1)->seconds();

    // With the place that the media server renewed while they shared
    $this->media->join($this->media->signPlace(new MediaPlace($session->room_name, $this->c['member']->cuid, KnowiiMediaSource::cases())));
    screenSends('member');
    RoomPlaces::check($session);
    expect(screenRights())->toBe(['member' => ['microphone'], 'other' => SCREEN]);
});

test('a shared screen that the team ended stays ended until the person asks again', function () {
    $session = screenRoom('host', 'member');
    roomCall('PATCH', '/place', 'member', ['camera' => true])->assertNoContent();
    screenCall('member')->assertNoContent();
    screenSends('member');
    // The media server gives a connected person a new place now and then, with the rights of that moment
    $earlier = $this->media->signPlace(new MediaPlace($session->room_name, $this->c['member']->cuid, KnowiiMediaSource::cases()));
    roomCall('PATCH', '/people/'.$this->c['member']->cuid, 'host', ['screen' => false])->assertOk();

    expect($this->media->join($earlier))->toBe(101);
    screenSends('member');
    RoomPlaces::check($session);
    // The camera that nobody took back stays
    expect(screenRights()['member'])->toBe(['microphone', 'camera'])->and(screenSends('member'))->toBeFalse();

    screenCall('member')->assertNoContent();
    RoomPlaces::check($session);
    expect(screenRights()['member'])->toBe(['microphone', 'camera', 'screen_share', 'screen_share_audio']);
});

test('a camera that a person asks for gives them no shared screen that the team ended', function () {
    $session = screenRoom('host', 'member');
    screenCall('member')->assertNoContent();
    $earlier = $this->media->signPlace(new MediaPlace($session->room_name, $this->c['member']->cuid, KnowiiMediaSource::cases()));
    roomCall('PATCH', '/people/'.$this->c['member']->cuid, 'host', ['screen' => false])->assertOk();

    // Before the check that follows each person who comes in
    expect($this->media->join($earlier))->toBe(101);
    roomCall('PATCH', '/place', 'member', ['camera' => true])->assertNoContent();
    expect(screenRights()['member'])->toBe(['microphone', 'camera']);
});

test('a participant that nobody sees gets no right, and holds none', function () {
    $session = screenRoom('member');
    // The recorder under the name of an account: nobody can ask for something in its place
    expect($this->media->join($this->media->signRecorder($session->room_name, $this->c['other']->cuid)))->toBe(101);
    screenCall('other')->assertNotFound();
    expect(screenRights())->toBe(['member' => ['microphone'], 'other' => []]);
});

test('only a person who is in the open room shares a screen', function () {
    screenCall('member')->assertNotFound();
    screenCall('member', false)->assertNoContent();
    screenRoom('member');
    screenCall('member')->assertNoContent();

    // They may join, and are not there: nobody loses a screen for them, and no name goes to them
    screenCall('other')->assertNotFound()->assertJsonMissingPath('metadata.shared_by');
    screenCall('other', insteadOf: 'member')->assertNotFound();
    screenCall('outsider')->assertNotFound();
    expect(screenRights())->toBe(['member' => SCREEN]);
});

test('a call changes one thing, true or false', function (array $wrong, string $field) {
    screenRoom('member');
    expect(roomCall('PATCH', '/place', 'member', $wrong)->assertBadRequest()->json('errors'))->toHaveKey($field);
    expect(screenRights())->toBe(['member' => ['microphone']]);
})->with([
    [[], 'screen'], [['screen' => 'yes'], 'screen'], [['screen' => true, 'camera' => true], 'screen'], [['screen' => true, 'instead_of' => 5], 'instead_of'],
]);

test('no log line says who shares a screen', function () {
    $lines = [];
    screenRoom('member', 'other');
    Log::listen(static function ($line) use (&$lines): void {
        $lines[] = $line->message.json_encode($line->context);
    });
    screenCall('member')->assertNoContent();
    screenCall('other')->assertConflict();
    screenCall('other', insteadOf: 'member')->assertNoContent();
    expect($lines)->toBe([]);
});
