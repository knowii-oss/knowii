<?php

use App\ApiRoutes;
use App\Constants;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiReplayState;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\Event as EventModel;
use App\Models\Replay;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\Files\PlaceMark;
use App\Support\Films\FilmPart;
use App\Support\Films\FilmResponse;
use App\Support\Films\MediaDisk;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\OtherDisk;
use Tests\StorageFiles;

/*
 * The address of a stored film (#1937, ADR 0096): who gets which bytes. The right is asked at each request, and a person who does
 * not run the event learns nothing of a film that is not published.
 */

const FLM_BYTES = 30 * 1024;

beforeEach(function () {
    Storage::fake('replays');
    $this->freezeTime();
    $this->c = communityWithMembers();
    $this->c['host'] = User::factory()->withUserProfile()->create();
    $this->c['community']->users()->attach($this->c['host'], ['role' => KnowiiCommunityMemberRole::Member]);
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    $this->space = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Public]);
    $this->event = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->past()->create(['title' => 'Weekly review', 'replay_expected' => true]);
});

afterEach(fn () => OtherDisk::clean());

/**
 * One request with real HTTP headers. The body of a file goes to the output, so it is read there
 *
 * @param  array<string, string>  $headers
 * @param  array<string, string|int>  $query
 */
function flmAsk(?string $reader, array $headers = [], array $query = [], ?EventModel $event = null, string $method = 'GET'): TestResponse
{
    app('auth')->forgetGuards();
    if ($reader !== null) {
        test()->actingAs(User::query()->findOrFail(test()->c[$reader]->id));
    }
    $event ??= test()->event;
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_FILM, [ApiRoutes::PARAM_COMMUNITY => $event->community->cuid, ApiRoutes::PARAM_SPACE => $event->space->cuid, ApiRoutes::PARAM_EVENT => $event->cuid]);

    return test()->json($method, $path.($query === [] ? '' : '?'.http_build_query($query)), [], $headers);
}

function flmBody(TestResponse $response): string
{
    ob_start();
    $response->baseResponse->sendContent();

    return (string) ob_get_clean();
}

/**
 * The film of the event, in one of its cases
 */
function flmMake(string $case, ?EventModel $event = null): ?Replay
{
    $event ??= test()->event;

    return match ($case) {
        'nothing' => null,
        'a link' => Replay::factory()->of($event)->create(),
        'published' => StorageFiles::film($event),
        'not published' => StorageFiles::film($event, more: ['published_at' => null, 'published_by_id' => null]),
        'being made' => StorageFiles::film($event, more: ['state' => KnowiiReplayState::Making]),
    };
}

// Who
// ---------------------------------------------------------------------------------------------------------------------

test('a member gets a published film, the people who run the event get it before too, and nobody else does', function (string $case, ?string $reader, int $status) {
    flmMake($case);

    $response = flmAsk($reader)->assertStatus($status);

    if ($status === 200) {
        expect(strlen(flmBody($response)))->toBe(FLM_BYTES);
    }
})->with([
    ['published', null, 401], ['published', 'outsider', 403], ['published', 'member', 200], ['published', 'moderator', 200],
    ['published', 'host', 200], ['published', 'admin', 200], ['published', 'owner', 200],
    ['not published', null, 401], ['not published', 'outsider', 403], ['not published', 'member', 404], ['not published', 'moderator', 404],
    ['not published', 'host', 200], ['not published', 'admin', 200], ['not published', 'owner', 200],
    // Not ready: no film for anybody
    ['being made', 'member', 404], ['being made', 'owner', 404],
    ['a link', 'member', 404], ['a link', 'owner', 404], ['nothing', 'owner', 404],
]);

test('a person who does not run the event gets the same answer whatever there is, unless the film is published', function (?string $reader, array $query, array $headers) {
    $answers = [];
    foreach (['nothing', 'a link', 'not published', 'being made'] as $case) {
        Replay::query()->delete();
        flmMake($case);
        $response = flmAsk($reader, $headers, $query);
        // The time, a nonce, and the count of the requests are not of the film
        $answers[] = [$response->status(), $response->getContent(), array_diff_key($response->headers->all(), ['x-ratelimit-remaining' => 0, 'set-cookie' => 0, 'date' => 0, 'content-security-policy' => 0])];
    }

    foreach ($answers as $answer) {
        expect($answer)->toBe($answers[0]);
    }
})->with(['member', 'moderator', 'outsider', 'a visitor' => [null]])
    ->with(['to play' => [[]], 'to save' => [['download' => 1]], 'an address of before' => [['film' => 'abc']]])
    ->with(['whole' => [[]], 'a part' => [['Range' => 'bytes=0-99']]]);

