<?php

use App\Actions\Notifications\Notify;
use App\ApiRoutes;
use App\Contracts\Notifications\ChoosesSpaceLevels;
use App\Contracts\Notifications\Notifies;
use App\Contracts\Posts\CreatesPosts;
use App\Contracts\Realtime\ReadsPresenceChannels;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiEventAnswer;
use App\Enums\KnowiiEventChange;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiEventNotice;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\EventAnswer;
use App\Models\MemberAlert;
use App\Models\Notification;
use App\Models\Post;
use App\Models\Space;
use App\Models\StorageAlert;
use App\Models\User;
use App\Support\MemberAlerts;
use App\Support\Rooms\RoomPlaces;
use App\Support\StorageAlerts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/*
 * Each message and each list that asks a rule for several people at once, in a community with three admins. The accounts then come
 * from one query, and an account of such a list reads its communities and its groups only when they were loaded with it. The live
 * update of a replay has its own tests (ReplayApiTest).
 */

beforeEach(function () {
    Mail::fake();
    roomsSetUp($this);
    foreach (['second', 'third'] as $key) {
        $this->c[$key] = User::factory()->withUserProfile()->create();
        $this->c['community']->users()->attach($this->c[$key], ['role' => KnowiiCommunityMemberRole::Admin]);
    }
    $this->admins = [$this->c['admin'], $this->c['second'], $this->c['third']];
    // The admins read this space by their role, the host by the group
    $insiders = AccessGroup::query()->create(['community_id' => $this->c['community']->id, 'name' => 'Insiders']);
    inGroup($insiders, $this->c['host']);
    $this->discussion = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Groups]);
    $this->discussion->accessGroups()->attach($insiders);
});

/**
 * @return list<int>
 */
function severalTold(KnowiiNotificationKind $kind): array
{
    return Notification::query()->where('kind', $kind->value)->orderBy('user_id')->pluck('user_id')->all();
}

/**
 * @param  list<User>  $people
 * @return list<int>
 */
function severalIds(array $people): array
{
    $ids = array_map(static fn (User $user): int => $user->id, $people);
    sort($ids);

    return $ids;
}

/**
 * A post of the host that names these people, before anybody is told
 *
 * @param  list<User>  $named
 */
function severalPost(array $named = []): Post
{
    $names = implode(' ', array_map(static fn (User $user): string => '@'.$user->username, $named));

    return Notify::silenced(static fn (): Post => app(CreatesPosts::class)->create(test()->c['host'], test()->discussion, ['title' => 'News', 'body' => 'Hello '.$names]))->fresh();
}

test('a post that names three admins tells each of them, and reads the roles once for all of them', function () {
    $roleReads = function (array $named): int {
        $post = severalPost($named);
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(Notifies::class)->deliver($post);
        DB::disableQueryLog();

        return count(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => str_contains($query, 'from "community_members"')));
    };

    $one = $roleReads([$this->c['admin']]);
    expect(severalTold(KnowiiNotificationKind::Mention))->toBe([$this->c['admin']->id]);
    Notification::query()->delete();

    expect($roleReads($this->admins))->toBe($one)
        ->and(severalTold(KnowiiNotificationKind::Mention))->toBe(severalIds($this->admins));
});

test('a post that names a member who cannot read its space tells the admins only', function () {
    app(Notifies::class)->deliver(severalPost([$this->c['member'], ...$this->admins]));

    expect(severalTold(KnowiiNotificationKind::Mention))->toBe(severalIds($this->admins));
});

test('a new post tells three admins who chose "Everything"', function () {
    foreach ($this->admins as $admin) {
        app(ChoosesSpaceLevels::class)->set($admin, $this->discussion, ['level' => 'all']);
    }

    app(Notifies::class)->fanOut(severalPost());

    expect(severalTold(KnowiiNotificationKind::SpacePost))->toBe(severalIds($this->admins));
});

test('a new place of an event for the ones who said Yes tells three admins who asked for the replay: they see every place', function () {
    $this->event->update(['location_visibility' => KnowiiEventLocationVisibility::Going]);
    foreach ([...$this->admins, $this->c['member']] as $person) {
        EventAnswer::factory()->create(['event_id' => $this->event->id, 'community_id' => $this->event->community_id, 'user_id' => $person->id, 'answer' => KnowiiEventAnswer::Replay]);
    }

    app(Notifies::class)->deliverAnswers($this->event->fresh(), KnowiiEventNotice::Changed, KnowiiEventChange::Details, null, $this->event->starts_at->toIso8601String());

    expect(severalTold(KnowiiNotificationKind::EventChanged))->toBe(severalIds($this->admins));
});

