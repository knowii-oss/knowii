<?php

use App\Actions\Events\CreateEvent;
use App\ApiRoutes;
use App\Contracts\Events\CreatesEvents;
use App\Contracts\Events\SetsEventStates;
use App\Contracts\Events\UpdatesEvents;
use App\Contracts\Rooms\RunsRooms;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiEventAnswer;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiRoomEndReason;
use App\Exceptions\PlanRefusalException;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Event as EventModel;
use App\Models\EventAnswer;
use App\Models\RoomSession;
use App\Models\Space;
use App\Models\User;
use App\Support\Rooms\RoomSessions;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The live rooms and the plan of the community (#1910, ADR 0090). The plan is asked when an event gets a room, when it gets a place in the
 * calendar of the rooms that it did not have, and when a new session opens. What is there stays: the event with its room, its answers, and
 * a session that is open. The plans are the ones of plansConfigured(): Birch has the programs only, and Oak is the smallest one with live rooms.
 */

beforeEach(function () {
    roomsSetUp($this);
    // More than one event can take place at the same time: the calendar of the rooms has tests of its own
    config()->set('rooms.max_sessions', 5);
    $this->community = $this->c['community'];
    plansConfigured();
    // Programs, and no live rooms: a gate that asks for another feature goes wrong here
    roomPlan('birch');
});

const ROOM_OAK = "\u{2068}Oak\u{2069}";
const ROOM_CLOSED_OWNER = 'Live rooms are in the plan '.ROOM_OAK.'. Choose an address or a place, or see the plans.';
const ROOM_CLOSED_OTHERS = 'This community has no live rooms at the moment. Choose an address or a place, or ask the owner or an admin.';
const ROOM_CANNOT_OPEN_OWNER = 'The room of this event cannot open: live rooms are in the plan '.ROOM_OAK.'. Choose an address or a place, so that people know where to go.';
const ROOM_CANNOT_OPEN_HOST = 'The room of this event cannot open: this community has no live rooms at the moment. Choose an address or a place, or ask the owner or an admin.';
const ROOM_CANNOT_OPEN_MEMBER = 'The room cannot open at the moment. The host can choose another place for this event.';

function roomPlan(?string $plan, ?string $kept = null): void
{
    DB::table('communities')->update(['plan_key' => $plan, 'kept_plan_key' => $kept, 'plan_lost_on' => $kept === null ? null : '2026-11-01']);
}

/**
 * A call of the events of the space: with a session, or with a token that has these abilities
 *
 * @param  array<string, mixed>  $input
 * @param  list<string>|null  $abilities
 */
function roomPlanCall(string $reader, string $method, string $path, array $input = [], ?array $abilities = null): TestResponse
{
    app('auth')->forgetGuards();
    $person = User::query()->findOrFail(test()->c[$reader]->id);
    $abilities === null ? test()->actingAs($person, 'web') : Sanctum::actingAs($person, $abilities);

    return test()->json($method, ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENTS, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid, ApiRoutes::PARAM_SPACE => test()->space->cuid]).$path, $input);
}

/**
 * An event of the host in a live room, that starts after this many hours and lasts one
 *
 * @param  array<string, mixed>  $more
 */
function roomPlanEvent(KnowiiEventState $state, int $hours = 24, array $more = []): EventModel
{
    return EventModel::factory()->inSpace(test()->space)->hostedBy(test()->c['host'])->withRoom()
        ->create(['state' => $state, 'starts_at' => now()->addHours($hours), 'ends_at' => now()->addHours($hours + 1), ...$more]);
}

/**
 * The times of an event that ended five minutes ago: its place in the calendar of the rooms lasts five minutes more
 *
 * @return array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}
 */
function roomPlanJustOver(): array
{
    return ['starts_at' => CarbonImmutable::now()->subMinutes(65), 'ends_at' => CarbonImmutable::now()->subMinutes(5)];
}

/**
 * @return array{starts_at: string, ends_at: string, time_zone: string}
 */
function roomPlanTimes(int $hours): array
{
    return ['starts_at' => now()->addHours($hours)->toIso8601String(), 'ends_at' => now()->addHours($hours + 1)->toIso8601String(), 'time_zone' => 'UTC'];
}

/**
 * @return array<string, mixed>
 */
function roomPlanNew(): array
{
    return ['title' => 'Office hour', ...roomPlanTimes(30), 'has_room' => true];
}

/**
 * The properties of a page for this person
 *
 * @param  array<string, string>  $more
 * @return array<string, mixed>
 */
