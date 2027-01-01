<?php

use App\Actions\Events\ReplayChange;
use App\ApiRoutes;
use App\Contracts\Events\RemovesReplays;
use App\Contracts\Events\SavesReplays;
use App\Contracts\Events\SetsEventStates;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiReplayState;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Events\ReplayChanged;
use App\Events\Spaces\SpaceContentChanged;
use App\Exceptions\BusinessException;
use App\Exceptions\ConflictException;
use App\Models\AccessGroup;
use App\Models\Event as EventModel;
use App\Models\EventAnswer;
use App\Models\Notification;
use App\Models\Replay;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\Films\FilmResponse;
use Carbon\CarbonImmutable;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\StorageFiles;

/*
 * The routes of the replay of an event (#1936, ADR 0096): who reads and changes it, what each change does, and what a member
 * never learns. The server never opens the link: the addresses of the tests are never fetched.
 */

const RPL_LINK = 'https://replays.example.com/the-office-hour';

const RPL_YOUTUBE = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';

const RPL_TOO_EARLY = 'Add the replay once the event is published and over.';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-10T09:00:00Z'));
    Event::fake([SpaceContentChanged::class]);
    $this->c = communityWithMembers();
    $this->c['host'] = User::factory()->withUserProfile()->create();
    $this->c['community']->users()->attach($this->c['host'], ['role' => KnowiiCommunityMemberRole::Member]);
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    $this->space = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Public]);
    // It ended on 3 November at 10:00
    $this->event = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->past()->create(['replay_expected' => true]);
});

/**
 * @param  array<string, mixed>  $input
 */
function rplCall(string $method, ?string $reader, array $input = [], ?EventModel $event = null): TestResponse
{
    app('auth')->forgetGuards();
    if ($reader !== null) {
        test()->actingAs(User::query()->findOrFail(test()->c[$reader]->id));
    }
    $event ??= test()->event;
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, [ApiRoutes::PARAM_COMMUNITY => $event->community->cuid, ApiRoutes::PARAM_SPACE => $event->space->cuid, ApiRoutes::PARAM_EVENT => $event->cuid]);

    return test()->json($method, $path, $input);
}

/**
 * The replay of the event in each of its cases, by one word
 */
function rplMake(string $case, ?EventModel $event = null): ?Replay
{
    $replay = Replay::factory()->of($event ?? test()->event);

    return match ($case) {
        'nothing' => null,
        'published' => $replay->create(['url' => RPL_LINK, 'published_at' => now()->subDay()]),
        'not published' => $replay->unpublished()->create(['url' => RPL_LINK]),
        'no replay' => $replay->none()->create(),
    };
}

const RPL_CASES = ['nothing', 'published', 'not published', 'no replay'];

// Who
// ---------------------------------------------------------------------------------------------------------------------

test('the host, the owner and the admins add, publish, take back and remove the replay', function (string $reader) {
    rplCall('PATCH', $reader, ['url' => RPL_LINK])->assertOk()
        ->assertJsonPath('data.state', 'published')
        ->assertJsonPath('data.source', 'link')
        ->assertJsonPath('data.url', RPL_LINK)
        ->assertJsonPath('data.published_at', '2026-11-10T09:00:00.000000Z')
        ->assertJsonPath('data.team', ['state' => 'ready', 'source' => 'link', 'progress' => null, 'reason' => null, 'is_recorded' => false, 'can_try_again' => false, 'recording_until' => null, 'missing_ms' => null, 'is_made_again' => false, 'made_again_at' => null, 'has_unwatched_session' => false, 'taken_out_at' => null, 'goes_at' => null, 'can_be_made_again' => null, 'people' => null, 'url' => RPL_LINK, 'video' => null, 'film' => null, 'requests' => [], 'is_full' => false, 'next' => null, 'version' => $this->event->fresh()->replayVersion(), 'members_told' => true]);
    expect(Replay::query()->sole()->published_by_id)->toBe($this->c[$reader]->id);

    rplCall('PATCH', $reader, ['published' => false])->assertOk()
        ->assertJsonPath('data.state', 'planned')
        ->assertJsonPath('data.source', null)
        ->assertJsonPath('data.url', null)
        ->assertJsonPath('data.published_at', null)
        ->assertJsonPath('data.team.state', 'ready')
        ->assertJsonPath('data.team.url', RPL_LINK);
    expect(Replay::query()->sole()->published_by_id)->toBeNull();

    rplCall('PATCH', $reader, ['published' => true])->assertOk()->assertJsonPath('data.state', 'published');
    rplCall('DELETE', $reader)->assertNoContent();
    rplCall('GET', $reader)->assertOk()->assertJsonPath('data.team.state', null);
    rplCall('PATCH', $reader, ['state' => 'none'])->assertOk()->assertJsonPath('data.state', 'unavailable')->assertJsonPath('data.team.state', 'none');
    expect(Replay::query()->sole()->source)->toBeNull();
})->with(['host', 'owner', 'admin']);

