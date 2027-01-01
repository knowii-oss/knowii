<?php

use App\ApiRoutes;
use App\Contracts\Communities\ExportsCommunities;
use App\Contracts\Users\ExportsUsers;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiRoomEndReason;
use App\Models\Notification;
use App\Models\User;
use App\Support\NotificationMailItems;
use App\Support\Rooms\RoomSessions;

/*
 * An event with a live room (#1931) in the other places where a meeting address is: the reminder, the calendar file and the exports.
 * On an instance without the feature, there is no room in any of them.
 */

beforeEach(fn () => roomsSetUp($this));

function roomIcs(string $reader): string
{
    app('auth')->forgetGuards();
    $path = '/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_CALENDAR_FILE, [
        ApiRoutes::PARAM_COMMUNITY => test()->c['community']->cuid, ApiRoutes::PARAM_SPACE => test()->space->cuid, ApiRoutes::PARAM_EVENT => test()->event->cuid,
    ]);
    $file = (string) test()->actingAs(User::query()->findOrFail(test()->c[$reader]->id), 'web')->get($path, ['Accept' => 'application/json'])->assertOk()->getContent();

    // The long lines in one piece
    return str_replace("\r\n ", '', $file);
}

/**
 * @return array<string, string>
 */
function roomZip(string $path): array
{
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $files = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $files[(string) $zip->getNameIndex($index)] = (string) $zip->getFromIndex($index);
    }
    $zip->close();

    return $files;
}

test('the reminder one hour before says Join, until the end of the event', function () {
    Notification::factory()->create(['kind' => KnowiiNotificationKind::EventReminder1h, 'user_id' => $this->c['member']->id, 'community_id' => $this->c['community']->id, 'comment_id' => null, 'space_id' => $this->space->id, 'event_id' => $this->event->id]);
    $line = fn (): array => $this->actingAs(User::query()->findOrFail($this->c['member']->id))->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->assertOk()->json('data.0');

    expect($line())->toMatchArray(['kind' => 'event_reminder_1h', 'can_join' => true]);
    config()->set('features.off', ['rooms']);
    expect($line()['can_join'])->toBeFalse();
    config()->set('features.off', []);
    $this->travel(91)->minutes();
    expect($line()['can_join'])->toBeFalse();
});

test('no email holds the reminder of an event, so none holds the address of a room', function () {
    expect(array_filter(NotificationMailItems::KINDS, static fn (KnowiiNotificationKind $kind): bool => str_starts_with($kind->value, 'event_') && $kind !== KnowiiNotificationKind::EventComment))->toBe([]);
});

test('the calendar file has the address of the page as the place, for the ones who may see it', function () {
    $this->event->update(['location_visibility' => KnowiiEventLocationVisibility::Going]);
    $page = route('events.show', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => $this->space->slug, 'eventSlug' => $this->event->slug]);

    expect(roomIcs('host'))->toContain("\r\nLOCATION:{$page}\r\n")
        ->and(roomIcs('host'))->not->toContain('Meeting:')
        ->and(roomIcs('member'))->not->toContain('LOCATION')
        ->and(roomIcs('member'))->not->toMatch('/(?<![a-z])rooms?(?![a-z])/i');

    // A place wins: people can meet there and in the room
    $this->event->update(['place' => 'Attic of the old mill']);
    expect(roomIcs('host'))->toContain("\r\nLOCATION:Attic of the old mill\r\n");

    $this->event->update(['place' => null]);
    config()->set('features.off', ['rooms']);
    expect(roomIcs('host'))->not->toContain('LOCATION');
});

test('the export of a community says which events have a live room, and names no room and no person of a session', function () {
    $session = roomOpen();
    roomEnter('member');
    $files = roomZip(app(ExportsCommunities::class)->export($this->c['community']));

    expect(json_decode($files['events.json'], true)['events'][0]['has_room'])->toBeTrue();
    foreach ($files as $name => $text) {
        expect(str_contains($text, $session->room_name))->toBeFalse($name)->and(str_contains($text, $session->cuid))->toBeFalse($name);
    }
});

test('the export of a person holds the sessions that they opened, and nothing about who came', function () {
    $session = roomOpen();
    roomEnter('member');
    $this->travel(10)->minutes();
    RoomSessions::end($session, KnowiiRoomEndReason::Host);

    $sessions = fn (string $person): array => json_decode(roomZip(app(ExportsUsers::class)->export(User::query()->findOrFail($this->c[$person]->id)))['activity.json'], true)['live_sessions'];
    expect($sessions('host'))->toHaveCount(1)
        ->and($sessions('host')[0])->toBe([
            'cuid' => $session->cuid,
            'community' => $this->c['community']->cuid, 'community_slug' => $this->c['community']->slug,
            'space' => $this->space->cuid, 'space_slug' => $this->space->slug,
            'event' => $this->event->cuid, 'event_title' => $this->event->title,
            'opened_at' => '2026-11-10T09:00:00+00:00', 'ended_at' => '2026-11-10T09:10:00+00:00',
        ])
        ->and($sessions('member'))->toBe([]);
});