function roomPlanPage(string $reader, string $route, array $more = []): array
{
    app('auth')->forgetGuards();

    return test()->actingAs(User::query()->findOrFail(test()->c[$reader]->id), 'web')
        ->get(route($route, ['communitySlug' => test()->community->slug, 'spaceSlug' => test()->space->slug, ...$more]), ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
        ->assertOk()->json('props');
}

// ---------------------------------------------------------------------------------------------------------------------
// Who is refused, and with which words
// ---------------------------------------------------------------------------------------------------------------------

test('each reader gets the refusal in their words, at the field of the room too', function (string $reader, ?array $abilities, bool $readsThePlan) {
    $draft = roomPlanEvent(KnowiiEventState::Draft);
    $without = roomPlanEvent(KnowiiEventState::Published, 24, ['has_room' => false]);
    $metadata = $readsThePlan
        ? ['reason' => 'plan_required', 'feature' => 'rooms', 'plan' => 'oak', 'plan_url' => route('communities.plan', ['communitySlug' => $this->community->slug])]
        : ['reason' => 'not_available'];
    $words = $readsThePlan ? ROOM_CLOSED_OWNER : ROOM_CLOSED_OTHERS;

    foreach ([
        ['POST', '', roomPlanNew()],
        ['POST', '', [...roomPlanNew(), 'state' => 'published']],
        ['PATCH', "/{$without->cuid}", ['has_room' => true]],
        ['PUT', "/{$draft->cuid}/state", ['state' => 'published']],
    ] as [$method, $path, $input]) {
        roomPlanCall($reader, $method, $path, $input, $abilities)->assertForbidden()
            ->assertJsonPath('category', 'business')->assertJsonPath('type', 'authorizationIssue')
            ->assertJsonPath('message', $words)->assertJsonPath('errors', ['has_room' => [$words]])->assertJsonPath('metadata', $metadata);
    }
    expect($draft->refresh()->state)->toBe(KnowiiEventState::Draft)->and($draft->sequence)->toBe(0)->and($without->refresh()->has_room)->toBeFalse()
        ->and(EventModel::query()->count())->toBe(3);
})->with([
    'the owner' => ['owner', null, true],
    'an admin' => ['admin', null, true],
    'the host, whose role is member' => ['host', null, false],
    'the owner, with a token that reads the community' => ['owner', ['events:write', 'events:read', 'communities:read'], true],
    'the owner, with a token that does not' => ['owner', ['events:write', 'events:read'], false],
]);

test('a room that cannot open says why to the people who can open it', function (string $reader, ?array $abilities, bool $readsThePlan) {
    app('auth')->forgetGuards();
    $person = User::query()->findOrFail($this->c[$reader]->id);
    $abilities === null ? $this->actingAs($person, 'web') : Sanctum::actingAs($person, $abilities);
    $this->postJson('/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM, [
        ApiRoutes::PARAM_COMMUNITY => $this->community->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid, ApiRoutes::PARAM_EVENT => $this->event->cuid,
    ]).'/sessions')->assertForbidden()
        ->assertJsonPath('message', $readsThePlan ? ROOM_CANNOT_OPEN_OWNER : ROOM_CANNOT_OPEN_HOST)
        ->assertJsonPath('metadata.reason', $readsThePlan ? 'plan_required' : 'not_available')
        ->assertJsonPath('metadata.plan', $readsThePlan ? 'oak' : null)
        // The button has no field
        ->assertJsonPath('errors', []);
    expect(RoomSession::query()->exists())->toBeFalse()->and($this->media->calls)->toBe([]);
})->with([
    'the owner' => ['owner', null, true],
    'an admin' => ['admin', null, true],
    'the host' => ['host', null, false],
    'the owner, with a token that does not read the community' => ['owner', ['rooms:run'], false],
]);

test('a token that does not read the community gets no plan in the answer of the room', function () {
    $url = route('communities.plan', ['communitySlug' => $this->community->slug]);
    foreach ([[['events:read'], ['message' => ROOM_CANNOT_OPEN_HOST]], [['events:read', 'communities:read'], ['message' => ROOM_CANNOT_OPEN_OWNER, 'plan_url' => $url]]] as [$abilities, $notice]) {
        roomPlanCall('owner', 'GET', "/{$this->event->cuid}/room", [], $abilities)->assertOk()->assertJsonPath('data.cannot_open', $notice);
    }
});

test('without a plan that has live rooms, the words say who can help, and no page can', function () {
    config()->set('plans.plans', array_map(static fn (array $plan): array => [...$plan, 'features' => []], config()->array('plans.plans')));
    foreach ([
        'owner' => ['No plan of this site has live rooms. Choose an address or a place, or write to the team of this site.', 'The room of this event cannot open: no plan of this site has live rooms. Choose an address or a place, so that people know where to go.'],
        'admin' => ['No plan of this site has live rooms. Choose an address or a place, or ask the owner to write to the team of this site.', 'The room of this event cannot open: no plan of this site has live rooms. Choose an address or a place, so that people know where to go.'],
        'host' => [ROOM_CLOSED_OTHERS, ROOM_CANNOT_OPEN_HOST],
    ] as $reader => [$words, $opening]) {
        $metadata = $reader === 'host' ? ['reason' => 'not_available'] : ['reason' => 'plan_required', 'feature' => 'rooms', 'plan' => null];
        roomPlanCall($reader, 'POST', '', roomPlanNew())->assertForbidden()->assertJsonPath('message', $words)->assertJsonPath('metadata', $metadata);
        roomCall('POST', '/sessions', $reader)->assertForbidden()->assertJsonPath('message', $opening)->assertJsonPath('metadata', $metadata);
        roomCall('GET', '', $reader)->assertOk()->assertJsonPath('data.cannot_open', ['message' => $opening]);
    }
});

test('a personal community has no live rooms, and its words send nobody to an owner', function () {
    $this->community->update(['visibility' => KnowiiCommunityVisibility::Personal]);
    $words = 'A personal community has no live rooms on this site. Choose an address or a place.';
    roomPlanCall('owner', 'POST', '', roomPlanNew())->assertForbidden()->assertJsonPath('message', $words)->assertJsonPath('metadata', ['reason' => 'not_available']);
    roomCall('POST', '/sessions', 'owner')->assertForbidden()
        ->assertJsonPath('message', 'The room of this event cannot open: a personal community has no live rooms on this site. Choose an address or a place.');

    // Nobody can change this plan, so the form of a new event says nothing about a room
    $this->withoutVite();
    expect(roomPlanPage('owner', 'events.create'))->not->toHaveKey('closed_gates')->toHaveKey('rooms', null)
        ->and(roomPlanPage('owner', 'events.edit', ['eventSlug' => $this->event->slug])['closed_gates'])->toBe(['rooms' => ['message' => $words]]);
});

test('the right of the person comes first: who may not do it gets the answer of today', function () {
    $draft = roomPlanEvent(KnowiiEventState::Draft);
    $without = roomPlanEvent(KnowiiEventState::Published, 24, ['has_room' => false]);
    $over = roomPlanEvent(KnowiiEventState::Published, -30);
    $managers = Space::factory()->inGroup($this->group)->create(['type' => 'events', 'visibility' => 'members', 'posting_policy' => 'moderators']);
    $answers = function () use ($draft, $without, $over, $managers): array {
        $given = [];
        foreach (['member', 'moderator', 'outsider'] as $reader) {
            foreach ([
                ['PUT', "/{$draft->cuid}/state", ['state' => 'published']], ['PATCH', "/{$without->cuid}", ['has_room' => true]], ['PATCH', "/{$over->cuid}", roomPlanTimes(30)],
            ] as [$method, $path, $input]) {
                $answer = roomPlanCall($reader, $method, $path, $input);
                $given[] = [$answer->status(), $answer->getContent()];
            }
            $answer = roomCall('POST', '/sessions', $reader);
            $given[] = [$answer->status(), $answer->getContent()];
        }
        // A host gives the event to nobody, also not with a room
        $answer = roomPlanCall('host', 'PATCH', "/{$without->cuid}", ['has_room' => true, 'host_cuid' => $this->c['member']->cuid]);
        $given[] = [$answer->status(), $answer->getContent()];
        app('auth')->forgetGuards();
        $answer = $this->actingAs(User::query()->findOrFail($this->c['member']->id), 'web')
            ->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENTS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid, ApiRoutes::PARAM_SPACE => $managers->cuid]), roomPlanNew());

        return [...$given, [$answer->status(), $answer->getContent()]];
    };

    $refused = $answers();
    config()->set('plans', null);
    expect($refused)->toBe($answers())->and(array_unique(array_column($refused, 0)))->each->toBeIn([400, 403, 404])
        ->and(implode(' ', array_column($refused, 1)))->not->toContain('live rooms');
});