test('a person who does not run the event gets the same answer whatever its replay is, before the request is read', function (string $method, ?string $reader, int $status) {
    $answers = [];
    foreach (RPL_CASES as $case) {
        Replay::query()->delete();
        $before = rplMake($case)?->fresh()?->getAttributes();
        // A request that is not valid gives no other status
        foreach ($method === 'PATCH' ? [['url' => RPL_LINK], ['state' => 'nothing'], []] : [[]] as $input) {
            $answers[] = rplCall($method, $reader, $input)->assertStatus($status)->getContent();
        }
        expect(Replay::query()->first()?->getAttributes())->toBe($before);
    }

    expect(array_unique($answers))->toHaveCount(1);
})->with(['PATCH', 'DELETE'])->with([
    'a member' => ['member', 403],
    'a moderator' => ['moderator', 403],
    'a person who is not a member' => ['outsider', 403],
    'a visitor' => [null, 401],
]);

test('a person who is not a member learns nothing of a replay', function (?string $reader, int $status) {
    $answers = [];
    foreach (RPL_CASES as $case) {
        Replay::query()->delete();
        rplMake($case);
        $answers[] = rplCall('GET', $reader)->assertStatus($status)->getContent();
    }

    expect(array_unique($answers))->toHaveCount(1);
})->with(['a person who is not a member' => ['outsider', 403], 'a visitor' => [null, 401]]);

test('an event that a member cannot see gives them the answer of an event that does not exist, whatever its replay is', function (string $where, string $method, int $status) {
    $event = $where === 'a draft'
        ? EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->past()->draft()->create()
        : EventModel::factory()->inSpace(Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Groups]))->hostedBy($this->c['owner'])->past()->create();
    $missing = (clone $event)->forceFill(['cuid' => 'nothinghere']);
    $answers = [rplCall($method, 'member', ['url' => RPL_LINK], $missing)->assertStatus($status)->getContent()];
    foreach (RPL_CASES as $case) {
        Replay::query()->delete();
        rplMake($case, $event);
        $answers[] = rplCall($method, 'member', ['url' => RPL_LINK], $event)->assertStatus($status)->getContent();
    }

    expect(array_unique($answers))->toHaveCount(1);
})->with(['a draft' => ['a draft', 'GET', 404], 'a draft, to change' => ['a draft', 'PATCH', 404], 'a draft, to remove' => ['a draft', 'DELETE', 404],
    'a hidden space' => ['a hidden space', 'GET', 403], 'a hidden space, to change' => ['a hidden space', 'PATCH', 403], 'a hidden space, to remove' => ['a hidden space', 'DELETE', 403]]);

test('a token reads with events:read and changes with events:write', function () {
    $as = function (array $abilities): void {
        app('auth')->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->c['host']->id), $abilities);
    };
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid, ApiRoutes::PARAM_EVENT => $this->event->cuid]);

    $as(['events:read']);
    $this->getJson($path)->assertOk();
    $this->patchJson($path, ['url' => RPL_LINK])->assertForbidden();
    $this->deleteJson($path)->assertForbidden();
    $as(['events:write']);
    $this->patchJson($path, ['url' => RPL_LINK])->assertOk();
    $this->deleteJson($path)->assertNoContent();
    $as(['communities:read', 'pages:read', 'resources:write']);
    $this->getJson($path)->assertForbidden();
});

// What a member reads
// ---------------------------------------------------------------------------------------------------------------------

test('a member reads the same answer with a replay that is not published as without a replay', function (bool $expected, int $days) {
    $this->event->update(['replay_expected' => $expected]);
    $this->travelTo($this->event->ends_at->addDays($days));
    $routes = [
        ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT, $names = [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid, ApiRoutes::PARAM_EVENT => $this->event->cuid]),
        ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, $names),
        ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENTS, array_slice($names, 0, 2)).'?scope=past',
    ];
    $this->actingAs(User::query()->findOrFail($this->c['member']->id));
    $read = fn (): array => array_map(fn (string $route): string => (string) $this->getJson($route)->assertOk()->getContent(), $routes);

    $without = $read();
    app(SavesReplays::class)->save($this->c['host'], $this->event, ['url' => RPL_LINK, 'published' => false]);
    $with = $read();
    app(SavesReplays::class)->save($this->c['host'], $this->event, ['url' => RPL_YOUTUBE]);

    expect($with)->toBe($without)->and($read())->toBe($without);
})->with(['a planned replay' => [true, 1], 'a late one' => [true, 8], 'no promise' => [false, 1]]);