test('only the people who run the event save the film as a file, with the name of the event', function (?string $reader, int $status) {
    flmMake('published');
    $this->event->update(['title' => "Café / \"Q&A\"\u{202E} 100%"]);

    $response = flmAsk($reader, query: ['download' => 1])->assertStatus($status);

    $status === 200
        ? expect($response->headers->get('Content-Disposition'))->toBe("attachment; filename=\"Cafe Q&A 100.mp4\"; filename*=utf-8''Caf%C3%A9%20Q%26A%20100.mp4")->and(strlen(flmBody($response)))->toBe(FLM_BYTES)
        : $response->assertHeaderMissing('Content-Disposition');
})->with([[null, 401], ['outsider', 403], ['member', 403], ['moderator', 403], ['host', 200], ['admin', 200], ['owner', 200]]);

test('an event that a person cannot see is an event that does not exist', function () {
    flmMake('published');
    $this->event->update(['state' => KnowiiEventState::Draft]);

    flmAsk('member')->assertNotFound();
    flmAsk('host')->assertOk();
});

test('the address names one film, and the type of the answer is the one of the film', function () {
    $film = flmMake('published');

    flmAsk('member', query: ['film' => FilmResponse::version($film)])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    flmAsk('member', query: ['film' => 'abc'])->assertNotFound();
    flmAsk('member', query: ['film[]' => (string) FilmResponse::version($film)])->assertNotFound();
});

test('the access group of the space decides, at each request', function () {
    $space = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Groups]);
    $buyers = AccessGroup::query()->create(['community_id' => $this->c['community']->id, 'name' => 'Buyers']);
    $space->accessGroups()->attach($buyers);
    $event = EventModel::factory()->inSpace($space)->hostedBy($this->c['owner'])->past()->create();
    flmMake('published', $event);
    $part = fn () => flmAsk('member', ['Range' => 'bytes=0-9'], event: $event);

    $part()->assertStatus(403);
    inGroup($buyers, $this->c['member']);
    $part()->assertStatus(206);
    // Between two parts
    $buyers->members()->detach($this->c['member']->id);
    $part()->assertStatus(403);
});

test('a film stops at its next part when it is taken back, deleted, or its event is cancelled, and when the person leaves', function (Closure $end, int $status) {
    $film = flmMake('published');
    $part = fn (int $from) => flmAsk('member', ['Range' => "bytes={$from}-"], ['film' => FilmResponse::version($film)]);
    $part(0)->assertStatus(206);

    $end($this, $film);

    $part(100)->assertStatus($status);
})->with([
    'taken back' => [fn ($test, Replay $film) => $film->update(['published_at' => null, 'published_by_id' => null]), 404],
    'deleted' => [fn ($test, Replay $film) => $film->delete(), 404],
    'cancelled' => [fn ($test, Replay $film) => $film->event->update(['state' => KnowiiEventState::Cancelled]), 404],
    'the person left' => [fn ($test, Replay $film) => $test->c['community']->users()->detach($test->c['member']->id), 403],
]);

test('a token needs events:read, and a feature that is off closes no film', function () {
    flmMake('published');
    config()->set('features.recordings', false);
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_FILM, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid, ApiRoutes::PARAM_EVENT => $this->event->cuid]);
    $as = fn (array $abilities) => Sanctum::actingAs(User::query()->findOrFail($this->c['member']->id), $abilities);

    $as(['events:write', 'uploads:write']);
    $this->getJson($path)->assertForbidden();
    app('auth')->forgetGuards();
    $as(['events:read']);
    $this->getJson($path)->assertOk();
});

test('the parts of a film have a count of their own', function () {
    flmMake('published');
    $headers = flmAsk('member', ['Range' => 'bytes=0-9'])->headers;
    expect((int) $headers->get('X-RateLimit-Limit'))->toBe(Constants::REPLAY_FILM_PARTS_PER_MINUTE);

    foreach (range(2, Constants::REPLAY_FILM_PARTS_PER_MINUTE) as $_) {
        RateLimiter::hit(md5('apifilm:user:'.$this->c['member']->id));
    }
    flmAsk('member')->assertStatus(429);
    // The pages keep their reads, and another person their film
    $this->getJson(ApiRoutes::path(ApiRoutes::USER))->assertOk();
    flmAsk('host')->assertOk();
});

// Which bytes
// ---------------------------------------------------------------------------------------------------------------------