test('who may not name another host, or tell the members at once, reads that and not the plan', function () {
    roomPlanCall('member', 'POST', '', [...roomPlanNew(), 'host_cuid' => $this->c['other']->cuid])->assertBadRequest()
        ->assertJsonPath('errors.host_cuid.0', CreateEvent::HOST_MANAGERS_ONLY_MESSAGE);
    $draft = roomPlanEvent(KnowiiEventState::Draft);
    foreach ([['POST', '', roomPlanNew()], ['PUT', "/{$draft->cuid}/state", []]] as [$method, $path, $input]) {
        $answer = roomPlanCall('host', $method, $path, [...$input, 'state' => 'published', 'notify_now' => true])->assertForbidden();
        expect($answer->json('metadata.reason'))->toBeNull()->and((string) $answer->getContent())->not->toContain('live rooms');
    }
});

test('the right on the event of now comes before the plan too', function () {
    [$draft, $event] = [roomPlanEvent(KnowiiEventState::Draft)->fresh(), $this->event->fresh()];
    // Another request gives both events to another host after these were read
    DB::table('events')->update(['host_id' => $this->c['other']->id]);
    $host = $this->c['host'];
    foreach ([fn () => app(SetsEventStates::class)->setState($host, $draft, ['state' => 'published']), fn () => app(RunsRooms::class)->open($host, $event)] as $act) {
        try {
            $act();
            $refusal = null;
        } catch (Throwable $exception) {
            $refusal = $exception;
        }
        expect($refusal)->not->toBeNull()->not->toBeInstanceOf(PlanRefusalException::class);
    }
    expect($refusal)->toBeInstanceOf(AuthorizationException::class);
});

test('the plan comes before the number of places and before the time, and not when no plan helps any more', function () {
    $without = roomPlanEvent(KnowiiEventState::Published, 24, ['has_room' => false]);
    roomPlanCall('owner', 'POST', '', [...roomPlanNew(), 'capacity' => 50])->assertForbidden()->assertJsonPath('message', ROOM_CLOSED_OWNER);
    roomPlanCall('owner', 'PATCH', "/{$without->cuid}", ['has_room' => true, 'capacity' => 50])->assertForbidden()->assertJsonPath('message', ROOM_CLOSED_OWNER);

    // Two days before the event; then more than two hours after its end, when the answer is the one of every plan
    $this->travelTo(CarbonImmutable::parse('2026-11-08T09:00:00Z'));
    roomCall('POST', '/sessions', 'owner')->assertForbidden()->assertJsonPath('message', ROOM_CANNOT_OPEN_OWNER);
    $this->travelTo(CarbonImmutable::parse('2026-11-10T12:30:01Z'));
    foreach (['birch', 'oak'] as $plan) {
        roomPlan($plan);
        roomCall('POST', '/sessions', 'owner')->assertUnprocessable()->assertJsonPath('message', RoomSessions::OUTSIDE_THE_TIME_MESSAGE);
    }
});

test('an instance without live rooms says so, whatever the plan is', function () {
    $this->withoutVite();
    config()->set('features.off', ['rooms']);
    foreach (['all', 'acorn'] as $plan) {
        roomPlan($plan);
        roomPlanCall('owner', 'POST', '', roomPlanNew())->assertBadRequest()->assertJsonPath('errors.has_room', [CreateEvent::NO_ROOMS_MESSAGE]);
        // The room of the event is not there, so its new day asks nothing
        roomPlanCall('owner', 'PATCH', '/'.$this->event->cuid, roomPlanTimes(50))->assertOk();
        roomCall('POST', '/sessions', 'owner')->assertNotFound();
        foreach ([['events.create', []], ['events.edit', ['eventSlug' => $this->event->slug]]] as [$route, $more]) {
            $form = roomPlanPage('owner', $route, $more);
            expect($form['rooms'])->toBeNull()->and($form['closed_gates'] ?? null)->toBeNull();
        }
    }
});

test('a plan with the live rooms gives them, and so do the plan of before and an exemption', function (?string $plan, ?string $kept) {
    roomPlan($plan, $kept);
    $draft = roomPlanEvent(KnowiiEventState::Draft);
    $without = roomPlanEvent(KnowiiEventState::Published, 24, ['has_room' => false]);

    roomPlanCall('owner', 'POST', '', [...roomPlanNew(), 'state' => 'published'])->assertCreated()->assertJsonPath('data.has_room', true);
    roomPlanCall('host', 'PUT', "/{$draft->cuid}/state", ['state' => 'published'])->assertOk();
    roomPlanCall('host', 'PATCH', "/{$without->cuid}", ['has_room' => true])->assertOk()->assertJsonPath('data.has_room', true);
    expect(roomCall('GET', '', 'member')->assertOk()->json('data'))->not->toHaveKey('cannot_open')
        ->and(roomOpen()->event_id)->toBe($this->event->id);
})->with(['the plan' => ['oak', null], 'the kept plan' => ['acorn', 'oak'], 'an exemption' => ['all', null], 'nobody settled it yet' => [null, null]]);

// ---------------------------------------------------------------------------------------------------------------------
// What is there stays
// ---------------------------------------------------------------------------------------------------------------------