test('the live update goes when what the members read changes, and never for a replay that is not published', function () {
    $sent = function (Closure $change): int {
        Event::fake([SpaceContentChanged::class]);
        $change();

        return Event::dispatched(SpaceContentChanged::class, static fn (SpaceContentChanged $event) => $event->broadcastAs() === SpaceContentChanged::EVENT_UPDATED)->count();
    };
    $save = fn (array $input) => fn () => app(SavesReplays::class)->save($this->c['host'], $this->event, $input);
    $remove = fn () => app(RemovesReplays::class)->remove($this->c['host'], $this->event);
    $changedAt = $this->event->fresh()->updated_at;

    $this->travel(1)->minutes();
    expect($sent($save(['url' => RPL_LINK, 'published' => false])))->toBe(0)
        ->and($sent($save(['url' => RPL_YOUTUBE])))->toBe(0)
        ->and($sent($save(['published' => false])))->toBe(0)
        ->and($sent($remove))->toBe(0)
        ->and($sent($remove))->toBe(0)
        // The date of the event says nothing either
        ->and($this->event->fresh()->updated_at->equalTo($changedAt))->toBeTrue()
        ->and($sent($save(['url' => RPL_LINK])))->toBe(1)
        ->and($sent($save(['published' => true])))->toBe(0)
        ->and($sent($save(['url' => RPL_YOUTUBE])))->toBe(1)
        ->and($sent($save(['published' => false])))->toBe(1)
        ->and($sent($remove))->toBe(0)
        ->and($sent($save(['state' => 'none'])))->toBe(1)
        ->and($sent($save(['state' => 'none'])))->toBe(0)
        ->and($sent($remove))->toBe(1);
});

test('a change that the members do not read reaches the people who run the event only, with identifiers', function () {
    $sent = function (Closure $change): array {
        Event::fake([SpaceContentChanged::class, ReplayChanged::class]);
        $change();

        return Event::dispatched(ReplayChanged::class)->map(static fn (array $arguments): ReplayChanged => $arguments[0])->all();
    };
    $save = fn (array $input) => fn () => app(SavesReplays::class)->save($this->c['host'], $this->event, $input);
    $channelsOf = fn (string ...$people): array => array_map(fn (string $person): string => 'private-user.'.$this->c[$person]->cuid, $people);

    $updates = $sent($save(['url' => RPL_LINK, 'published' => false]));
    expect($updates)->toHaveCount(1);
    // The owner, the admins and the host, each on a channel that nobody else can join. Not the moderator, not a member, no space
    expect(array_map(static fn (PrivateChannel $channel): string => $channel->name, $updates[0]->broadcastOn()))->toEqualCanonicalizing($channelsOf('owner', 'admin', 'host'))
        ->and($updates[0]->broadcastWith())->toBe(['community_cuid' => $this->c['community']->cuid, 'event_cuid' => $this->event->cuid])
        // The name that the page listens to (use-socket.ts), with the other live updates, and never before the change is stored
        ->and($updates[0]->broadcastAs())->toBe('event.replay.changed')
        ->and($updates[0]->broadcastQueue())->toBe('broadcasts')
        ->and($updates[0])->toBeInstanceOf(ShouldDispatchAfterCommit::class);
    Event::assertNotDispatched(SpaceContentChanged::class);

    // The same link again: nothing changed
    expect($sent($save(['url' => RPL_LINK, 'published' => false])))->toBe([])
        ->and($sent($save(['url' => RPL_YOUTUBE])))->toHaveCount(1)
        // The members read these: the update of the space goes to everybody, once
        ->and($sent($save(['published' => true])))->toBe([])
        ->and($sent($save(['published' => false])))->toBe([])
        // The replay that is not published goes
        ->and($sent(fn () => app(RemovesReplays::class)->remove($this->c['owner'], $this->event)))->toHaveCount(1);
});

test('a community with three admins: each person who runs the event gets the update, with the queries of one admin', function (KnowiiSpaceVisibility $visibility, KnowiiEventState $state) {
    // The rule of the host reads the groups of the space
    $insiders = AccessGroup::query()->create(['community_id' => $this->c['community']->id, 'name' => 'Insiders']);
    inGroup($insiders, $this->c['host']);
    $this->space->accessGroups()->attach($insiders);
    $this->space->update(['visibility' => $visibility]);
    $this->event->update(['state' => $state]);
    $update = function (): array {
        $event = $this->event->fresh();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $people = ReplayChanged::for($event)->userCuids;
        DB::disableQueryLog();

        return [$people, count(DB::getQueryLog())];
    };
    [$withOne, $queries] = $update();
    expect($withOne)->toEqualCanonicalizing([$this->c['owner']->cuid, $this->c['admin']->cuid, $this->c['host']->cuid]);

    $more = User::factory()->withUserProfile()->count(2)->create();
    $this->c['community']->users()->attach($more->modelKeys(), ['role' => KnowiiCommunityMemberRole::Admin]);

    [$withThree, $sameQueries] = $update();
    expect($withThree)->toEqualCanonicalizing([...$withOne, ...$more->pluck('cuid')->all()])
        ->and($sameQueries)->toBe($queries);

    // An admin who hosts the event gets it once
    $this->event->update(['host_id' => $more[0]->id]);
    expect($update()[0])->toEqualCanonicalizing([$this->c['owner']->cuid, $this->c['admin']->cuid, ...$more->pluck('cuid')->all()]);
})->with([KnowiiSpaceVisibility::Public, KnowiiSpaceVisibility::Members, KnowiiSpaceVisibility::Groups])->with([KnowiiEventState::Published, KnowiiEventState::Draft]);