test('a part is the bytes that were asked', function (string $range, int $start, int $length) {
    flmMake('published');
    $all = str_repeat('0123456789abcdef', FLM_BYTES / 16);

    $response = flmAsk('member', ['Range' => $range])->assertStatus(206)
        ->assertHeader('Content-Type', 'video/mp4')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Accept-Ranges', 'bytes')
        ->assertHeader('Content-Length', (string) $length)
        ->assertHeader('Content-Range', "bytes {$start}-".($start + $length - 1).'/'.FLM_BYTES);

    expect($response->headers->get('Cache-Control'))->toContain('no-store', 'private')->not->toContain('public')
        ->and(flmBody($response))->toBe(substr($all, $start, $length));
})->with([
    'the beginning' => ['bytes=0-99', 0, 100],
    'the middle' => ['bytes=5003-5010', 5003, 8],
    'to the end' => ['bytes=30000-', 30000, 720],
    'the last ones' => ['bytes=-5', FLM_BYTES - 5, 5],
    'more than there is' => ['bytes=30700-99999', 30700, 20],
    'more than the whole, from the end' => ['bytes=-99999', 0, FLM_BYTES],
]);

test('a range without an end has 2 MB at most when PHP sends it, one with an end is as asked, a film without a range is whole, and a HEAD has no body', function () {
    $film = StorageFiles::film($this->event, 5 * 1024);
    $size = 5 * 1024 * 1024;

    foreach (['bytes=0-' => 0, 'bytes=100-' => 100, 'bytes=-4000000' => $size - 4_000_000] as $range => $start) {
        $part = flmAsk('member', ['Range' => $range])->assertStatus(206)
            ->assertHeader('Content-Range', "bytes {$start}-".min($size - 1, $start + FilmPart::MAX_BYTES - 1).'/'.$size);
        expect(strlen(flmBody($part)))->toBe((int) $part->headers->get('Content-Length'))->toBeLessThanOrEqual(FilmPart::MAX_BYTES);
    }
    $asked = flmAsk('member', ['Range' => 'bytes=1000000-5199999'])->assertStatus(206)->assertHeader('Content-Range', "bytes 1000000-5199999/{$size}");
    expect(strlen(flmBody($asked)))->toBe(4_200_000);
    // Several ranges in one request: the whole film, as the RFC allows
    expect(strlen(flmBody(flmAsk('member')->assertOk())))->toBe($size)
        ->and(strlen(flmBody(flmAsk('member', ['Range' => 'bytes=0-1,5-6'])->assertOk())))->toBe($size);

    $head = flmAsk('member', method: 'HEAD')->assertOk()->assertHeader('Content-Length', (string) $size);
    expect(flmBody($head))->toBe('')->and($film->size_bytes)->toBe($size);
});

test('a part after the end answers 416', function () {
    flmMake('published');

    flmAsk('member', ['Range' => 'bytes='.FLM_BYTES.'-'])->assertStatus(416)->assertHeader('Content-Range', 'bytes */'.FLM_BYTES);
});

test('the address names the film: another one answers 404', function () {
    $film = flmMake('published');
    $version = (string) FilmResponse::version($film);
    flmAsk('member', query: ['film' => $version])->assertOk();

    foreach (['abc', strtoupper($version).'x', substr($version, 0, 15)] as $other) {
        flmAsk('member', query: ['film' => $other])->assertNotFound();
        flmAsk('owner', query: ['film' => $other])->assertNotFound();
    }
    $film->delete();
    $this->event->unsetRelation('replay');
    flmMake('published');
    flmAsk('member', ['Range' => 'bytes=0-9'], ['film' => $version])->assertNotFound();
});

// Who sends them
// ---------------------------------------------------------------------------------------------------------------------

test('with the web server as the sender, the answer names the film and has no body, after the same right', function () {
    config()->set('replays.sent_by', FilmResponse::SENT_BY_WEB_SERVER);
    $film = flmMake('not published');

    flmAsk('member')->assertNotFound()->assertHeaderMissing('X-Accel-Redirect');
    flmAsk('owner', ['Range' => 'bytes=0-99', 'X-Sendfile-Type' => 'X-Sendfile', 'X-Accel-Mapping' => '/=/'])->assertOk()
        ->assertHeader('X-Accel-Redirect', '/_films/'.substr((string) $film->path, strlen('films/')))
        ->assertHeader('X-Accel-Buffering', 'no')
        ->assertHeader('Content-Type', 'video/mp4')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeaderMissing('X-Sendfile')
        ->assertContent('');
    expect(flmAsk('owner', query: ['download' => 1])->assertOk()->headers->get('Content-Disposition'))->toBe('attachment; filename="Weekly review.mp4"');
});