test('each state of an event: who asks the plan, and who does not', function (string $name, Closure $event, string $method, string $path, Closure $input, bool $asks) {
    $event = $event();
    $before = $event->refresh()->getAttributes();
    $answer = roomPlanCall('host', $method, str_replace('{event}', $event->cuid, $path), $input($event));

    if ($asks) {
        $answer->assertForbidden()->assertJsonPath('message', ROOM_CLOSED_OTHERS);
        expect($event->refresh()->getAttributes())->toBe($before);
    } else {
        expect($answer->assertSuccessful()->json('data.has_room'))->toBe(! str_contains($name, 'another address'));
    }

    // The same act passes on a plan with live rooms, and without plans
    foreach (['oak', null] as $plan) {
        $plan === null ? config()->set('plans', null) : roomPlan($plan);
        DB::table('events')->where('id', $event->id)->update($before);
        roomPlanCall('host', $method, str_replace('{event}', $event->cuid, $path), $input($event))->assertSuccessful();
    }
})->with([
    ['a draft that is published', fn () => roomPlanEvent(KnowiiEventState::Draft), 'PUT', '/{event}/state', fn () => ['state' => 'published'], true],
    ['a draft that is over', fn () => roomPlanEvent(KnowiiEventState::Draft, -30), 'PUT', '/{event}/state', fn () => ['state' => 'published'], false],
    ['a draft that gets other words', fn () => roomPlanEvent(KnowiiEventState::Draft), 'PATCH', '/{event}', fn () => ['title' => 'Another title', 'has_room' => true], false],
    ['a draft that gets a new time', fn () => roomPlanEvent(KnowiiEventState::Draft), 'PATCH', '/{event}', fn () => roomPlanTimes(50), false],
    ['a cancelled event that comes back', fn () => roomPlanEvent(KnowiiEventState::Cancelled), 'PUT', '/{event}/state', fn () => ['state' => 'published'], true],
    ['a published event that is published again', fn () => roomPlanEvent(KnowiiEventState::Published), 'PUT', '/{event}/state', fn () => ['state' => 'published'], false],
    ['a cancelled event that runs now comes back', fn () => roomPlanEvent(KnowiiEventState::Cancelled, 0), 'PUT', '/{event}/state', fn () => ['state' => 'published'], true],
    ['a cancelled event that is over comes back for its replay', fn () => roomPlanEvent(KnowiiEventState::Cancelled, -30), 'PUT', '/{event}/state', fn () => ['state' => 'published'], false],
    ['a cancelled event that ended five minutes ago comes back for its replay', fn () => roomPlanEvent(KnowiiEventState::Cancelled, 24, roomPlanJustOver()), 'PUT', '/{event}/state', fn () => ['state' => 'published'], false],
    ['a draft that ended five minutes ago', fn () => roomPlanEvent(KnowiiEventState::Draft, 24, roomPlanJustOver()), 'PUT', '/{event}/state', fn () => ['state' => 'published'], false],
    ['a cancelled event that gets a new time', fn () => roomPlanEvent(KnowiiEventState::Cancelled), 'PATCH', '/{event}', fn () => roomPlanTimes(50), false],
    ['an event that gets other words', fn () => roomPlanEvent(KnowiiEventState::Published), 'PATCH', '/{event}', fn () => ['title' => 'Another title', 'place' => 'Online', 'has_room' => true, 'capacity' => 5, 'location_visibility' => 'going'], false],
    ['an event that is still to come moves', fn () => roomPlanEvent(KnowiiEventState::Published), 'PATCH', '/{event}', fn () => roomPlanTimes(50), false],
    ['an event that runs gets a later end', fn () => roomPlanEvent(KnowiiEventState::Published, 0), 'PATCH', '/{event}', fn (EventModel $event) => ['starts_at' => $event->starts_at->toIso8601String(), 'ends_at' => $event->ends_at->copy()->addHour()->toIso8601String(), 'time_zone' => 'UTC'], false],
    ['an event that is over moves to a new day', fn () => roomPlanEvent(KnowiiEventState::Published, -30), 'PATCH', '/{event}', fn () => roomPlanTimes(50), true],
    ['an event that ended five minutes ago moves to a new day', fn () => roomPlanEvent(KnowiiEventState::Published, 24, roomPlanJustOver()), 'PATCH', '/{event}', fn () => roomPlanTimes(50), true],
    ['an event that ended five minutes ago gets a later end', fn () => roomPlanEvent(KnowiiEventState::Published, 24, roomPlanJustOver()), 'PATCH', '/{event}', fn (EventModel $event) => ['starts_at' => $event->starts_at->toIso8601String(), 'ends_at' => now()->addMinutes(30)->toIso8601String(), 'time_zone' => 'UTC'], true],
    ['an event that is over gets notes', fn () => roomPlanEvent(KnowiiEventState::Published, -30), 'PATCH', '/{event}', fn () => ['notes' => 'What we said'], false],
    ['an event without a room gets one', fn () => roomPlanEvent(KnowiiEventState::Published, 24, ['has_room' => false]), 'PATCH', '/{event}', fn () => ['has_room' => true], true],
    ['a draft without a room gets one', fn () => roomPlanEvent(KnowiiEventState::Draft, 24, ['has_room' => false]), 'PATCH', '/{event}', fn () => ['has_room' => true], true],
    ['an event that is over gets a later end, and no start', fn () => roomPlanEvent(KnowiiEventState::Published, 24, roomPlanJustOver()), 'PATCH', '/{event}', fn () => ['ends_at' => now()->addHour()->toIso8601String(), 'time_zone' => 'UTC'], true],
    ['an event that is over gets a room', fn () => roomPlanEvent(KnowiiEventState::Published, -30, ['has_room' => false]), 'PATCH', '/{event}', fn () => ['has_room' => true], true],
    ['a cancelled event without a room gets one', fn () => roomPlanEvent(KnowiiEventState::Cancelled, 24, ['has_room' => false]), 'PATCH', '/{event}', fn () => ['has_room' => true], true],
    ['an event goes to another address', fn () => roomPlanEvent(KnowiiEventState::Published), 'PATCH', '/{event}', fn () => ['meeting_url' => 'https://meet.example.com/a'], false],
    ['an event that is over goes to a new day at another address', fn () => roomPlanEvent(KnowiiEventState::Published, -30), 'PATCH', '/{event}', fn () => [...roomPlanTimes(50), 'meeting_url' => 'https://meet.example.com/a'], false],
    ['an event is cancelled', fn () => roomPlanEvent(KnowiiEventState::Published), 'PUT', '/{event}/state', fn () => ['state' => 'cancelled'], false],
    ['an event goes back to draft', fn () => roomPlanEvent(KnowiiEventState::Published), 'PUT', '/{event}/state', fn () => ['state' => 'draft'], false],
]);