test('with three admins, the host adds, changes and removes a replay that is not published', function () {
    $more = User::factory()->withUserProfile()->count(2)->create();
    $this->c['community']->users()->attach($more->modelKeys(), ['role' => KnowiiCommunityMemberRole::Admin]);

    rplCall('PATCH', 'host', ['url' => RPL_LINK, 'published' => false])->assertOk();
    rplCall('PATCH', 'host', ['url' => RPL_YOUTUBE])->assertOk()->assertJsonPath('data.team.url', RPL_YOUTUBE);
    rplCall('DELETE', 'host')->assertSuccessful();

    expect(Replay::query()->count())->toBe(0);
});

test('the update of a cancelled event and of a draft goes to the people who run it, and a host who left gets none', function () {
    rplMake('published');
    $this->event->update(['state' => KnowiiEventState::Cancelled]);
    Event::fake([SpaceContentChanged::class, ReplayChanged::class]);
    app(SavesReplays::class)->save($this->c['owner'], $this->event->fresh(), ['published' => false]);
    Event::assertDispatchedTimes(ReplayChanged::class, 1);

    // Published for the members of a published event, and nobody but these people knows that the draft exists
    $this->event->replay()->update(['published_at' => now()]);
    $this->event->update(['state' => KnowiiEventState::Draft]);
    $this->c['community']->users()->detach($this->c['host']);
    Event::fake([SpaceContentChanged::class, ReplayChanged::class]);
    app(RemovesReplays::class)->remove($this->c['owner'], $this->event->fresh());
    $update = Event::dispatched(ReplayChanged::class)->sole()[0];
    expect($update->userCuids)->toEqualCanonicalizing([$this->c['owner']->cuid, $this->c['admin']->cuid]);
    Event::assertNotDispatched(SpaceContentChanged::class);
});

test('the page that changed the replay does not get its own update back', function () {
    Event::fake([ReplayChanged::class]);
    $this->withHeaders(['X-Socket-ID' => '1234.5678']);
    rplCall('PATCH', 'host', ['url' => RPL_LINK, 'published' => false])->assertOk();

    expect(Event::dispatched(ReplayChanged::class)->sole()[0]->socket)->toBe('1234.5678');
});

test('a link of one of the two video hosts has its player, for the members once it is published', function () {
    rplCall('PATCH', 'host', ['url' => RPL_YOUTUBE, 'published' => false])->assertOk()->assertJsonPath('data.video', null)->assertJsonPath('data.team.video.url', RPL_YOUTUBE);
    rplCall('GET', 'member')->assertOk()->assertJsonPath('data.team', null)->assertJsonPath('data.video', null);

    rplCall('PATCH', 'host', ['published' => true])->assertOk();
    rplCall('GET', 'member')->assertOk()->assertJsonPath('data.team', null)->assertJsonPath('data.video.url', RPL_YOUTUBE)->assertJsonPath('data.url', RPL_YOUTUBE);
});

test('a planned replay is not available from 7 days after the end on, to the second', function (int $seconds, string $state) {
    $end = $this->event->ends_at;
    $this->travelTo($end->addDays(7)->addSeconds($seconds));

    $answer = rplCall('GET', 'member')->assertOk()->assertJsonPath('data.state', $state);

    expect($answer->json('data.planned_until'))->toBe($state === 'planned' ? '2026-11-10T10:00:00.000000Z' : null);
})->with(['one second before' => [-1, 'planned'], 'the moment' => [0, 'unavailable'], 'one second after' => [1, 'unavailable']]);

// What each change does
// ---------------------------------------------------------------------------------------------------------------------