test('the headers of a request do not choose the sender', function () {
    flmMake('published');

    $response = flmAsk('member', ['X-Sendfile-Type' => 'X-Accel-Redirect', 'X-Accel-Mapping' => Storage::disk('replays')->path('').'=/x/'])
        ->assertOk()->assertHeaderMissing('X-Accel-Redirect');
    expect(strlen(flmBody($response)))->toBe(FLM_BYTES);
});

test('a row names nothing but a film in the folder of the films', function (?string $path, ?string $sentBy) {
    config()->set('replays.sent_by', $sentBy);
    $film = flmMake('published');
    $disk = Storage::disk(MediaDisk::DISK);
    $disk->put('secret.mp4', 'secret');
    $disk->put('films/link.txt', 'secret');
    $folder = dirname((string) $film->path);
    symlink($disk->path('secret.mp4'), $disk->path($folder.'/linked.mp4'));
    @mkdir(dirname($disk->path('elsewhere/one.mp4')));
    $disk->put('elsewhere/one.mp4', 'secret');
    symlink($disk->path('elsewhere'), $disk->path('films/linkedfolder'));
    Replay::query()->update(['path' => $path === null ? null : str_replace('{folder}', $folder, $path)]);
    Log::spy();

    flmAsk('member')->assertNotFound()->assertHeaderMissing('X-Accel-Redirect');

    Log::shouldHaveReceived('error')->with('A stored film cannot be sent', Mockery::on(fn (array $context): bool => $context['replay'] === $film->cuid))->atLeast()->once();
})->with([
    'the folder above' => ['films/../secret.mp4'],
    'the folder above, from a community' => ['{folder}/../../secret.mp4'],
    'the same, encoded' => ['films/%2e%2e/secret.mp4'],
    'the same, encoded two times' => ['films/%252e%252e/secret.mp4'],
    'an absolute path' => ['/etc/passwd'],
    'two slashes' => ['films//etc/passwd'],
    'two slashes before the film' => ['films//secret.mp4'],
    'another folder' => ['secret.mp4'],
    'no film' => ['films/link.txt'],
    'a line after the name' => ["{folder}/a.mp4\nX-Other: 1"],
    'a question in the name' => ['{folder}/a.mp4?x=1'],
    'a film that is gone' => ['{folder}/gone.mp4'],
    'a link to a file outside' => ['{folder}/linked.mp4'],
    'a link to a folder outside' => ['films/linkedfolder/one.mp4'],
])->with(['PHP' => [null], 'the web server' => ['web-server']]);

test('a film that the application cannot read is no film, and an error in the log', function (?string $sentBy) {
    config()->set('replays.sent_by', $sentBy);
    $film = flmMake('published');
    chmod(Storage::disk(MediaDisk::DISK)->path((string) $film->path), 0);
    Log::spy();

    flmAsk('member')->assertNotFound()->assertHeaderMissing('X-Accel-Redirect')->assertHeaderMissing('Accept-Ranges');
    Log::shouldHaveReceived('error')->once();
})->with(['PHP' => [null], 'the web server' => ['web-server']]);

test('a film of a disk that is not of this server is no film yet', function () {
    flmMake('published');
    config()->set('filesystems.disks.replays.driver', 's3');
    Log::spy();

    flmAsk('member')->assertNotFound();
    Log::shouldHaveReceived('error')->once();
});

test('the application sends a film of a disk that the operator wrote into the configuration, because the web server does not know its folder (#1943)', function () {
    config()->set('replays.sent_by', 'web-server');
    $film = flmMake('published');
    flmAsk('member')->assertOk()->assertHeader('X-Accel-Redirect', '/_films/'.substr((string) $film?->path, 6));

    Storage::fake('vault');
    config()->set('filesystems.disks.vault', ['driver' => 'local', 'root' => Storage::disk('vault')->path('')]);
    config()->set('filesystems.places.vault', ['course_files', 'films']);
    Storage::disk('vault')->put((string) $film?->path, 'THE FILM');
    Storage::disk('replays')->delete((string) $film?->path);
    $film?->update(['disk' => 'vault', 'size_bytes' => 8]);

    expect(flmBody(flmAsk('member')->assertOk()->assertHeaderMissing('X-Accel-Redirect')))->toBe('THE FILM');
});

/**
 * A published film on another disk of the server (#1943): a real second disk, with its mark
 */
function flmOnAnotherDisk(): Replay
{
    OtherDisk::open();
    $film = flmMake('published') ?? throw new LogicException('No film');
    Storage::disk('disk2')->put((string) $film->path, (string) Storage::disk('replays')->get((string) $film->path));
    Storage::disk('replays')->delete((string) $film->path);
    $film->update(['disk' => 'disk2']);

    return $film;
}