test('a copy and its form keep the choice, and only the publication asks', function () {
    $this->withoutVite();
    $copy = roomPlanCall('host', 'POST', '/'.$this->event->cuid.'/duplicate')->assertCreated()->assertJsonPath('data.has_room', true)->assertJsonPath('data.state', 'draft')->json('data');
    $form = roomPlanPage('host', 'events.edit', ['eventSlug' => $copy['slug']]);
    expect($form['rooms'])->not->toBeNull()->and($form['closed_gates'])->toBe(['rooms' => ['message' => ROOM_CLOSED_OTHERS]]);

    roomPlanCall('host', 'PATCH', '/'.$copy['cuid'], ['title' => 'The next one'])->assertOk()->assertJsonPath('data.has_room', true);
    roomPlanCall('host', 'PUT', '/'.$copy['cuid'].'/state', ['state' => 'published'])->assertForbidden();
    // The way out: another address, then the publication
    roomPlanCall('host', 'PATCH', '/'.$copy['cuid'], ['meeting_url' => 'https://meet.example.com/a'])->assertOk();
    roomPlanCall('host', 'PUT', '/'.$copy['cuid'].'/state', ['state' => 'published'])->assertOk()->assertJsonPath('data.state', 'published');
});

test('a time that stays over is a correction, also around the last minutes of the place of the event', function (int $startsAgo, int $endsAgo, int $newStart, int $newEnd) {
    $event = roomPlanEvent(KnowiiEventState::Published, 24, ['starts_at' => now()->subMinutes($startsAgo), 'ends_at' => now()->subMinutes($endsAgo)]);
    roomPlanCall('owner', 'PATCH', "/{$event->cuid}", ['starts_at' => now()->subMinutes($newStart)->toIso8601String(), 'ends_at' => now()->subMinutes($newEnd)->toIso8601String(), 'time_zone' => 'UTC'])
        ->assertOk()->assertJsonPath('data.has_room', true)->assertJsonPath('data.is_past', true);
})->with([
    'an earlier start, five minutes after the end' => [65, 5, 80, 5],
    'a later end that is five minutes ago' => [125, 65, 125, 5],
    'an earlier day, long after' => [1500, 1440, 3000, 2940],
]);

test('a later end while the room is open is no new event, and a new day is one', function () {
    roomPlan('oak');
    $this->travelTo($this->event->starts_at);
    roomOpen();
    roomPlan('birch');
    $starts = $this->event->starts_at->toIso8601String();
    // In the last minutes of the place of the event, and after them: the session is still open
    foreach ([5, 15] as $minutes) {
        $this->travelTo($this->event->refresh()->ends_at->copy()->addMinutes($minutes));
        roomPlanCall('host', 'PATCH', "/{$this->event->cuid}", roomPlanTimes(50))->assertForbidden();
        roomPlanCall('host', 'PATCH', "/{$this->event->cuid}", ['starts_at' => $starts, 'ends_at' => now()->addMinutes(20)->toIso8601String(), 'time_zone' => 'UTC'])
            ->assertOk()->assertJsonPath('data.is_past', false);
    }
    expect(RoomSession::query()->whereNull('ended_at')->count())->toBe(1);
});

test('a new event that is over asks for its room too', function () {
    $input = [...roomPlanNew(), ...roomPlanTimes(-30)];
    roomPlanCall('owner', 'POST', '', $input)->assertForbidden()->assertJsonPath('message', ROOM_CLOSED_OWNER);
    roomPlan('oak');
    roomPlanCall('owner', 'POST', '', $input)->assertCreated()->assertJsonPath('data.has_room', true);
});

test('a later end after the session is a new place in the calendar', function () {
    roomPlan('oak');
    $this->travelTo($this->event->starts_at);
    roomOpen();
    app(RunsRooms::class)->end($this->c['host'], $this->event->fresh());
    roomPlan('birch');
    $this->travelTo($this->event->ends_at->copy()->addMinutes(5));
    roomPlanCall('host', 'PATCH', "/{$this->event->cuid}", ['starts_at' => $this->event->starts_at->toIso8601String(), 'ends_at' => now()->addMinutes(20)->toIso8601String(), 'time_zone' => 'UTC'])
        ->assertForbidden()->assertJsonPath('message', ROOM_CLOSED_OTHERS);
});

test('an event that moves again and again gives its session no time without an end, and no second session', function () {
    roomPlan('oak');
    $start = $this->event->starts_at->copy();
    $this->travelTo($start);
    $session = roomOpen();
    roomPlan('birch');
    $longest = 2 * config()->integer('rooms.max_minutes') + 60;
    $moves = 0;
    while ($session->refresh()->ended_at === null && $start->diffInMinutes(now()) <= $longest) {
        $this->travel(15)->minutes();
        roomEnter('host');
        $moves += (int) roomPlanCall('host', 'PATCH', "/{$this->event->cuid}", ['starts_at' => now()->addMinute()->toIso8601String(), 'ends_at' => now()->addMinutes(200)->toIso8601String(), 'time_zone' => 'UTC'])->isOk();
        $this->artisan('rooms:settle')->assertSuccessful();
    }
    expect($session->ended_at)->not->toBeNull()->and($moves)->toBeGreaterThan(1);
    roomPlanCall('host', 'POST', "/{$this->event->cuid}/room/sessions")->assertForbidden();
    expect(RoomSession::query()->count())->toBe(1);
});

test('the form of an old draft and of the copy of an old event says it before a press', function () {
    $this->withoutVite();
    $old = roomPlanEvent(KnowiiEventState::Published, -24 * 21);
    $copy = roomPlanCall('owner', 'POST', "/{$old->cuid}/duplicate")->assertCreated()->json('data');
    expect(EventModel::query()->where('cuid', $copy['cuid'])->firstOrFail()->isPast())->toBeTrue();
    $draft = roomPlanEvent(KnowiiEventState::Draft, -30);
    $notice = ['message' => ROOM_CLOSED_OWNER, 'plan_url' => route('communities.plan', ['communitySlug' => $this->community->slug])];

    expect(roomPlanPage('owner', 'events.edit', ['eventSlug' => $copy['slug']])['closed_gates'])->toBe(['rooms' => $notice])
        ->and(roomPlanPage('host', 'events.edit', ['eventSlug' => $draft->slug])['closed_gates'])->toBe(['rooms' => ['message' => ROOM_CLOSED_OTHERS]])
        ->and(roomPlanPage('host', 'events.edit', ['eventSlug' => roomPlanEvent(KnowiiEventState::Cancelled, -30)->slug]))->not->toHaveKey('closed_gates');
});

