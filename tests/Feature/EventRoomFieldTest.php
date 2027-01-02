<?php

use App\Actions\Events\CreateEvent;
use App\ApiRoutes;
use App\Enums\KnowiiEventChange;
use App\Enums\KnowiiRoomEndReason;
use App\Models\Event as EventModel;
use App\Models\EventAnswer;
use App\Models\Notification;
use App\Models\RoomSession;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * An event takes place in a live room or at a meeting address (#1931, ADR 0092): the field `has_room` in a create, a change and a
 * copy, and who reads it.
 */

beforeEach(fn () => roomsSetUp($this));

/**
 * @param  array<string, bool|int|string|null>  $input
 */
function roomFieldCall(string $method, string $path, string $reader, array $input = []): TestResponse
{
    app('auth')->forgetGuards();
    test()->actingAs(User::query()->findOrFail(test()->c[$reader]->id), 'web');

    return test()->json($method, ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENTS, [ApiRoutes::PARAM_COMMUNITY => test()->c['community']->cuid, ApiRoutes::PARAM_SPACE => test()->space->cuid]).$path, $input);
}

const ROOM_FIELD_NEW = ['title' => 'Office hour', 'starts_at' => '2026-11-12T17:00:00+01:00', 'ends_at' => '2026-11-12T18:00:00+01:00', 'time_zone' => 'Europe/Brussels', 'state' => 'published'];

test('a new event has a live room when the request says so, and no other one has', function () {
    roomFieldCall('POST', '', 'owner', [...ROOM_FIELD_NEW, 'has_room' => true, 'place' => 'Online'])->assertCreated()
        ->assertJsonPath('data.has_room', true)->assertJsonPath('data.meeting_url', null)->assertJsonPath('data.place', 'Online');
    roomFieldCall('POST', '', 'owner', [...ROOM_FIELD_NEW, 'has_room' => true, 'meeting_url' => '', 'state' => 'draft'])->assertCreated()->assertJsonPath('data.has_room', true);
    roomFieldCall('POST', '', 'owner', ROOM_FIELD_NEW)->assertCreated()->assertJsonPath('data.has_room', false);
    roomFieldCall('POST', '', 'owner', [...ROOM_FIELD_NEW, 'has_room' => false, 'meeting_url' => 'https://meet.example.com/a'])->assertCreated()
        ->assertJsonPath('data.has_room', false)->assertJsonPath('data.meeting_url', 'https://meet.example.com/a');
});

test('a room and an address in one request are refused, and nothing changes', function () {
    $both = ['has_room' => true, 'meeting_url' => 'https://meet.example.com/a'];
    $count = EventModel::query()->count();

    roomFieldCall('POST', '', 'owner', [...ROOM_FIELD_NEW, ...$both])->assertBadRequest()->assertJsonPath('errors.has_room', [CreateEvent::ROOM_AND_ADDRESS_MESSAGE]);
    roomFieldCall('PATCH', '/'.$this->event->cuid, 'owner', $both)->assertBadRequest()->assertJsonPath('errors.has_room', [CreateEvent::ROOM_AND_ADDRESS_MESSAGE]);
    roomFieldCall('POST', '', 'owner', [...ROOM_FIELD_NEW, 'has_room' => 'perhaps'])->assertBadRequest()->assertJsonStructure(['errors' => ['has_room']]);

    expect(EventModel::query()->count())->toBe($count)->and($this->event->refresh()->has_room)->toBeTrue();
});

test('one of the two alone takes the place of the other, and an empty address changes nothing', function () {
    $save = fn (array $input): array => roomFieldCall('PATCH', '/'.$this->event->cuid, 'host', $input)->assertOk()->json('data');
    $sequence = fn (): int => $this->event->refresh()->sequence;
    $start = $sequence();

    // The form of an event sends the address with each save
    expect($save(['title' => 'Another title', 'meeting_url' => '']))->toMatchArray(['has_room' => true, 'meeting_url' => null])
        ->and($save(['meeting_url' => null])['has_room'])->toBeTrue()
        ->and($sequence())->toBe($start)
        ->and($save(['meeting_url' => 'https://meet.example.com/a']))->toMatchArray(['has_room' => false, 'meeting_url' => 'https://meet.example.com/a'])
        ->and($sequence())->toBe($start + 1)
        ->and($save(['has_room' => true]))->toMatchArray(['has_room' => true, 'meeting_url' => null])
        ->and($sequence())->toBe($start + 2)
        ->and($save(['has_room' => false]))->toMatchArray(['has_room' => false, 'meeting_url' => null])
        ->and($save(['has_room' => false])['has_room'])->toBeFalse()
        ->and($sequence())->toBe($start + 3);
});

test('the members who said Yes are told that the place of the event changed', function () {
    EventAnswer::factory()->create(['event_id' => $this->event->id, 'community_id' => $this->event->community_id, 'user_id' => $this->c['member']->id, 'answer' => 'yes']);
    roomFieldCall('PATCH', '/'.$this->event->cuid, 'host', ['meeting_url' => 'https://meet.example.com/a'])->assertOk();

    expect(Notification::query()->where('user_id', $this->c['member']->id)->sole()->event_change)->toBe(KnowiiEventChange::Details);
});