test('the web server sends the film of another disk too, after the same right, and PHP does it when there is no such web server (#1943)', function () {
    $film = flmOnAnotherDisk();
    expect(strlen(flmBody(flmAsk('member')->assertOk()->assertHeaderMissing('X-Accel-Redirect'))))->toBe(FLM_BYTES);

    config()->set('replays.sent_by', FilmResponse::SENT_BY_WEB_SERVER);
    flmAsk('member', ['Range' => 'bytes=0-99'])->assertOk()
        ->assertHeader('X-Accel-Redirect', '/_places/disk2/'.$film->path)
        ->assertHeader('X-Accel-Buffering', 'no')
        ->assertHeader('Content-Type', 'video/mp4')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertContent('');
    flmAsk(null)->assertUnauthorized()->assertHeaderMissing('X-Accel-Redirect');
    flmAsk('outsider')->assertForbidden()->assertHeaderMissing('X-Accel-Redirect');
    $film->update(['published_at' => null, 'published_by_id' => null]);
    flmAsk('member')->assertNotFound()->assertHeaderMissing('X-Accel-Redirect');
    flmAsk('owner')->assertOk()->assertHeader('X-Accel-Redirect', '/_places/disk2/'.$film->path);
});

test('the web server gets no address of a disk that is away, or of a film behind a link (#1943)', function (Closure $change, ?string $sentBy) {
    config()->set('replays.sent_by', $sentBy);
    $film = flmOnAnotherDisk();
    $change($film, OtherDisk::root());

    flmAsk('member')->assertStatus(503)->assertHeaderMissing('X-Accel-Redirect')->assertHeaderMissing('Accept-Ranges')
        ->assertJsonPath('metadata.reason', 'storage_unavailable');
})->with([
    'the disk is away' => [fn () => OtherDisk::goAway()],
    'a new disk is there, with a mark of its own' => [function (Replay $film, string $root): void {
        OtherDisk::goAway();
        PlaceMark::make($root, 'new');
    }],
    'a link to the mark' => [function (Replay $film, string $root): void {
        unlink($root.'/'.$film->path);
        symlink($root.'/.knowii-place.json', $root.'/'.$film->path);
    }],
    'a link to a file outside' => [function (Replay $film, string $root): void {
        unlink($root.'/'.$film->path);
        symlink('/etc/hostname', $root.'/'.$film->path);
    }],
    'a folder that is a link' => [function (Replay $film, string $root): void {
        rename($root.'/'.dirname((string) $film->path), $root.'/elsewhere');
        symlink($root.'/elsewhere', $root.'/'.dirname((string) $film->path));
    }],
    'the folder of the films is a link' => [function (Replay $film, string $root): void {
        rename($root.'/films', $root.'/elsewhere');
        symlink($root.'/elsewhere', $root.'/films');
    }],
])->with(['PHP' => [null], 'the web server' => ['web-server']]);

test('a row names no other file of another disk (#1943)', function (string $path, ?string $sentBy) {
    config()->set('replays.sent_by', $sentBy);
    $film = flmOnAnotherDisk();
    Storage::disk('disk2')->put('course-materials/a/one.mp4', 'secret');
    Replay::query()->whereKey($film->id)->update(['path' => $path]);

    flmAsk('member')->assertNotFound()->assertHeaderMissing('X-Accel-Redirect');
})->with([
    'the mark' => ['.knowii-place.json'], 'the mark, from the films' => ['films/../.knowii-place.json'], 'a file of a course' => ['course-materials/a/one.mp4'], 'a file of a course, from the films' => ['films/../course-materials/a/one.mp4'],
])->with(['PHP' => [null], 'the web server' => ['web-server']]);

test('the setting has two values, and another one stops the start', function () {
    expect(FilmResponse::sentBy(null))->toBeNull()->and(FilmResponse::sentBy(''))->toBeNull()
        ->and(FilmResponse::sentBy('web-server'))->toBe('web-server')
        ->and(static fn () => FilmResponse::sentBy('nginx'))->toThrow(InvalidArgumentException::class, 'REPLAYS_SENT_BY is "web-server" or empty.');
});

test('the right is asked before anything is written in the log', function () {
    flmMake('not published');
    Replay::query()->update(['path' => 'films/x/gone.mp4']);
    Log::spy();

    flmAsk('member')->assertNotFound();
    flmAsk('outsider')->assertForbidden();

    Log::shouldNotHaveReceived('error');
});
