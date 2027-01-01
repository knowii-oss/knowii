<?php

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiLimit;
use App\Enums\KnowiiStorageKind;
use App\Exceptions\StorageFullException;
use App\Models\Community;
use App\Models\Space;
use App\Models\Upload;
use App\Models\User;
use App\Support\ByteSizes;
use App\Support\CommunityUse;
use App\Support\Features;
use App\Support\StorageUse;
use Illuminate\Support\Facades\DB;

/*
 * What a community can use, and how much (#1910, ADR 0090): one class answers with the plan of the community. The plans are the ones of plansConfigured(): acorn, birch (programs), oak (programs, rooms,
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
    'the largest plan' => ['forest', null, ['programs', 'cohorts', 'rooms'], true, [null, null, 90, 8 * ByteSizes::GB]],
    'an exemption' => ['all', null, ['programs', 'cohorts', 'rooms'], true, [null, null, null, null]],
    'a smaller plan, and the one of before' => ['acorn', 'oak', ['programs', 'rooms'], true, [null, 6, 25, 3 * ByteSizes::GB]],
    'a larger plan than the kept one' => ['oak', 'birch', ['programs', 'rooms'], true, [null, 6, 25, 3 * ByteSizes::GB]],
    'everything is kept' => ['acorn', 'all', ['programs', 'cohorts', 'rooms'], true, [null, null, null, null]],
    'nobody settled it yet' => [null, null, ['programs', 'cohorts', 'rooms'], true, [null, null, null, null]],
    'a plan that the file does not have' => ['elm', null, ['programs', 'cohorts', 'rooms'], true, [null, null, null, null]],
    'a kept plan that the file does not have' => ['acorn', 'elm', ['programs', 'cohorts', 'rooms'], true, [null, null, null, null]],
]);

test('no plan gives what the instance does not have', function () {
    config()->set('features.off', ['rooms']);
    expect(planAllows(onPlan('all')))->toBe([['programs', 'cohorts'], true])->and(planAllows(onPlan('oak')))->toBe([['programs'], true]);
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