test('a link, a publication and "there is no replay" need a published event that is over', function (string $state, array $input) {
    $factory = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host']);
    $event = match ($state) {
        'future' => $factory->create(),
        'now' => $factory->create(['starts_at' => now()->subMinutes(30), 'ends_at' => now()->addMinutes(30)]),
        'cancelled' => $factory->past()->cancelled()->create(),
        'draft' => $factory->past()->draft()->create(),
    };
    $row = isset($input['published']) ? rplMake('not published', $event) : null;

    rplCall('PATCH', 'host', $input, $event)->assertStatus(400)->assertJsonPath('errors.'.array_key_first($input).'.0', RPL_TOO_EARLY);

    expect(Replay::query()->first()?->published_at)->toBeNull()->and(Replay::query()->count())->toBe($row === null ? 0 : 1);
})->with(['future', 'now', 'cancelled', 'draft'])->with(['a link' => [['url' => RPL_LINK]], 'a publication' => [['published' => true]], 'no replay' => [['state' => 'none']]]);

test('a cancelled event gives no replay to its readers, the people who run it keep it, and it is back with the event', function (string $case, string $state) {
    rplMake($case);
    $before = rplCall('GET', 'member')->assertOk()->assertJsonPath('data.state', $state)->json('data');
    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'cancelled']);

    rplCall('GET', 'member')->assertOk()->assertJsonPath('data', ['state' => 'absent', 'source' => null, 'url' => null, 'video' => null, 'film' => null, 'published_at' => null, 'planned_until' => null, 'mine' => null, 'team' => null]);
    rplCall('GET', 'host')->assertOk()->assertJsonPath('data.state', 'absent')->assertJsonPath('data.url', null)
        ->assertJsonPath('data.team.url', $case === 'published' || $case === 'not published' ? RPL_LINK : null);

    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'published']);
    expect(rplCall('GET', 'member')->assertOk()->json('data'))->toBe($before);
})->with([['published', 'published'], ['not published', 'planned'], ['no replay', 'unavailable'], ['nothing', 'planned']]);

test('a replay is taken back and removed at any time, also on an event that was cancelled later', function () {
    rplMake('published');
    $this->event->update(['state' => 'cancelled']);

    rplCall('PATCH', 'host', ['published' => false])->assertOk()->assertJsonPath('data.state', 'absent');
    rplCall('DELETE', 'host')->assertNoContent();
    rplCall('DELETE', 'host')->assertNoContent();
    expect(Replay::query()->count())->toBe(0);
});

test('a change of a link keeps it as it is, published or not', function (string $case, bool $isPublished) {
    $before = rplMake($case);

    rplCall('PATCH', 'host', ['url' => RPL_YOUTUBE])->assertOk();

    $replay = Replay::query()->sole();
    expect($replay->id)->toBe($before->id)
        ->and($replay->url)->toBe(RPL_YOUTUBE)
        ->and($replay->published_at?->toJSON())->toBe($before->published_at?->toJSON())
        ->and($replay->published_at !== null)->toBe($isPublished);
})->with([['published', true], ['not published', false]]);

test('a link takes the place of "there is no replay", which takes the place of nothing', function () {
    rplMake('no replay');
    rplCall('PATCH', 'host', ['url' => RPL_LINK])->assertOk()->assertJsonPath('data.state', 'published');

    rplCall('PATCH', 'host', ['state' => 'none'])->assertStatus(422)->assertJsonPath('message', 'Remove the replay first.');
    rplCall('PATCH', 'host', ['published' => false])->assertOk();
    rplCall('PATCH', 'host', ['state' => 'none'])->assertStatus(422)->assertJsonPath('message', 'Remove the replay first.');
    expect(Replay::query()->sole()->url)->toBe(RPL_LINK);
});

test('a link does not take the place of a film', function () {
    Replay::factory()->of($this->event)->film()->create();

    rplCall('PATCH', 'host', ['url' => RPL_LINK])->assertStatus(422)->assertJsonPath('message', 'Remove the replay first.');
    expect(Replay::query()->sole()->source)->toBe(KnowiiReplaySource::Recording);
});

test('a film that is not ready is not published', function (KnowiiReplayState $state) {
    Replay::factory()->of($this->event)->film()->unpublished()->create(['state' => $state]);

    rplCall('PATCH', 'host', ['published' => true])->assertStatus(400)->assertJsonPath('errors.published.0', 'Publish the replay once its film is ready.');

    expect(Replay::query()->sole())->state->toBe($state)->published_at->toBeNull();
    rplCall('GET', 'host')->assertOk()->assertJsonPath('data.team.state', $state->value)->assertJsonPath('data.team.film', null);
    expect(rplCall('GET', 'member')->assertOk()->json('data.state'))->not->toBe('published');
})->with([KnowiiReplayState::Uploading, KnowiiReplayState::Waiting, KnowiiReplayState::Making, KnowiiReplayState::Failed]);

