<?php

use App\Constants;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/*
 * The shared page data holds the account and the profile as API resources (ADR 0005): `auth.user` is the own shape of
 * `UserResource` with the two values of the setup of the second factor, `userProfile` is `UserProfileResource`. Their keys
 * are a fixed list, so nothing that a request loaded on the account (a relation that a policy read) travels with them.
 */

/** The keys of `auth.user` */
const SHARED_ACCOUNT_KEYS = [
    'cuid', 'name', 'username', 'avatar_url', 'email', 'email_verified_at', 'pending_email', 'pending_email_requested_at',
    'two_factor_enabled', 'two_factor_confirmed_at', 'show_online_status', 'show_in_member_list', 'time_zone',
    'notification_popups', 'created_at',
];

/** The keys of `userProfile`, with the social links of Constants::SOCIAL_MEDIA_LINK_PROPERTIES */
const SHARED_PROFILE_KEYS = ['cuid', 'name', 'username', 'headline', 'bio', 'location', 'phone', 'field_visibility'];

/** Never in the shared data, at any depth */
const SHARED_NEVER_KEYS = ['user_id', 'pivot', 'access_groups', 'owned_communities', 'communities', 'profile', 'tokens', 'tokenable_id', 'tokenable_type'];

/**
 * @return array<string, mixed>
 */
function sharedPropsOf(TestResponse $response): array
{
    /** @var array{props: array<string, mixed>} $page */
    $page = $response->viewData('page');

    return $page['props'];
}

/**
 * Every key of the data, with its path
 *
 * @param  array<mixed>  $data
 * @return list<array{0: string, 1: int|string}>
 */
function sharedKeysOf(array $data, string $path = ''): array
{
    $keys = [];
    foreach ($data as $key => $value) {
        $here = $path === '' ? (string) $key : "{$path}.{$key}";
        $keys[] = [$here, $key];
        if (is_array($value)) {
            $keys = [...$keys, ...sharedKeysOf($value, $here)];
        }
    }

    return $keys;
}

/**
 * The account and the profile of the shared data are the resources of the reader, and hold nothing else
 *
 * @param  array<string, mixed>  $props
 */
function sharedAssertResources(array $props, User $reader): void
{
    /** @var array<string, mixed> $account */
    $account = $props['auth']['user'];
    /** @var array<string, mixed> $profile */
    $profile = $props['userProfile'];

    expect(array_keys($account))->toEqualCanonicalizing(SHARED_ACCOUNT_KEYS)
        ->and($account['cuid'])->toBe($reader->cuid)
        ->and($account['email'])->toBe($reader->email)
        ->and(array_keys($profile))->toEqualCanonicalizing([...SHARED_PROFILE_KEYS, ...Constants::SOCIAL_MEDIA_LINK_PROPERTIES])
        ->and($profile['cuid'])->toBe($reader->profile->cuid);

    foreach (sharedKeysOf(['auth' => $props['auth'], 'userProfile' => $profile]) as [$path, $key]) {
        // Lists of values are fine (none today); a key of a map is a name, never an integer key of the database
        if (is_int($key)) {
            continue;
        }
        expect(in_array($key, SHARED_NEVER_KEYS, true))->toBeFalse("{$path} is in the shared data")
            ->and($key === 'id' || str_ends_with($key, '_id'))->toBeFalse("{$path} is an integer key in the shared data");
    }
}

test('a member page shares the account and the profile as resources, without the access groups of the member', function () {
    $c = communityWithMembers();
    $spaceGroup = SpaceGroup::factory()->create(['community_id' => $c['community']->id]);
    $group = AccessGroup::query()->create(['community_id' => $c['community']->id, 'name' => 'Paid by invoice', 'description' => 'The members who paid']);
    $paid = Space::factory()->inGroup($spaceGroup)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Groups]);
    $paid->accessGroups()->attach($group);
    $group->members()->attach($c['member']);

    $response = $this->actingAs($c['member'])->get(route('communities.show', ['communitySlug' => $c['community']->slug]))->assertOk();
    $props = sharedPropsOf($response);

    sharedAssertResources($props, $c['member']);
    expect((string) json_encode(['auth' => $props['auth'], 'userProfile' => $props['userProfile']]))
        ->not->toContain('Paid by invoice')
        ->not->toContain('The members who paid');
});

test('the dashboard of an owner shares the account without the communities that the member owns', function () {
    $c = communityWithMembers();

    $response = $this->actingAs($c['owner'])->get(route('dashboard'))->assertOk();
    $props = sharedPropsOf($response);

    sharedAssertResources($props, $c['owner']);
    expect((string) json_encode($props['auth']))->not->toContain((string) $c['community']->name);
});

test('the page of the API tokens shares the account as a resource, and lists each token with what the page needs only', function () {
    $user = User::factory()->withUserProfile()->create();
    $user->createToken('My script', ['posts:read']);

    $response = $this->actingAs($user)->get(route('api-tokens.index'))->assertOk();
    $props = sharedPropsOf($response);

    sharedAssertResources($props, $user);
    expect($props['tokens'])->toHaveCount(1)
        ->and(array_keys($props['tokens'][0]))->toEqualCanonicalizing(['id', 'name', 'abilities', 'last_used_ago', 'expires_at', 'created_at'])
        ->and($props['tokens'][0]['name'])->toBe('My script')
        ->and($props['tokens'][0]['abilities'])->toBe(['posts:read']);
});

test('the account of the page tells when the second factor waits for its confirmation, as the setup form needs it', function () {
    $user = User::factory()->withUserProfile()->create();
    $user->forceFill(['two_factor_secret' => encrypt('a-secret'), 'two_factor_confirmed_at' => null])->save();

    $account = sharedPropsOf($this->actingAs($user)->get(route('dashboard'))->assertOk())['auth']['user'];
    expect($account['two_factor_enabled'])->toBeTrue()
        ->and($account['two_factor_confirmed_at'])->toBeNull();

    $user->forceFill(['two_factor_confirmed_at' => now()])->save();
    $account = sharedPropsOf($this->actingAs($user->fresh())->get(route('dashboard'))->assertOk())['auth']['user'];
    expect($account['two_factor_enabled'])->toBeTrue()
        ->and($account['two_factor_confirmed_at'])->not->toBeNull();

    $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
    $account = sharedPropsOf($this->actingAs($user->fresh())->get(route('dashboard'))->assertOk())['auth']['user'];
    expect($account['two_factor_enabled'])->toBeFalse();
});

test('a visitor gets no account and no profile in the shared data', function () {
    $props = sharedPropsOf($this->get('/')->assertOk());

    expect($props['auth']['user'])->toBeNull()
        ->and($props)->not->toHaveKey('userProfile');
});