test('another address ends the open session, and a new title does not', function () {
    $session = roomOpen();
    roomEnter('member');

    roomFieldCall('PATCH', '/'.$this->event->cuid, 'host', ['title' => 'Another title', 'starts_at' => '2026-11-20T10:00:00+01:00', 'ends_at' => '2026-11-20T11:00:00+01:00'])->assertOk();
    expect($session->refresh()->ended_at)->toBeNull()->and(roomPeople())->toBe(['member']);

    roomFieldCall('PATCH', '/'.$this->event->cuid, 'host', ['meeting_url' => 'https://meet.example.com/a'])->assertOk();
    expect($session->refresh()->end_reason)->toBe(KnowiiRoomEndReason::Event)
        ->and($this->media->rooms())->toBe([]);
});

test('a copy of an event has a room too, and no session', function () {
    roomOpen();
    $copy = roomFieldCall('POST', '/'.$this->event->cuid.'/duplicate', 'owner')->assertCreated()->assertJsonPath('data.has_room', true)->json('data.cuid');

    expect(RoomSession::query()->where('event_id', EventModel::query()->where('cuid', $copy)->sole()->id)->exists())->toBeFalse();
});

test('the room is for the members who can see the event: a visitor and a person who is not a member read nothing about it', function () {
    $this->space->update(['visibility' => 'public']);
    $this->c['community']->update(['visibility' => 'public']);
    $url = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid, ApiRoutes::PARAM_EVENT => $this->event->cuid]);
    roomOpen();

    foreach (['owner' => true, 'host' => true, 'member' => true, 'outsider' => null, 'visitor' => null] as $reader => $expected) {
        app('auth')->forgetGuards();
        if ($reader !== 'visitor') {
            $this->actingAs(User::query()->findOrFail($this->c[$reader]->id), 'web');
        }
        $answer = $this->getJson($url)->assertOk();
        expect($answer->json('data.has_room'))->toBe($expected, $reader)
            // Whether it is open is only in GET /room
            ->and(array_filter(array_keys($answer->json('data')), static fn (string $field): bool => str_contains($field, 'room')))->toHaveCount(1);
    }
});

test('an instance without live rooms takes no new one, and shows none', function (Closure $without) {
    $without();
    roomFieldCall('POST', '', 'owner', [...ROOM_FIELD_NEW, 'has_room' => true])->assertBadRequest()->assertJsonPath('errors.has_room', [CreateEvent::NO_ROOMS_MESSAGE]);
    roomFieldCall('PATCH', '/'.$this->event->cuid, 'owner', ['has_room' => true])->assertBadRequest();
    // The event keeps its choice, for the day when the rooms are back
    roomFieldCall('PATCH', '/'.$this->event->cuid, 'owner', ['title' => 'Another title'])->assertOk()->assertJsonPath('data.has_room', false);
    expect($this->event->refresh()->has_room)->toBeTrue();
    roomFieldCall('PATCH', '/'.$this->event->cuid, 'owner', ['has_room' => false])->assertOk();
    expect($this->event->refresh()->has_room)->toBeFalse();
})->with([
    'by the switch' => [fn () => config()->set('features.off', ['rooms'])],
    'without a media server' => [fn () => config()->set('rooms.url')],
]);

test('the database refuses an event with a room and an address, a second open session, and an end without a reason', function () {
    $refused = static function (Closure $write): string {
        try {
            DB::transaction($write);
        } catch (QueryException $exception) {
            return $exception->getMessage();
        }

        return 'nothing was refused';
    };
    $session = RoomSession::factory()->of($this->event)->create();

    expect($refused(fn () => DB::table('events')->where('id', $this->event->id)->update(['meeting_url' => 'https://meet.example.com/a'])))->toContain('events_room_or_address_check')
        ->and($refused(fn () => RoomSession::factory()->of($this->event)->create()))->toContain('room_sessions_open_unique')
        ->and($refused(fn () => $session->update(['ended_at' => now()])))->toContain('room_sessions_end_check')
        ->and($refused(fn () => DB::table('room_sessions')->update(['ended_at' => now(), 'end_reason' => 'bored'])))->toContain('room_sessions_end_reason_check')
        ->and(DB::table('pg_constraint')->where('conname', 'events_room_or_address_check')->value('convalidated'))->toBeTrue();
    foreach (KnowiiRoomEndReason::cases() as $reason) {
        expect(RoomSession::factory()->of($this->event)->ended($reason)->create()->refresh()->end_reason)->toBe($reason);
    }
});

test('the migration runs again after it stopped, and its way back takes the rooms away', function () {
    $migration = require database_path('migrations/2027_01_03_100000_create_room_sessions_table.php');
    $migration->up();
    expect(DB::table('events')->where('has_room', true)->count())->toBe(1);

    // The recordings of the sessions (#1939) and the small groups (#2048) came after it, and go before it
    $recordings = require database_path('migrations/2027_01_10_100000_create_recordings_table.php');
    $groups = require database_path('migrations/2027_01_23_100000_create_room_groups_tables.php');
    $groups->down();
    $recordings->down();
    $migration->down();
    expect(DB::getSchemaBuilder()->hasTable('room_sessions'))->toBeFalse()
        ->and(DB::getSchemaBuilder()->hasColumn('events', 'has_room'))->toBeFalse();
    $migration->up();
    $recordings->up();
    $groups->up();
    expect(DB::getSchemaBuilder()->hasTable('room_session_removals'))->toBeTrue()
        ->and(DB::getSchemaBuilder()->hasTable('recordings'))->toBeTrue()
        ->and(DB::getSchemaBuilder()->hasTable('room_group_people'))->toBeTrue();
});