test('a film is read, published, taken back and deleted, and only the people who run the event read its size (#1937)', function () {
    Storage::fake('replays');
    $film = StorageFiles::film($this->event, more: ['published_at' => null, 'published_by_id' => null]);
    $url = '/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_FILM, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid, ApiRoutes::PARAM_EVENT => $this->event->cuid]).'?film='.FilmResponse::version($film);
    rplCall('GET', 'host')->assertOk()->assertJsonPath('data.film', null)->assertJsonPath('data.team.url', null)
        ->assertJsonPath('data.team.film', ['url' => $url, 'download_url' => $url.'&download=1', 'duration_ms' => 3_600_000, 'size_bytes' => 30 * 1024]);
    rplCall('GET', 'member')->assertOk()->assertJsonPath('data.film', null)->assertJsonPath('data.team', null);

    Event::fake([SpaceContentChanged::class]);
    rplCall('PATCH', 'host', ['published' => true])->assertOk()->assertJsonPath('data.source', 'recording')->assertJsonPath('data.film', ['url' => $url, 'duration_ms' => 3_600_000]);
    rplCall('GET', 'member')->assertOk()->assertJsonPath('data.state', 'published')->assertJsonPath('data.film', ['url' => $url, 'duration_ms' => 3_600_000])->assertJsonPath('data.team', null);
    $this->get($url)->assertOk();
    Event::assertDispatchedTimes(SpaceContentChanged::class, 1);

    rplCall('PATCH', 'host', ['published' => false])->assertOk()->assertJsonPath('data.film', null)->assertJsonPath('data.team.film.url', $url);
    Storage::disk('replays')->assertExists((string) $film->path);
    rplCall('DELETE', 'host')->assertNoContent();
    Storage::disk('replays')->assertMissing((string) $film->path);
});

test('a publication needs a link, and to take back what is not there changes nothing', function (string $case) {
    rplMake($case);

    rplCall('PATCH', 'host', ['published' => true])->assertStatus(400)->assertJsonPath('errors.url.0', 'Add the link of the replay first.');
    rplCall('PATCH', 'host', ['published' => false])->assertOk()->assertJsonPath('data.team.state', $case === 'nothing' ? null : 'none');
    rplCall('PATCH', 'host', [])->assertOk();
    expect(Replay::query()->count())->toBe($case === 'nothing' ? 0 : 1);
})->with(['nothing', 'no replay']);

test('the fields are checked', function (array $input, string $field) {
    rplCall('PATCH', 'host', $input)->assertStatus(400)->assertJsonValidationErrors([$field]);
    expect(Replay::query()->count())->toBe(0);
})->with([
    'another scheme' => [['url' => 'ftp://example.com/recording'], 'url'],
    'not an address' => [['url' => 'the recording'], 'url'],
    'an empty link' => [['url' => ''], 'url'],
    'too long' => [['url' => 'https://example.com/'.str_repeat('a', 2030)], 'url'],
    'not yes or no' => [['published' => 'later'], 'published'],
    'a state of a film' => [['state' => 'ready'], 'state'],
    '"there is no replay" with a link' => [['state' => 'none', 'url' => RPL_LINK], 'state'],
    '"there is no replay" with a publication' => [['state' => 'none', 'published' => true], 'state'],
]);

test('the change is decided from the locked row of the event, not from the model of the caller', function () {
    $stale = EventModel::query()->findOrFail($this->event->id);
    expect($stale->replay)->toBeNull();
    // Another request added a link after the caller read the event
    rplMake('not published');
    $statements = [];
    DB::listen(function ($query) use (&$statements) {
        $statements[] = strtolower($query->sql);
    });

    expect(fn () => app(SavesReplays::class)->save($this->c['host'], $stale, ['state' => 'none']))->toThrow(BusinessException::class, 'Remove the replay first.');
    app(SavesReplays::class)->save($this->c['host'], $stale, ['url' => RPL_YOUTUBE]);
    expect(Replay::query()->sole()->published_at)->toBeNull()
        ->and($stale->replay?->url)->toBe(RPL_YOUTUBE)
        ->and(collect($statements)->contains(fn (string $sql) => preg_match('/from "events" where .* for update$/', $sql) === 1))->toBeTrue();

    EventModel::query()->whereKey($this->event->id)->update(['state' => 'cancelled']);
    expect(fn () => app(SavesReplays::class)->save($this->c['host'], $stale, ['published' => true]))->toThrow(ValidationException::class, RPL_TOO_EARLY);
});

// The version that the person saw
// ---------------------------------------------------------------------------------------------------------------------

const RPL_ACTS = [
    '"Publish" of a link' => ['PATCH', ['url' => RPL_YOUTUBE, 'published' => true]],
    '"Publish"' => ['PATCH', ['published' => true]],
    '"Take back"' => ['PATCH', ['published' => false]],
    '"Change the link"' => ['PATCH', ['url' => RPL_YOUTUBE]],
    '"There will be no replay"' => ['PATCH', ['state' => 'none']],
    '"Remove" and "Undo"' => ['DELETE', []],
];

