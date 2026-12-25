<?php

use App\ApiRoutes;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AccessGroup;
use App\Models\CommunityResource;
use App\Models\Event as EventModel;
use App\Models\Page;
use App\Models\Post;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\ReaderMembership;
use Illuminate\Http\Request;

/*
 * The position of a space and of a space group in the navigation is for the people who manage the spaces of the community
 * (CommunityPolicy::manageSpaces): every other reader gets the lists in their order, without the field.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $community = $this->c['community'];
    // A moderator with the right "manage spaces"
    $community->forceFill(['moderator_permissions' => [...KnowiiModeratorPermission::defaults(), KnowiiModeratorPermission::ManageSpaces->value => true]])->save();

    // The order of the navigation is not the order of the creation
    $this->second = SpaceGroup::factory()->create(['community_id' => $community->id, 'name' => 'Second', 'position' => 7]);
    $this->first = SpaceGroup::factory()->create(['community_id' => $community->id, 'name' => 'First', 'position' => 3]);
    $space = fn (SpaceGroup $group, KnowiiSpaceType $type, int $position, KnowiiSpaceVisibility $visibility = KnowiiSpaceVisibility::Public) => Space::factory()->inGroup($group)
        ->create(['type' => $type, 'position' => $position, 'visibility' => $visibility]);
    $this->spaces = [
        'events' => $space($this->first, KnowiiSpaceType::Events, 9),
        'discussion' => $space($this->first, KnowiiSpaceType::Discussion, 2),
        'pages' => $space($this->first, KnowiiSpaceType::Pages, 5),
        'resources' => $space($this->second, KnowiiSpaceType::Resources, 4),
    ];
    // Between two spaces, one that only an access group reads
    $space($this->first, KnowiiSpaceType::Discussion, 4, KnowiiSpaceVisibility::Groups);
    $this->order = [
        $this->first->cuid => [$this->spaces['discussion']->cuid, $this->spaces['pages']->cuid, $this->spaces['events']->cuid],
        $this->second->cuid => [$this->spaces['resources']->cuid],
    ];

    $this->post = Post::factory()->inSpace($this->spaces['discussion'])->create();
    $this->page = Page::factory()->inSpace($this->spaces['pages'])->create();
    $this->event = EventModel::factory()->inSpace($this->spaces['events'])->hostedBy($this->c['member'])->create();
    $this->resource = CommunityResource::factory()->create(['space_id' => $this->spaces['resources']->id, 'community_id' => $community->id]);
});

/**
 * Every space and every space group of an answer, at any depth: a space has a posting policy, a space group has the list
 * of its spaces
 *
 * @return list<array<array-key, mixed>>
 */
function spsPlaces(mixed $value): array
{
    if (! is_array($value)) {
        return [];
    }
    $own = array_key_exists('posting_policy', $value) || array_key_exists('spaces', $value) ? [$value] : [];

    return array_merge($own, ...array_map(spsPlaces(...), array_values($value)));
}

/**
 * The answer of an address for a reader in a new browser: the props of a page, or the data of the API
 *
 * @return array<array-key, mixed>
 */
function spsAnswer(?string $reader, string $url): array
{
    newBrowser();
    $test = test();
    $client = $reader === null ? $test : $test->actingAs(User::query()->findOrFail($test->c[$reader]->id));
    // The addresses of the pages start with /community/, the ones of the API hold /communities/
    $json = ! str_contains($url, '/community/');
    $answer = $json
        ? $client->getJson($url)
        : $client->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])->get($url);
    $answer->assertOk();
    $data = $json ? $answer->json('data') : $answer->json('props');

    return is_array($data) ? $data : [];
}

/**
 * @return array<string, string>
 */
function spsAddresses(): array
{
    $test = test();
    $community = $test->c['community'];
    $api = [ApiRoutes::PARAM_COMMUNITY => $community->cuid];
    $slug = ['communitySlug' => $community->slug];
    $in = fn (string $space): array => [...$slug, 'spaceSlug' => $test->spaces[$space]->slug];

    return [
        'the API: the space groups' => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_GROUPS, $api),
        'the API: the navigation' => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_GROUPS, $api).'?include=locked',
        'the API: a space' => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE, [...$api, ApiRoutes::PARAM_SPACE => $test->spaces['discussion']->cuid]),
        'the home of the community' => route('communities.show', $slug),
        'the space' => route('spaces.show', $in('discussion')),
        'the post' => route('posts.show', [...$in('discussion'), 'postSlug' => $test->post->slug]),
        'the page' => route('pages.show', [...$in('pages'), 'pageSlug' => $test->page->slug]),
        'the event' => route('events.show', [...$in('events'), 'eventSlug' => $test->event->slug]),
        'the resource' => route('resources.show', [...$in('resources'), 'resourceSlug' => $test->resource->slug]),
    ];
}