test('a session that is open goes on when the plan ends, also for a person who goes back and joins again', function () {
    roomPlan('oak');
    $session = roomOpen();
    roomEnter('host');
    roomPlan('acorn');

    // A new person, one who goes back before the room and comes again, and one who leaves and comes again
    roomEnter('member');
    $place = roomCall('POST', '/place', 'other')->assertCreated()->json('data');
    roomCall('DELETE', '/place/unused', 'other', ['expires_at' => $place['expires_at']])->assertNoContent();
    $this->travel(2)->seconds();
    roomEnter('other');
    roomCall('DELETE', '/place', 'member')->assertNoContent();
    $this->travel(2)->seconds();
    roomEnter('member');
    roomCall('PATCH', '/place', 'member', ['camera' => true])->assertNoContent();
    expect(roomPeople())->toBe(['host', 'member', 'other']);

    // "Open" on a page of before is the same session, and the run of each minute ends nothing
    roomCall('POST', '/sessions', 'host')->assertOk()->assertJsonPath('data.open', true)->assertJsonMissingPath('data.cannot_open');
    roomCall('GET', '', 'member')->assertOk()->assertJsonPath('data.open', true)->assertJsonMissingPath('data.cannot_open');
    $this->travel(2)->minutes();
    $this->artisan('rooms:settle')->assertSuccessful();
    // The media server started again: the room of the session comes back
    $this->media->restart();
    roomCall('POST', '/place', 'member')->assertCreated();
    expect($session->refresh()->ended_at)->toBeNull();

    // The next session asks
    roomCall('POST', '/end', 'host')->assertNoContent();
    expect($session->refresh()->end_reason)->toBe(KnowiiRoomEndReason::Host);
    roomCall('POST', '/sessions', 'host')->assertForbidden()->assertJsonPath('message', ROOM_CANNOT_OPEN_HOST);
    roomCall('GET', '', 'member')->assertOk()->assertJsonPath('data.cannot_open.message', ROOM_CANNOT_OPEN_MEMBER);
});

test('the moderation of an open session goes on when the plan ends', function () {
    roomPlan('oak');
    roomOpen();
    foreach (['host', 'member', 'other'] as $person) {
        roomEnter($person);
    }
    roomPlan('birch');
    roomCall('PATCH', '/people/'.$this->c['other']->cuid, 'host', ['microphone' => false])->assertOk();
    roomCall('DELETE', '/people/'.$this->c['member']->cuid, 'host')->assertNoContent();
    expect(roomPeople())->toBe(['host', 'other']);
});

test('the day on which a plan ends changes no event and ends no session', function () {
    roomPlan('oak');
    roomPlanEvent(KnowiiEventState::Draft);
    $session = roomOpen();
    $events = fn (): array => DB::table('events')->orderBy('id')->get()->map(static fn (stdClass $event): array => (array) $event)->all();
    $before = $events();
    $this->artisan('plans:settle')->assertSuccessful();
    expect((array) DB::table('communities')->where('id', $this->community->id)->first(['plan_key', 'kept_plan_key']))->toBe(['plan_key' => 'acorn', 'kept_plan_key' => 'oak'])
        ->and($events())->toBe($before)->and($session->refresh()->ended_at)->toBeNull();
});

test('an event of before keeps its room, its answers and its reminders', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-08T09:00:00Z'));
    foreach (['member', 'other'] as $reader) {
        roomPlanCall($reader, 'PUT', '/'.$this->event->cuid.'/answer', ['answer' => 'yes'])->assertSuccessful();
    }
    $before = $this->event->refresh()->getAttributes();
    $this->artisan('plans:settle')->assertSuccessful();
    $this->travelTo(CarbonImmutable::parse('2026-11-09T09:31:00Z'));
    $this->artisan('events:remind')->assertSuccessful();

    expect(array_diff_assoc($this->event->refresh()->getAttributes(), $before))->toHaveKeys(['reminded_24h_at'])->not->toHaveKeys(['has_room', 'state', 'starts_at'])
        ->and(EventAnswer::query()->where('event_id', $this->event->id)->where('answer', KnowiiEventAnswer::Yes)->count())->toBe(2)
        ->and(DB::table('notifications')->where('event_id', $this->event->id)->whereIn('user_id', [$this->c['member']->id, $this->c['other']->id])->count())->toBe(2);
});

// ---------------------------------------------------------------------------------------------------------------------
// What the page of the event says before a press
// ---------------------------------------------------------------------------------------------------------------------

test('each reader of the room reads why it cannot open, or one sentence without a reason', function () {
    $url = route('communities.plan', ['communitySlug' => $this->community->slug]);
    foreach (['owner' => ['message' => ROOM_CANNOT_OPEN_OWNER, 'plan_url' => $url], 'admin' => ['message' => ROOM_CANNOT_OPEN_OWNER, 'plan_url' => $url], 'host' => ['message' => ROOM_CANNOT_OPEN_HOST],
        'moderator' => ['message' => ROOM_CANNOT_OPEN_MEMBER], 'member' => ['message' => ROOM_CANNOT_OPEN_MEMBER]] as $reader => $notice) {
        roomCall('GET', '', $reader)->assertOk()->assertJsonPath('data.cannot_open', $notice);
    }
    // A person who may not know the room learns nothing here either
    roomCall('GET', '', 'outsider')->assertNotFound();
});

