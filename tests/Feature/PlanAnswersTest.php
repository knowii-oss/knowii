<?php

use App\Actions\Events\CreateEvent;
use App\ApiRoutes;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiLimit;
use App\Enums\KnowiiStorageKind;
use App\Exceptions\StorageFullException;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Community;
use App\Models\Space;
use App\Models\Upload;
use App\Models\User;
use App\Support\ByteSizes;
use App\Support\CommunityUse;
use App\Support\Features;
use App\Support\StorageUse;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * What a community can use, and how much (#1910, ADR 0090): one class answers with the plan of the community, and the event form is
 * the first place that hears it. The plans are the ones of plansConfigured(): acorn, birch (programs), oak (programs, rooms,
 * private), forest (everything).
 */

beforeEach(function () {
    roomsSetUp($this);
    plansConfigured();
    $this->community = $this->c['community'];
});

/**
 * The community with this plan, and with this one of before
 */
function onPlan(?string $plan, ?string $kept = null, ?Community $community = null): Community
{
    $community ??= test()->c['community'];
    DB::table('communities')->where('id', $community->id)->update(['plan_key' => $plan, 'kept_plan_key' => $kept, 'plan_lost_on' => $kept === null ? null : '2026-11-01']);

    return $community->refresh();
}

/**
 * The features that the community has, of the ones that this version has, and whether it can be private
 *
 * @return array{list<string>, bool}
 */
function planAllows(Community $community): array
{
    return [
        array_values(array_column(array_filter(KnowiiFeature::cases(), static fn (KnowiiFeature $feature): bool => $feature !== KnowiiFeature::Plans && Features::allows($community, $feature)), 'value')),
        Features::canBePrivate($community),
    ];
}

test('the plan of the community and the kept one say what it can use: the larger one counts', function (?string $plan, ?string $kept, array $features, bool $private, array $limits) {
    $community = onPlan($plan, $kept);

    expect(planAllows($community))->toBe([$features, $private])
        ->and(array_map(static fn (KnowiiLimit $limit): ?int => Features::limit($community, $limit), KnowiiLimit::cases()))->toBe($limits);
})->with([
    // The members, the team, the spaces, the storage
    'the first plan' => ['acorn', null, [], false, [40, 2, 6, ByteSizes::GB / 2]],
    'a plan with one feature' => ['birch', null, ['programs'], false, [80, 4, 12, ByteSizes::GB]],
    'a plan with the rooms' => ['oak', null, ['programs', 'rooms'], true, [null, 6, 25, 3 * ByteSizes::GB]],
    'the largest plan' => ['forest', null, ['programs', 'rooms'], true, [null, null, 90, 8 * ByteSizes::GB]],
    'an exemption' => ['all', null, ['programs', 'rooms'], true, [null, null, null, null]],
    'a smaller plan, and the one of before' => ['acorn', 'oak', ['programs', 'rooms'], true, [null, 6, 25, 3 * ByteSizes::GB]],
    'a larger plan than the kept one' => ['oak', 'birch', ['programs', 'rooms'], true, [null, 6, 25, 3 * ByteSizes::GB]],
    'everything is kept' => ['acorn', 'all', ['programs', 'rooms'], true, [null, null, null, null]],
    'nobody settled it yet' => [null, null, ['programs', 'rooms'], true, [null, null, null, null]],
    'a plan that the file does not have' => ['elm', null, ['programs', 'rooms'], true, [null, null, null, null]],
    'a kept plan that the file does not have' => ['acorn', 'elm', ['programs', 'rooms'], true, [null, null, null, null]],
]);

test('no plan gives what the instance does not have', function () {
    config()->set('features.off', ['rooms']);
    expect(planAllows(onPlan('all')))->toBe([['programs'], true])->and(planAllows(onPlan('oak')))->toBe([['programs'], true]);
});

test('the storage of the settings holds where the plan names no number, and a plan replaces it', function () {
    config()->set(['communities.storage_bytes' => 20 * ByteSizes::GB, 'communities.personal_storage_bytes' => ByteSizes::GB / 4]);
    $limit = static fn (?string $plan): ?int => Features::limit(onPlan($plan), KnowiiLimit::Storage);
    expect($limit('acorn'))->toBe(ByteSizes::GB / 2)->and($limit('all'))->toBe(20 * ByteSizes::GB)->and($limit(null))->toBe(20 * ByteSizes::GB);

    config()->set('plans.plans.2.limits.storage', null);
    expect($limit('oak'))->toBe(20 * ByteSizes::GB);
});

test('a personal community has the features of the first plan, its own storage and no limit of a plan', function () {
    config()->set(['communities.storage_bytes' => 20 * ByteSizes::GB, 'communities.personal_storage_bytes' => ByteSizes::GB / 4]);
    $community = communityWithMembers(KnowiiCommunityVisibility::Personal)['community'];

    expect(planAllows($community))->toBe([[], false])
        ->and(array_map(static fn (KnowiiLimit $limit): ?int => Features::limit($community, $limit), KnowiiLimit::cases()))->toBe([null, null, null, ByteSizes::GB / 4]);
    config()->set('plans.plans.0.features', ['programs']);
    expect(planAllows($community))->toBe([['programs'], false]);
});

test('a community that was read without its plan is read once more, and one with it is not', function () {
    onPlan('birch', 'oak');
    $partial = Community::query()->select(['id', 'visibility'])->findOrFail($this->community->id);
    $whole = Community::query()->findOrFail($this->community->id);
    DB::enableQueryLog();
    expect(planAllows($whole))->toBe([['programs', 'rooms'], true])->and(DB::getQueryLog())->toBe([]);

    expect(planAllows($partial))->toBe([['programs', 'rooms'], true])->and(Features::limit($partial, KnowiiLimit::Spaces))->toBe(25)
        ->and(DB::getQueryLog())->toHaveCount(1)
        // A later save of the caller does not write what was read here
        ->and($partial->isDirty())->toBeFalse();
});

test('how much a community uses: the owner is one of the members, and not of the team', function () {
    // The owner, an admin, a moderator, a member, the host and another member
    expect(CommunityUse::of($this->community))->toBe(['members' => 6, 'team' => 2, 'spaces' => $this->community->spaces()->count(), 'storage' => 0]);

    $this->community->users()->attach(User::factory()->create(), ['role' => KnowiiCommunityMemberRole::Moderator]);
    Space::factory()->create(['community_id' => $this->community->id]);
    Upload::query()->create([
        'user_id' => $this->c['owner']->id, 'community_id' => $this->community->id, 'path' => 'c/plan.webp', 'mime_type' => 'image/webp', 'alt' => '', 'sizes' => [], 'width' => 10, 'height' => 10,
        'size_bytes' => 700, 'stored_bytes' => 900, 'disk' => 'public',
    ]);
    // Another community counts nothing here
    communityWithMembers();
    expect(CommunityUse::of($this->community))->toBe(['members' => 7, 'team' => 3, 'spaces' => 2, 'storage' => 900]);
});

test('a new file is refused at the number of the plan, with the answer of a full storage', function () {
    $community = onPlan('acorn');
    $store = static fn (int $bytes) => StorageUse::reserve($community, null, KnowiiStorageKind::Images, $bytes, static fn () => null);

    expect($store(ByteSizes::GB / 2))->toBeNull()
        ->and(static fn () => $store(ByteSizes::GB / 2 + 1))->toThrow(StorageFullException::class);
    // What was kept still counts
    onPlan('acorn', 'birch', $community);
    expect($store(ByteSizes::GB / 2 + 1))->toBeNull();
});

// ---------------------------------------------------------------------------------------------------------------------
// The event in a live room: the server asks, and the form shows it
// ---------------------------------------------------------------------------------------------------------------------

/**
 * @param  array<string, bool|string>  $input
 */
function planEventCall(string $method, string $path, string $reader, array $input): TestResponse
{
    app('auth')->forgetGuards();
    test()->actingAs(User::query()->findOrFail(test()->c[$reader]->id), 'web');

    return test()->json($method, ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENTS, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid, ApiRoutes::PARAM_SPACE => test()->space->cuid]).$path, $input);
}

