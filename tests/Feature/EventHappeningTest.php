<?php

use App\ApiRoutes;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\Event;
use App\Models\RoomSession;
use Illuminate\Support\Facades\DB;

/*
 * "Happening now" of an event in a live room (#1935): the room says it better than the planned time, to the people who may know it.
 */

beforeEach(function () {
    roomsSetUp($this);
    $this->event->update(['starts_at' => now()->subMinutes(10), 'ends_at' => now()->addMinutes(50)]);
});

/**
 * `is_happening` in each read of the event: the event alone, the list of its space and the events of the community
 *
 * @return list<bool|null>
 */
function happeningFor(string $reader): array
{
    app('auth')->forgetGuards();
    test()->actingAs(test()->c[$reader]->fresh(), 'web');
    $of = [ApiRoutes::PARAM_COMMUNITY => test()->c['community']->cuid, ApiRoutes::PARAM_SPACE => test()->space->cuid];
    $lists = array_map(static fn (string $path): mixed => collect((array) test()->getJson($path)->assertOk()->json('data'))->firstWhere('cuid', test()->event->cuid)['is_happening'], [
        '/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENTS, $of),
        '/'.ApiRoutes::path(ApiRoutes::COMMUNITY_EVENTS, $of),
    ]);
    $one = test()->getJson('/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT, [...$of, ApiRoutes::PARAM_EVENT => test()->event->cuid]))->assertOk();

    return array_values(array_unique([$one->json('data.is_happening'), ...$lists], SORT_REGULAR));
}

test('an open room is happening, and a session that ended early is not, for the members who may join', function () {
    expect(happeningFor('member'))->toBe([null]);
    roomOpen();
    expect(happeningFor('member'))->toBe([true]);
    roomCall('POST', '/end', 'host')->assertSuccessful();
    expect(happeningFor('member'))->toBe([false]);
    // A second session of the same event
    roomOpen();
    expect(happeningFor('member'))->toBe([true]);
    config()->set('features.off', ['rooms']);
    expect(happeningFor('member'))->toBe([null]);
});

test('a try before the start says nothing about the session', function () {
    $this->event->update(['starts_at' => now()->addMinutes(20)]);
    RoomSession::factory()->of($this->event)->ended()->create(['opened_at' => now()->subMinutes(10), 'ended_at' => now()->subMinutes(5)]);
    expect(happeningFor('member'))->toBe([null]);
});

test('a cancelled event is not one that is over', function () {
    RoomSession::factory()->of($this->event)->ended()->create(['opened_at' => now()->subMinutes(9), 'ended_at' => now()->subMinutes(5)]);
    expect(happeningFor('host'))->toBe([false]);
    $this->event->update(['state' => KnowiiEventState::Cancelled]);
    expect(happeningFor('host'))->toBe([null]);
});

test('a member who may not join reads the end of a session, and never that a room is open', function () {
    $this->event->update(['location_visibility' => KnowiiEventLocationVisibility::Going]);
    roomOpen();
    expect(happeningFor('member'))->toBe([null])->and(happeningFor('host'))->toBe([true]);
    roomCall('POST', '/end', 'host')->assertSuccessful();
    expect(happeningFor('member'))->toBe([false]);
    roomOpen();
    expect(happeningFor('member'))->toBe([false])->and(happeningFor('host'))->toBe([true]);
});

test('a person who is not a member learns nothing of the room, also in a public space', function () {
    $this->space->update(['visibility' => KnowiiSpaceVisibility::Public]);
    RoomSession::factory()->of($this->event)->ended()->create(['opened_at' => now()->subMinutes(9), 'ended_at' => now()->subMinutes(5)]);
    expect(happeningFor('outsider'))->toBe([null])->and(happeningFor('member'))->toBe([false]);
});

test('a list asks for the sessions of all its events with one query', function () {
    foreach (range(1, 4) as $at) {
        RoomSession::factory()->of(Event::factory()->inSpace($this->space)->withRoom()->create(['starts_at' => now()->addHours($at), 'ends_at' => now()->addHours($at + 1)]))->ended()->create();
    }
    DB::enableQueryLog();
    happeningFor('member');
    $asked = collect(DB::getQueryLog())->filter(static fn (array $one): bool => str_contains($one['query'], 'from "room_sessions" where "room_sessions"."event_id" in'));
    expect($asked)->toHaveCount(3);
});