test('after the end of the event, the words name no other place', function () {
    // The event ends at 10:30, and its room could open until 12:30
    foreach (['2026-11-10T10:30:00Z' => false, '2026-11-10T10:30:01Z' => true] as $now => $isOver) {
        $this->travelTo(CarbonImmutable::parse($now));
        foreach (['owner' => [ROOM_CANNOT_OPEN_OWNER, 'The room of this event cannot open: live rooms are in the plan '.ROOM_OAK.'.'],
            'host' => [ROOM_CANNOT_OPEN_HOST, 'The room of this event cannot open: this community has no live rooms at the moment. Ask the owner or an admin.'],
            'member' => [ROOM_CANNOT_OPEN_MEMBER, 'The room cannot open at the moment.']] as $reader => [$before, $after]) {
            roomCall('GET', '', $reader)->assertOk()->assertJsonPath('data.cannot_open.message', $isOver ? $after : $before);
            if ($reader !== 'member') {
                roomCall('POST', '/sessions', $reader)->assertForbidden()->assertJsonPath('message', $isOver ? $after : $before);
            }
        }
    }
    // The times of the event as they are now, and not as the request read them
    $this->travelTo(CarbonImmutable::parse('2026-11-10T10:00:00Z'));
    $loaded = $this->event->fresh();
    expect($loaded->isPast())->toBeFalse();
    DB::table('events')->where('id', $loaded->id)->update(['starts_at' => now()->subHour(), 'ends_at' => now()->subMinutes(20)]);
    expect(fn () => app(RunsRooms::class)->open($this->c['host'], $loaded))->toThrow(PlanRefusalException::class, 'at the moment. Ask the owner or an admin.');
    config()->set('plans.plans', array_map(static fn (array $plan): array => [...$plan, 'features' => []], config()->array('plans.plans')));
    roomCall('POST', '/sessions', 'owner')->assertForbidden()->assertJsonPath('message', 'The room of this event cannot open: no plan of this site has live rooms.');
    $this->community->update(['visibility' => KnowiiCommunityVisibility::Personal]);
    roomCall('POST', '/sessions', 'owner')->assertForbidden()->assertJsonPath('message', 'The room of this event cannot open: a personal community has no live rooms on this site.');
});

test('a room whose time is over has no word about it', function () {
    foreach (['2026-11-01T09:00:00Z' => true, '2026-11-10T12:30:00Z' => true, '2026-11-10T12:30:01Z' => false] as $now => $says) {
        $this->travelTo(CarbonImmutable::parse($now));
        expect(array_key_exists('cannot_open', roomCall('GET', '', 'member')->assertOk()->json('data')))->toBe($says, $now);
    }
});

test('a member who comes to a room that cannot open reads that it is not open', function () {
    roomCall('POST', '/place', 'member')->assertUnprocessable();
});

test('the form of an event says it before a press: to the people who can change the plan, and to everybody whose event is in a room', function () {
    $this->withoutVite();
    $url = route('communities.plan', ['communitySlug' => $this->community->slug]);
    $over = roomPlanEvent(KnowiiEventState::Published, -30);
    $overWithout = roomPlanEvent(KnowiiEventState::Published, -30, ['has_room' => false]);
    $forOwner = ['rooms' => ['message' => ROOM_CLOSED_OWNER, 'plan_url' => $url]];

    foreach (['owner', 'admin'] as $reader) {
        $form = roomPlanPage($reader, 'events.create');
        expect($form['rooms'])->toBeNull($reader)->and($form['closed_gates'])->toBe($forOwner);
        $form = roomPlanPage($reader, 'events.edit', ['eventSlug' => $this->event->slug]);
        expect($form['rooms'])->not->toBeNull($reader)->and($form['closed_gates'])->toBe($forOwner);
    }
    // No choice, and no key that says that this instance has plans
    foreach (['host', 'member', 'moderator'] as $reader) {
        expect(roomPlanPage($reader, 'events.create'))->toHaveKey('rooms', null)->not->toHaveKey('closed_gates', message: $reader);
    }
    expect(roomPlanPage('host', 'events.edit', ['eventSlug' => $this->event->slug]))->toHaveKey('closed_gates', ['rooms' => ['message' => ROOM_CLOSED_OTHERS]]);
    // A cancelled event can come back
    expect(roomPlanPage('host', 'events.edit', ['eventSlug' => roomPlanEvent(KnowiiEventState::Cancelled)->slug]))->toHaveKey('closed_gates', ['rooms' => ['message' => ROOM_CLOSED_OTHERS]]);
    foreach ([$over, $overWithout] as $event) {
        expect(roomPlanPage('owner', 'events.edit', ['eventSlug' => $event->slug]))->not->toHaveKey('closed_gates');
    }

    roomPlan('oak');
    expect(roomPlanPage('owner', 'events.create'))->toHaveKey('closed_gates', null)->and(roomPlanPage('owner', 'events.create')['rooms'])->not->toBeNull()
        ->and(roomPlanPage('host', 'events.create'))->not->toHaveKey('closed_gates');
});

// ---------------------------------------------------------------------------------------------------------------------
// Two changes at the same moment. PlanGateRaceTest has the ones against the end of a plan
// ---------------------------------------------------------------------------------------------------------------------

test('the plan is asked for the event of now, and not for the one that the request read', function (KnowiiEventState $state, int $readHours, int $nowHours, Closure $act, bool $asks) {
    $read = roomPlanEvent($state, $readHours)->fresh();
    DB::table('events')->where('id', $read->id)->update(['starts_at' => now()->addHours($nowHours), 'ends_at' => now()->addHours($nowHours + 1)]);
    $save = fn () => $act($this->c['host'], $read);
    $asks ? expect($save)->toThrow(PlanRefusalException::class) : expect($save()->has_room)->toBeTrue();
})->with([
    'it is over now, and moves' => [KnowiiEventState::Published, 24, -30, fn (User $host, EventModel $event) => app(UpdatesEvents::class)->update($host, $event, roomPlanTimes(50)), true],
    'it is to come now, and moves' => [KnowiiEventState::Published, -30, 24, fn (User $host, EventModel $event) => app(UpdatesEvents::class)->update($host, $event, roomPlanTimes(50)), false],
    'it is to come now, and is published' => [KnowiiEventState::Cancelled, -30, 24, fn (User $host, EventModel $event) => app(SetsEventStates::class)->setState($host, $event, ['state' => 'published']), true],
    'it is over now, and is published' => [KnowiiEventState::Cancelled, 24, -30, fn (User $host, EventModel $event) => app(SetsEventStates::class)->setState($host, $event, ['state' => 'published']), false],
]);