const PLAN_NEW_EVENT = ['title' => 'Office hour', 'starts_at' => '2026-11-12T17:00:00+01:00', 'ends_at' => '2026-11-12T18:00:00+01:00', 'time_zone' => 'Europe/Brussels', 'state' => 'draft'];

test('a community whose plan has no live rooms gets no new one, and the words name no plan', function () {
    onPlan('birch');
    $count = $this->space->events()->count();
    $refused = 'This community has no live rooms at the moment.';
    expect(CreateEvent::NO_ROOMS_FOR_COMMUNITY_MESSAGE)->toBe($refused);

    foreach (['owner' => $refused, 'admin' => $refused, 'moderator' => $refused.' Ask an admin.'] as $reader => $words) {
        $answer = planEventCall('POST', '', $reader, [...PLAN_NEW_EVENT, 'has_room' => true])->assertBadRequest()->assertJsonPath('errors.has_room', [$words]);
        expect($answer->content())->not->toMatch('/plan|birch|oak/i');
    }
    expect($this->space->events()->count())->toBe($count);

    // An event without a room is as before, and it gets none later
    $event = planEventCall('POST', '', 'owner', [...PLAN_NEW_EVENT, 'meeting_url' => 'https://meet.example.com/a'])->assertCreated()->json('data');
    planEventCall('PATCH', '/'.$event['cuid'], 'owner', ['has_room' => true])->assertBadRequest()->assertJsonPath('errors.has_room', [$refused]);
    planEventCall('PATCH', '/'.$event['cuid'], 'owner', ['title' => 'Another title'])->assertOk()->assertJsonPath('data.meeting_url', 'https://meet.example.com/a');
});

