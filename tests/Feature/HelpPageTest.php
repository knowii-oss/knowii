<?php

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Models\Community;
use App\Models\User;
use App\Support\LegalPages;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

/*
 * The page Help (#1580): `/help`, for everybody, also without an account and before the check of the address. Each link of the
 * page opens for its reader. The page renders in the browser, so the links are in one list, tests/Fixtures/help-links.json:
 * Help.spec.tsx compares it with the page, and this file opens each address.
 */

const HELP_SLUG = 'garden-of-help';

beforeEach(function () {
    config(['legal.path' => resource_path('legal-templates'), 'legal.contact_email' => 'hello@example.org']);
});

/**
 * One community and one person of the kind. Each account has its personal community, as in the application
 *
 * @return array{user: User|null, community: Community}
 */
function helpReader(string $kind): array
{
    ['community' => $community, 'member' => $member, 'owner' => $owner, 'outsider' => $outsider] = communityWithMembers();
    $community->forceFill(['slug' => HELP_SLUG])->save();
    $user = match ($kind) {
        'visitor' => null,
        'unverified', 'member', 'member of two' => $member,
        'member of nothing' => $outsider,
        'owner', 'owner of two' => $owner,
        default => throw new InvalidArgumentException("Nobody is of the kind {$kind}"),
    };
    if ($user !== null) {
        Community::factory()->create(['owner_id' => $user->id, 'visibility' => KnowiiCommunityVisibility::Personal]);
    }
    if ($kind === 'unverified') {
        $user?->forceFill(['email_verified_at' => null])->save();
    }
    if (str_ends_with($kind, 'of two')) {
        communityWithMembers()['community']->users()->attach($user, ['role' => KnowiiCommunityMemberRole::Member]);
    }

    return ['user' => $user, 'community' => $community];
}

/**
 * @return array<string, list<string>>
 */
function helpLinks(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/help-links.json'), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * The address of a link of the list: a path, or the name of a route, with ":community" for the one of the community
 */
function helpAddress(string $link): string
{
    [$target] = explode('#', $link);
    if (str_starts_with($target, '/')) {
        return $target;
    }

    return str_ends_with($target, ':community')
        ? route(substr($target, 0, -strlen(':community')), ['communitySlug' => HELP_SLUG])
        : route($target);
}

test('Help has the address and the name that each menu and each footer uses (HELP_URL of libs/common)', function () {
    expect(route('help.show', absolute: false))->toBe('/help');
});

test('each link of Help opens for its reader: no refusal, no other page', function (string $kind) {
    ['user' => $user] = helpReader($kind);
    if ($user !== null) {
        $this->actingAs($user);
    }

    $this->get('/help')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('Help'));
    foreach (helpLinks()[$kind] as $link) {
        // A redirect is a refusal too: to the sign-in, or to the check of the address
        expect($this->get(helpAddress($link))->getStatusCode())->toBe(200, $kind.': '.$link);
    }
})->with(array_keys(helpLinks()));

test('the list has every legal page of the instance, and the content policy has the part about reports', function () {
    $links = helpLinks()['visitor'];

    foreach (array_keys(LegalPages::PAGES) as $page) {
        expect($links)->toContain($page.'.show');
    }
    $this->get(route('content-policy.show'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('html', fn (string $html) => str_contains($html, 'id="how-to-report-content"')));
});

test('Help gives the address of the only community of a person, and whether the person runs one', function (string $kind, ?string $slug, bool $runs, ?int $count) {
    ['user' => $user] = helpReader($kind);
    if ($user !== null) {
        $this->actingAs($user);
    }

    $this->get('/help')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('onlyCommunitySlug', $slug)
        ->where('runsCommunity', $runs)
        // The shared prop: the personal community of the account does not count
        ->when($count !== null, fn (AssertableInertia $props) => $props->where('communityCount', $count))
        ->when($count === null, fn (AssertableInertia $props) => $props->missing('communityCount'))
        ->etc());
})->with([
    'a visitor' => ['visitor', null, false, null],
    'a member who did not verify the address' => ['unverified', HELP_SLUG, false, 1],
    'a member of nothing' => ['member of nothing', null, false, 0],
    'a member' => ['member', HELP_SLUG, false, 1],
    'a member of two' => ['member of two', null, false, 2],
    'an owner' => ['owner', HELP_SLUG, true, 1],
    'an owner who is a member of another community' => ['owner of two', null, true, 2],
]);

test('an admin runs a community, a moderator and a member do not', function (string $role, bool $runs) {
    $people = communityWithMembers();

    $this->actingAs($people[$role])->get('/help')->assertInertia(fn (AssertableInertia $page) => $page->where('runsCommunity', $runs)->etc());
})->with([['owner', true], ['admin', true], ['moderator', false], ['member', false]]);

test('a moderator runs a community when a right of the moderators opens its settings, and Help says the same as the settings', function (array $rights, bool $opens) {
    ['community' => $community, 'moderator' => $moderator, 'member' => $member] = communityWithMembers();
    $community->forceFill(['moderator_permissions' => $rights])->save();

    foreach ([[$moderator, $opens], [$member, false]] as [$person, $runs]) {
        $this->actingAs($person)->get('/help')->assertInertia(fn (AssertableInertia $page) => $page->where('runsCommunity', $runs)->etc());
        $this->get(route('communities.settings', ['communitySlug' => $community->slug]))->assertStatus($runs ? 200 : 403);
    }
})->with([
    'none stored' => [[], false],
    'the content only' => [['manage_spaces' => false, 'manage_members' => false, 'pin_posts' => true, 'delete_content' => true], false],
    'the spaces' => [['manage_spaces' => true], true],
    'the members' => [['manage_spaces' => false, 'manage_members' => true], true],
]);

test('Help names no community and shows no other person', function () {
    ['user' => $user, 'community' => $community] = helpReader('owner');
    $community->forceFill(['name' => 'Qxhelp Garden', 'description' => 'Qxhelp about'])->save();
    $member = $community->users()->firstOrFail();

    $body = (string) $this->actingAs($user)->get('/help')->assertOk()->getContent();

    expect($body)->not->toContain('Qxhelp')->not->toContain($member->name)->not->toContain($member->email);
});

test('Help asks the database the same number of questions, whatever the number of communities', function () {
    $questions = function (User $user): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($user)->get('/help')->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };
    ['user' => $member] = helpReader('member');
    // The first request of a test asks more: what an application reads once
    $questions($member->fresh());
    $with = $questions($member->fresh());
    foreach (range(1, 4) as $_) {
        communityWithMembers()['community']->users()->attach($member, ['role' => KnowiiCommunityMemberRole::Member]);
    }

    expect($questions($member->fresh()))->toBe($with)->toBeLessThan(10);
});