test('the community is locked first, then the event, and only when the plan can be asked', function (string $act, bool $asks) {
    roomPlan('oak');
    [$draft, $without] = [roomPlanEvent(KnowiiEventState::Draft), roomPlanEvent(KnowiiEventState::Published, 24, ['has_room' => false])];
    $host = $this->c['host'];
    $do = fn () => match ($act) {
        'a new event in a room' => app(CreatesEvents::class)->create($host, $this->space, roomPlanNew()),
        'a new event without a room' => app(CreatesEvents::class)->create($host, $this->space, [...roomPlanNew(), 'has_room' => false]),
        'a publication' => app(SetsEventStates::class)->setState($host, $draft->fresh(), ['state' => 'published']),
        'a cancel' => app(SetsEventStates::class)->setState($host, $this->event->fresh(), ['state' => 'cancelled']),
        'a room' => app(UpdatesEvents::class)->update($host, $without->fresh(), ['has_room' => true]),
        // The event of the request has its room already. The stored one can be another by now
        'the same room again' => app(UpdatesEvents::class)->update($host, $this->event->fresh(), ['has_room' => true]),
        'no room' => app(UpdatesEvents::class)->update($host, $this->event->fresh(), ['has_room' => false]),
        'a new time' => app(UpdatesEvents::class)->update($host, $without->fresh(), roomPlanTimes(50)),
        'another zone' => app(UpdatesEvents::class)->update($host, $without->fresh(), [...roomPlanTimes(24), 'time_zone' => 'Europe/London']),
        'other words' => app(UpdatesEvents::class)->update($host, $this->event->fresh(), ['title' => 'Another title', 'place' => 'Online']),
        'a room that opens' => app(RunsRooms::class)->open($host, $this->event->fresh()),
    };
    $locks = function () use ($do): array {
        $found = [];
        $isOn = true;
        DB::listen(function (QueryExecuted $query) use (&$found, &$isOn): void {
            if ($isOn && preg_match('/ from "(communities|events)" where .* for (update|no key update|share|key share)$/', strtolower($query->sql), $match) === 1) {
                $found[] = $match[1].' '.$match[2];
            }
        });
        DB::beginTransaction();
        $do();
        DB::rollBack();
        $isOn = false;

        return $found;
    };

    $ofTheEvent = str_starts_with($act, 'a new event') ? [] : ['events update'];
    // Each save asks for the right of now (RightOfNow), after the lock of the plan. That lock is never the weaker one
    $ofTheRight = $act === 'a room that opens' ? [] : ['communities share'];
    expect($locks())->toBe([...$asks ? ['communities no key update'] : [], ...$ofTheRight, ...$ofTheEvent]);
    config()->set('plans', null);
    expect($locks())->toBe([...$asks ? [$act === 'a room that opens' ? 'communities key share' : 'communities share'] : [], ...$ofTheRight, ...$ofTheEvent]);
})->with([
    ['a new event in a room', true], ['a new event without a room', false], ['a publication', true], ['a cancel', false], ['a room', true], ['the same room again', true], ['no room', false],
    ['a new time', true], ['another zone', true], ['other words', false], ['a room that opens', true],
]);

test('a save of an event starts again after a deadlock, and nothing is lost or done two times', function (string $act, string $at) {
    withoutTestTransaction(function () use ($act, $at): void {
        roomsSetUp($this);
        plansConfigured();
        roomPlan('oak');
        $host = $this->c['host'];
        $draft = roomPlanEvent(KnowiiEventState::Draft);
        $ended = deadlockOnce($at);

        $event = match ($act) {
            'create' => app(CreatesEvents::class)->create($host, $this->space, [...roomPlanNew(), 'body' => 'Bring one note']),
            'publish' => app(SetsEventStates::class)->setState($host, $draft->fresh(), ['state' => 'published']),
            'move' => app(UpdatesEvents::class)->update($host, $draft->fresh(), [...roomPlanTimes(50), 'title' => 'Another title']),
        };
        expect(count($ended))->toBe(1)->and(EventModel::query()->count())->toBe($act === 'create' ? 3 : 2)
            ->and($event->fresh()->sequence)->toBe($act === 'create' ? 0 : 1)
            ->and($event->fresh()->state)->toBe($act === 'publish' ? KnowiiEventState::Published : KnowiiEventState::Draft)
            ->and($event->fresh()->only(['title']))->toBe(['title' => $act === 'create' ? 'Office hour' : ($act === 'move' ? 'Another title' : $draft->title)]);
        if ($act === 'move') {
            expect($event->fresh()->starts_at->equalTo(now()->addHours(50)))->toBeTrue();
        }
    });
})->with([['create', 'insert into "events"'], ['publish', 'update "events"'], ['move', 'update "events"']]);

test('a save of other words runs again after a deadlock, and the words are stored', function () {
    withoutTestTransaction(function (): void {
        roomsSetUp($this);
        plansConfigured();
        roomPlan('oak');
        $ended = deadlockOnce('update "events"');
        app(UpdatesEvents::class)->update($this->c['host'], $this->event->fresh(), ['title' => 'Another title']);
        expect(count($ended))->toBe(1)->and($this->event->fresh()->title)->toBe('Another title');
    });
});

// ---------------------------------------------------------------------------------------------------------------------
// The size of its own room, with and without plans
// ---------------------------------------------------------------------------------------------------------------------

test('the form names the size of the own room of an event for the members who said Yes', function () {
    $this->withoutVite();
    config()->set('plans', null);
    config()->set('rooms.max_people', 20);
    $own = fn (): ?int => roomPlanPage('host', 'events.edit', ['eventSlug' => $this->event->slug])['rooms']['own_people'];
    expect(roomPlanPage('host', 'events.create')['rooms'])->toHaveKey('own_people', null)->and($own())->toBeNull();

    $this->event->update(['location_visibility' => KnowiiEventLocationVisibility::Going]);
    expect($own())->toBe(20);
    foreach (range(1, 14) as $ignored) {
        $member = User::factory()->create();
        $this->community->users()->attach($member, ['role' => 'member']);
        EventAnswer::factory()->create(['event_id' => $this->event->id, 'community_id' => $this->event->community_id, 'user_id' => $member->id, 'answer' => 'yes']);
    }
    // The operator lowers the setting: this room keeps a place for each Yes and one for the host
    config()->set('rooms.max_people', 12);
    expect($own())->toBe(15)->and(roomPlanPage('host', 'events.edit', ['eventSlug' => $this->event->slug])['rooms']['max_people'])->toBe(12)
        ->and(roomCall('GET', '', 'host')->json('data.max_people'))->toBe(15);

    $this->event->update(['has_room' => false]);
    expect($own())->toBeNull();
});