test('the position of a space and of a space group is in the answers of the people who manage the spaces only', function (?string $reader, bool $manages) {
    $addresses = spsAddresses();
    if ($reader !== null && $reader !== 'outsider') {
        $addresses['the members'] = route('members.index', ['communitySlug' => $this->c['community']->slug]);
        $addresses['the details of the community'] = route('communities.about', ['communitySlug' => $this->c['community']->slug]);
    }
    if ($manages) {
        $addresses['the settings of the community'] = route('communities.settings', ['communitySlug' => $this->c['community']->slug]);
    }

    foreach ($addresses as $name => $url) {
        $places = spsPlaces(spsAnswer($reader, $url));

        expect($places)->not->toBeEmpty($name);
        foreach ($places as $place) {
            expect(array_key_exists('position', $place))->toBe($manages, $name);
        }
    }
})->with([
    'the owner' => ['owner', true],
    'an admin' => ['admin', true],
    'a moderator with the right' => ['moderator', true],
    'a member' => ['member', false],
    'a person who is not a member' => ['outsider', false],
    'a visitor' => [null, false],
]);

test('a moderator without the right to manage the spaces gets no position', function () {
    $this->c['community']->forceFill(['moderator_permissions' => KnowiiModeratorPermission::defaults()])->save();

    foreach (spsAddresses() as $name => $url) {
        foreach (spsPlaces(spsAnswer('moderator', $url)) as $place) {
            expect($place)->not->toHaveKey('position', message: $name);
        }
    }
});

test('the positions of the managers are the stored ones, and every reader gets the lists in this order', function () {
    $address = spsAddresses()['the API: the navigation'];
    // The owner reads the space of the access group too
    $public = array_merge(...array_values($this->order));

    foreach (['owner', 'member'] as $reader) {
        $groups = array_column(spsAnswer($reader, $address), null, 'cuid');
        $spaces = array_map(static fn (array $group): array => array_values(array_intersect(array_column($group['spaces'], 'cuid'), $public)), $groups);
        expect($spaces)->toBe($this->order, $reader);
    }

    $groups = array_column(spsAnswer('owner', $address), null, 'cuid');
    expect($groups[$this->second->cuid]['position'])->toBe(7)
        ->and(array_column($groups[$this->first->cuid]['spaces'], 'position'))->toBe([2, 4, 5, 9]);
});

test('one request asks for the spaces of two communities: the reader manages the ones of their own community only', function () {
    $other = Space::factory()->inGroup(SpaceGroup::factory()->create())->create();
    $request = Request::create('/');
    $request->setUserResolver(fn (): User => $this->c['admin']);

    expect(ReaderMembership::managesSpaces($request, $this->spaces['discussion']))->toBeTrue()
        ->and(ReaderMembership::managesSpaces($request, $other))->toBeFalse()
        ->and(ReaderMembership::managesSpaces($request, $this->first))->toBeTrue();
});

test('a person who puts members in the access groups, and does not manage the spaces, reads the space groups of an access group without their position', function () {
    $this->c['community']->forceFill(['moderator_permissions' => [...KnowiiModeratorPermission::defaults(), KnowiiModeratorPermission::ManageMembers->value => true]])->save();
    $accessGroup = AccessGroup::query()->create(['community_id' => $this->c['community']->id, 'name' => 'Staff']);
    $accessGroup->spaceGroups()->attach([$this->first->id, $this->second->id]);
    $address = ApiRoutes::path(ApiRoutes::COMMUNITY_ACCESS_GROUP_SPACE_GROUPS, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_ACCESS_GROUP => $accessGroup->cuid]);

    $forModerator = spsAnswer('moderator', $address);
    expect(array_column($forModerator, 'name'))->toBe(['First', 'Second'])
        ->and(array_column($forModerator, 'position'))->toBe([])
        ->and(array_column(spsAnswer('admin', $address), 'position'))->toBe([3, 7]);
});