test('an act on another replay than the one that the person saw changes nothing, and says what is there now', function (string $method, array $input, string $now, string $words) {
    // The person sees each of the other cases, and somebody else makes the one of now
    foreach (array_diff(RPL_CASES, [$now]) as $seen) {
        Replay::query()->delete();
        rplMake($seen);
        $version = rplCall('GET', 'admin')->assertOk()->json('data.team.version');
        Replay::query()->delete();
        $before = rplMake($now)?->fresh()?->getAttributes();

        $answer = rplCall($method, 'admin', [...$input, 'expected_version' => $version])->assertConflict()
            ->assertJsonPath('message', 'The replay was changed in another place, and nothing was saved. '.$words);

        expect($answer->json('data'))->toBe($current = rplCall('GET', 'admin')->assertOk()->json('data'))
            ->and($current['team']['version'])->not->toBe($version)
            ->and(Replay::query()->first()?->getAttributes())->toBe($before);
    }
    Event::assertNotDispatched(SpaceContentChanged::class);
    expect($this->event->fresh()->replay_notified_at)->toBeNull();
})->with(RPL_ACTS)->with([
    'nothing' => ['nothing', 'There is no replay yet.'],
    'published' => ['published', 'It is published now.'],
    'not published' => ['not published', 'It is not published now.'],
    'no replay' => ['no replay', 'It says now that there will be no replay.'],
]);

test('another link, another film, and a film in the place of a link, are another replay', function (string $case, Closure $change) {
    $replay = Replay::factory()->of($this->event);
    $replay = $case === 'link' ? $replay->create(['url' => RPL_LINK]) : $replay->film()->create(['path' => 'films/first.mp4']);
    $version = rplCall('GET', 'host')->json('data.team.version');
    $change($replay);

    rplCall('DELETE', 'host', ['expected_version' => $version])->assertConflict();
    expect(Replay::query()->count())->toBe(1);
})->with([
    'another link' => ['link', fn (Replay $replay) => $replay->update(['url' => RPL_YOUTUBE])],
    'another film' => ['film', fn (Replay $replay) => $replay->update(['path' => 'films/second.mp4'])],
    'the same film from another source' => ['film', fn (Replay $replay) => $replay->update(['source' => KnowiiReplaySource::File])],
    'a film in its place' => ['link', static function (Replay $replay): void {
        $replay->delete();
        Replay::factory()->of($replay->event)->film()->create();
    }],
]);

test('each act passes with the version that the person saw, one after the other', function () {
    $version = fn (): string => rplCall('GET', 'host')->assertOk()->json('data.team.version');

    $answer = rplCall('PATCH', 'host', ['state' => 'none', 'expected_version' => $version()])->assertOk();
    // The answer of a change holds the version of the next one, and the read of the event the same
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid, ApiRoutes::PARAM_EVENT => $this->event->cuid]);
    expect($answer->json('data.team.version'))->toBe($version())
        ->and($this->getJson($path)->assertOk()->json('data.replay.team.version'))->toBe($version());
    rplCall('DELETE', 'host', ['expected_version' => $version()])->assertNoContent();
    rplCall('PATCH', 'host', ['url' => RPL_LINK, 'expected_version' => $version()])->assertOk()->assertJsonPath('data.state', 'published');
    rplCall('PATCH', 'host', ['published' => false, 'expected_version' => $version()])->assertOk();
    rplCall('PATCH', 'host', ['url' => RPL_YOUTUBE, 'expected_version' => $version()])->assertOk();
    rplCall('PATCH', 'host', ['published' => true, 'expected_version' => $version()])->assertOk()->assertJsonPath('data.url', RPL_YOUTUBE);
    rplCall('DELETE', 'host', ['expected_version' => $version()])->assertNoContent();

    expect(Replay::query()->count())->toBe(0);
});

test('the version is in the address of a removal, and a wrong one is a field error', function () {
    rplMake('published');
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid, ApiRoutes::PARAM_EVENT => $this->event->cuid]);
    $this->actingAs($this->c['host']);

    $this->deleteJson($path.'?expected_version=another')->assertConflict();
    foreach (['DELETE' => [], 'PATCH' => ['published' => false]] as $method => $input) {
        foreach ([null, ['a'], str_repeat('a', 65)] as $wrong) {
            rplCall($method, 'host', [...$input, 'expected_version' => $wrong])->assertStatus(400)->assertJsonValidationErrors(['expected_version']);
        }
    }
    expect(Replay::query()->sole()->published_at)->not->toBeNull();

    $this->actingAs($this->c['host'])->deleteJson($path.'?expected_version='.$this->event->fresh()->replayVersion())->assertNoContent();
});