test('an event that has its room keeps it when the plan has none any more', function () {
    onPlan('acorn');
    planEventCall('PATCH', '/'.$this->event->cuid, 'host', ['title' => 'Another title', 'has_room' => true])->assertOk()->assertJsonPath('data.has_room', true);
    planEventCall('PATCH', '/'.$this->event->cuid, 'host', ['has_room' => false])->assertOk();
    // A member who hosts reads whom to ask
    planEventCall('PATCH', '/'.$this->event->cuid, 'host', ['has_room' => true])->assertBadRequest()
        ->assertJsonPath('errors.has_room', ['This community has no live rooms at the moment. Ask an admin.']);
});

test('a plan with the live rooms gives them, and so does the one of before', function (?string $plan, ?string $kept) {
    onPlan($plan, $kept);
    planEventCall('POST', '', 'owner', [...PLAN_NEW_EVENT, 'has_room' => true])->assertCreated()->assertJsonPath('data.has_room', true);
})->with(['the plan' => ['oak', null], 'the kept plan' => ['acorn', 'oak'], 'an exemption' => ['all', null]]);

test('an instance without live rooms says so, whatever the plan is', function () {
    config()->set('features.off', ['rooms']);
    foreach (['all', 'acorn'] as $plan) {
        onPlan($plan);
        planEventCall('POST', '', 'owner', [...PLAN_NEW_EVENT, 'has_room' => true])->assertBadRequest()->assertJsonPath('errors.has_room', [CreateEvent::NO_ROOMS_MESSAGE]);
    }
});

test('the form of an event offers the live rooms only when the community has them, or the event is in one', function () {
    $this->withoutVite();
    $rooms = function (string $route, array $more = []): ?array {
        app('auth')->forgetGuards();

        return $this->actingAs(User::query()->findOrFail($this->c['owner']->id), 'web')
            ->get(route($route, ['communitySlug' => $this->community->slug, 'spaceSlug' => $this->space->slug, ...$more]), ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
            ->assertOk()->json('props.rooms');
    };
    onPlan('birch');
    expect($rooms('events.create'))->toBeNull()->and($rooms('events.edit', ['eventSlug' => $this->event->slug]))->not->toBeNull();
    onPlan('oak');
    expect($rooms('events.create'))->toBe(['max_people' => 12, 'longest_minutes' => $rooms('events.create')['longest_minutes']]);
});
