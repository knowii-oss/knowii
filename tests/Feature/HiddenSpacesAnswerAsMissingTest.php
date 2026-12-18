<?php

use App\ApiRoutes;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\Event as EventModel;
use App\Models\InvitationImport;
use App\Models\InviteLink;
use App\Models\Space;
use App\Models\SpaceGroup;

/*
 * A space that a reader cannot read, and every item in it, answers as one that does not exist (ADR 0044 point 4, ADR 0011):
 *
 * 1. A visitor and a signed-in person who is not a member get the same answer (the status and the body) for a space or an
 *    item that exists and that they cannot read, and for one that does not exist, on the pages and on the API, for every
 *    `Accept` header.
 * 2. A member outside the access groups of a space may learn that the space exists, and nothing of what is in it: the
 *    access to the space is checked before any item of the space is read, so the answer is the same 403 whether the item
 *    exists or not, has a quiz or not, is the marker of a deleted post or not, and whatever the type of the space.
 * 3. The accepted cases (ADR 0011): on the API, where every identifier is a random cuid, a person who is not a member gets
 *    403 for a community that exists, and a member without the right gets 403 for an item of a manager that exists.
 *
 * The matrix of the readers and the kinds of routes is in three files, one for each reader: HiddenSpacesVisitorsTest,
 * HiddenSpacesNonMembersTest and HiddenSpacesMembersOutsideGroupsTest, with the readers of HIDDEN_READER_GROUPS. The
 * helpers are in tests/Pest.php.
 */

beforeEach(function () {
    hiddenSpacesSetUp($this);
});

test('the matrix walks every kind of route', function () {
    expect(array_keys(hiddenKinds()))->toBe(HIDDEN_KIND_NAMES);
});

test('the three files of the matrix test every reader, each reader in one file', function () {
    $readers = array_merge(...array_values(HIDDEN_READER_GROUPS));
    $all = array_keys(hiddenReaders());
    sort($all);

    expect($readers)->toBe(array_values(array_unique($readers)), 'a reader is in two files of the matrix');
    sort($readers);
    expect($readers)->toBe($all, 'the files of the matrix test exactly the readers of hiddenReaders()');
});

test('a member of the groups of the space keeps the answers of before', function (string $kind) {
    $route = hiddenKinds()[$kind];
    $response = hiddenAsk($this->insider, $route['method'], $route['urls']['hidden'], true, $route['web']);

    // The address names the item: a read answers it, a write gets its own answer (a missing right, a body that is not valid)
    if ($route['method'] === 'GET' && ! str_contains($kind, 'form')) {
        expect($response->getStatusCode())->toBe(200, $kind);
    } else {
        expect($response->getStatusCode())->not->toBeIn([401, 404], $kind);
    }
})->with(HIDDEN_KIND_NAMES);

test('in a public space, a reader who cannot see an event gets the answer of an event that does not exist', function (?string $reader) {
    $community = $this->c['community'];
    $community->update(['visibility' => KnowiiCommunityVisibility::Public]);
    $public = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))
        ->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Public, 'name' => 'Meetups']);
    $draft = EventModel::factory()->inSpace($public)->hostedBy($this->c['owner'])->draft()->create();
    $published = EventModel::factory()->inSpace($public)->hostedBy($this->c['owner'])->create();
    $user = $reader === null ? null : $this->c[$reader];
    $url = static fn (string $route, string $event): string => hiddenApi($route, [ApiRoutes::PARAM_SPACE => $public->cuid, ApiRoutes::PARAM_EVENT => $event]);

    foreach ([ApiRoutes::COMMUNITY_SPACE_EVENT, ApiRoutes::COMMUNITY_SPACE_EVENT_COMMENTS] as $route) {
        // The control: the published event is read
        expect(hiddenAsk($user, 'GET', $url($route, $published->cuid), true, false)->getStatusCode())->toBe(200);

        $hidden = hiddenAnswer(hiddenAsk($user, 'GET', $url($route, $draft->cuid), true, false));
        expect($hidden['status'])->toBe(404)
            ->and(hiddenAnswer(hiddenAsk($user, 'GET', $url($route, hiddenMissingCuid()), true, false)))->toBe($hidden);
    }
})->with(['a visitor' => null, 'a person who is not a member' => 'outsider', 'a member' => 'member']);