test('the version is compared under the lock of the event', function () {
    $stale = EventModel::query()->with('replay')->findOrFail($this->event->id);
    $version = $stale->replayVersion();
    // Another request publishes a link after the caller read the event
    rplMake('published');

    expect(fn () => app(RemovesReplays::class)->remove($this->c['host'], $stale, ['expected_version' => $version]))->toThrow(ConflictException::class, 'It is published now.');
    expect(Replay::query()->count())->toBe(1);
});

test('the refusal holds the replay and the event of now, not the ones that the request loaded', function (string $method, string $contract) {
    // Another request publishes a link, and tells the members, after this one read the event
    $refuse = function (User $user, EventModel $event): never {
        $event->load('replay');
        rplMake('published');
        DB::table('events')->where('id', $event->id)->update(['replay_notified_at' => now()]);
        throw new ConflictException('Another one is there.');
    };
    $this->mock($contract)->shouldReceive($method === 'DELETE' ? 'remove' : 'save')->once()->andReturnUsing($refuse);

    rplCall($method, 'host', ['published' => false])->assertConflict()
        ->assertJsonPath('data.state', 'published')
        ->assertJsonPath('data.team.url', RPL_LINK)
        ->assertJsonPath('data.team.members_told', true)
        ->assertJsonPath('data.team.version', $this->event->fresh()->replayVersion());
})->with([['PATCH', SavesReplays::class], ['DELETE', RemovesReplays::class]]);

test('the first publication does not move the date of the event', function () {
    $changedAt = $this->event->fresh()->updated_at;
    $this->travel(1)->minutes();

    rplCall('PATCH', 'host', ['url' => RPL_LINK])->assertOk();

    expect($this->event->fresh())->updated_at->equalTo($changedAt)->toBeTrue()->replay_notified_at->not->toBeNull();
});

// The lines of the members who answered (#1482)
// ---------------------------------------------------------------------------------------------------------------------

test('the members who answered are told at the first publication, once, and not before', function () {
    $this->space->update(['visibility' => KnowiiSpaceVisibility::Members]);
    EventAnswer::factory()->to($this->event)->of($this->c['member'])->replay()->create();
    EventAnswer::factory()->to($this->event)->of($this->c['moderator'])->yes()->create();
    $kinds = fn (): array => Notification::query()->orderBy('kind')->pluck('kind')->map(static fn ($kind) => $kind->value)->all();

    rplCall('PATCH', 'host', ['url' => RPL_LINK, 'published' => false])->assertOk()->assertJsonPath('data.team.members_told', false);
    expect($kinds())->toBe([])->and($this->event->fresh()->replay_notified_at)->toBeNull();

    rplCall('PATCH', 'host', ['published' => true])->assertOk()->assertJsonPath('data.team.members_told', true);
    expect($kinds())->toBe(['event_replay', 'event_replay_yes']);

    Notification::query()->delete();
    rplCall('PATCH', 'host', ['published' => false])->assertOk();
    rplCall('PATCH', 'host', ['published' => true])->assertOk();
    rplCall('DELETE', 'host')->assertNoContent();
    rplCall('PATCH', 'host', ['url' => RPL_LINK])->assertOk();
    expect($kinds())->toBe([]);
});

test('"there is no replay" tells nobody, and a replay after it is told', function () {
    EventAnswer::factory()->to($this->event)->of($this->c['member'])->replay()->create();

    rplCall('PATCH', 'host', ['state' => 'none'])->assertOk();
    expect(Notification::query()->count())->toBe(0);
    rplCall('PATCH', 'host', ['url' => RPL_LINK])->assertOk();
    expect(Notification::query()->count())->toBe(1);
});

test('the state of the row is never one of a film for a link', function () {
    rplCall('PATCH', 'host', ['url' => RPL_LINK])->assertOk();

    expect(Replay::query()->sole())->state->toBe(KnowiiReplayState::Ready)->disk->toBeNull()->path->toBeNull()->size_bytes->toBeNull();
});

test('another film in a replay that is published reaches the people who have the page open (#1937)', function () {
    Storage::fake('replays');
    $film = StorageFiles::film($this->event);
    Event::fake([SpaceContentChanged::class]);

    ReplayChange::of($this->c['owner'], $this->event, null, static fn () => $film->update(['path' => str_replace('.mp4', 'b.mp4', (string) $film->path)]));
    Event::assertDispatchedTimes(SpaceContentChanged::class, 1);
    ReplayChange::of($this->c['owner'], $this->event, null, static fn () => null);
    Event::assertDispatchedTimes(SpaceContentChanged::class, 1);
});