test('the message about the storage goes to the owner and to three admins', function () {
    config()->set('communities.storage_bytes', 1_000);
    $alert = StorageAlert::query()->create(['community_id' => $this->c['community']->id, 'percent' => StorageAlert::FULL, 'used_bytes' => 1_000, 'limit_bytes' => 1_000]);

    StorageAlerts::tell($alert, $this->c['community']->fresh());

    expect(severalTold(KnowiiNotificationKind::Storage))->toBe(severalIds([$this->c['owner'], ...$this->admins]));
});

test('three admins in a live room stay, one who is not a member any more goes out, and a member gets the last place beside them', function () {
    config()->set('rooms.max_people', 4);
    $session = roomOpen();
    foreach (['admin', 'second', 'third'] as $key) {
        roomEnter($key);
    }
    expect(RoomPlaces::holdSomebodyWhoRuns(array_map(static fn (User $admin): string => $admin->cuid, $this->admins), $this->event->fresh()))->toBeTrue();
    roomEnter('member');
    expect(roomPeople())->toBe(['admin', 'member', 'second', 'third']);

    $this->c['community']->users()->detach($this->c['third']);
    RoomPlaces::check($session->fresh());

    expect(roomPeople())->toBe(['admin', 'member', 'second']);
});

test('in the room of a space for groups, each person keeps the place by the own reason: the role, the host, or a group and a Yes', function () {
    $people = [];
    foreach (['yes', 'later', 'moderating'] as $key) {
        $people[$key] = User::factory()->withUserProfile()->create();
        $this->c[$key] = $people[$key];
        $this->c['community']->users()->attach($people[$key], ['role' => $key === 'moderating' ? KnowiiCommunityMemberRole::Moderator : KnowiiCommunityMemberRole::Member]);
    }
    $group = AccessGroup::query()->where('name', 'Insiders')->sole();
    foreach ($people as $person) {
        inGroup($group, $person);
        EventAnswer::factory()->create(['event_id' => $this->event->id, 'community_id' => $this->event->community_id, 'user_id' => $person->id, 'answer' => KnowiiEventAnswer::Yes]);
    }
    $this->space->accessGroups()->attach($group);
    $this->space->update(['visibility' => KnowiiSpaceVisibility::Groups]);
    $this->event->update(['location_visibility' => KnowiiEventLocationVisibility::Going]);
    $session = roomOpen();
    foreach (['owner', 'admin', 'second', 'host', 'yes', 'later', 'moderating'] as $key) {
        roomEnter($key);
    }
    $cuids = array_values(array_map(static fn (User $person): string => $person->cuid, $people));
    expect(RoomPlaces::holdSomebodyWhoRuns($cuids, $this->event->fresh()))->toBeFalse()
        ->and(RoomPlaces::holdSomebodyWhoRuns([...$cuids, $this->c['host']->cuid], $this->event->fresh()))->toBeTrue();

    RoomPlaces::check($session->fresh());
    expect(roomPeople())->toBe(['admin', 'host', 'later', 'moderating', 'owner', 'second', 'yes']);

    EventAnswer::query()->where('user_id', $people['later']->id)->update(['answer' => KnowiiEventAnswer::No]);
    DB::table('access_group_members')->where('user_id', $people['moderating']->id)->delete();
    RoomPlaces::check($session->fresh());
    expect(roomPeople())->toBe(['admin', 'host', 'owner', 'second', 'yes']);
});

test('the list of the people in a chat space has three admins who read it by their role', function () {
    $chat = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Chat, 'visibility' => KnowiiSpaceVisibility::Groups]);
    $cuids = array_map(static fn (User $user): string => $user->cuid, [...$this->admins, $this->c['member']]);
    $this->mock(ReadsPresenceChannels::class)->shouldReceive('memberCuids')->andReturn($cuids);

    $shown = $this->actingAs($this->c['owner'])
        ->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_ONLINE_MEMBERS, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $chat->cuid]))
        ->assertOk()->json('data.*.cuid');

    expect($shown)->toEqualCanonicalizing(array_slice($cuids, 0, 3));
});

test('the message about the places for members goes to the owner and to three admins', function () {
    plansConfigured();
    $this->c['community']->forceFill(['plan_key' => 'acorn'])->save();
    config()->set('plans.plans.0.limits.members', 10);
    $alert = MemberAlert::query()->create(['community_id' => $this->c['community']->id, 'percent' => MemberAlert::NEARLY_FULL, 'used' => 8, 'most' => 10]);

    MemberAlerts::tell($alert);

    expect(severalTold(KnowiiNotificationKind::MemberPlaces))->toBe(severalIds([$this->c['owner'], ...$this->admins]));
});