test('a visitor gets the answer of a space that does not exist for a public chat space', function () {
    $chat = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]))
        ->create(['type' => KnowiiSpaceType::Chat, 'visibility' => KnowiiSpaceVisibility::Public, 'name' => 'Lounge']);

    $hidden = hiddenAnswer(hiddenAsk(null, 'GET', hiddenApi(ApiRoutes::COMMUNITY_SPACE, [ApiRoutes::PARAM_SPACE => $chat->cuid]), true, false));
    expect($hidden['status'])->toBe(404)
        ->and(hiddenAnswer(hiddenAsk(null, 'GET', hiddenApi(ApiRoutes::COMMUNITY_SPACE, [ApiRoutes::PARAM_SPACE => hiddenMissingCuid()]), true, false)))->toBe($hidden)
        ->and(hiddenAnswer(hiddenAsk(null, 'GET', hiddenWeb($chat->slug), true, true)))->toBe(hiddenAnswer(hiddenAsk(null, 'GET', hiddenWeb(HIDDEN_MISSING_SLUG), true, true)));
});

/*
 * Rule 3, accepted in writing (ADR 0011): every identifier of these routes is a random cuid. The answers below are a
 * choice: a change of one of them is a change of that decision
 */
test('on the API, an item of the community that exists and that the reader may not use answers 403, one that does not exist 404', function (string $reader, string $route, Closure $params) {
    // The item of the route, else the community itself
    $existing = [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ...$params($this)];
    $missing = $existing;
    $missing[array_key_last($existing)] = hiddenMissingCuid();
    $method = $route === ApiRoutes::COMMUNITY_INVITATION ? 'DELETE' : 'GET';
    $path = static fn (array $values): string => ApiRoutes::path($route, $values);

    expect(hiddenAsk($this->c[$reader], $method, $path($existing), true, false)->getStatusCode())->toBe(403)
        ->and(hiddenAsk($this->c[$reader], $method, $path($missing), true, false)->getStatusCode())->toBe(404);
})->with([
    'a person who is not a member, the community' => ['outsider', ApiRoutes::COMMUNITY, fn () => []],
    'a person who is not a member, the space groups of the community' => ['outsider', ApiRoutes::COMMUNITY_SPACE_GROUPS, fn () => []],
    'a member, the access groups of a space group' => ['member', ApiRoutes::COMMUNITY_SPACE_GROUP_ACCESS_GROUPS, fn ($test) => [
        ApiRoutes::PARAM_SPACE_GROUP => $test->spaces['discussion']->spaceGroup->cuid,
    ]],
    'a member, an invitation' => ['member', ApiRoutes::COMMUNITY_INVITATION, fn ($test) => [
        ApiRoutes::PARAM_INVITATION => $test->c['community']->communityInvitations()->create(['email' => 'grace@example.com', 'role' => 'member'])->cuid,
    ]],
    'a member, an import of invitations' => ['member', ApiRoutes::COMMUNITY_INVITATION_IMPORT, fn ($test) => [
        ApiRoutes::PARAM_INVITATION_IMPORT => InvitationImport::factory()->create(['community_id' => $test->c['community']->id, 'user_id' => $test->c['owner']->id])->cuid,
    ]],
    'a member, an invite link' => ['member', ApiRoutes::COMMUNITY_INVITE_LINK, fn ($test) => [
        ApiRoutes::PARAM_INVITE_LINK => InviteLink::factory()->create(['community_id' => $test->c['community']->id])->cuid,
    ]],
]);
