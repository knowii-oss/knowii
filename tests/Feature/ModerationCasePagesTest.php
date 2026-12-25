<?php

use App\ApiRoutes;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiModerationGround;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Community;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\Post;
use App\Models\Report;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Laravel\Sanctum\Sanctum;

/*
 * The pages of the queue of the team (#1394, slice R4 of the reports design, 6.4): `moderation-cases.index` and
 * `moderation-cases.show`, and the count of the open cases in the community menu. Who reads which case is the rule of
 * ModerationCasePolicy (ModerationCaseAccessTest); these tests hold that the pages follow it, and their props.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $community = $this->c['community'];
    $this->otherModerator = User::factory()->withUserProfile()->create(['name' => 'Otto Othermod']);
    $community->users()->attach($this->otherModerator, ['role' => KnowiiCommunityMemberRole::Moderator]);
    $group = SpaceGroup::factory()->create(['community_id' => $community->id]);
    $this->space = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Members, 'posting_policy' => KnowiiSpacePostingPolicy::Members]);
});

/**
 * An open case on a new post of the given author, created the given number of days ago, with one report
 *
 * @param  array<string, mixed>  $state
 */
function mcpCase(User $author, int $daysAgo = 0, array $state = []): ModerationCase
{
    $post = Post::factory()->inSpace(test()->space)->create(['author_id' => $author->id]);
    $case = ModerationCase::factory()->onPost($post)->create(['created_at' => now()->subDays($daysAgo), ...$state]);
    Report::factory()->on($case)->by(User::factory()->create())->create();

    return $case;
}

/**
 * An Inertia visit of the page, in a new browser
 *
 * @param  array<string, string>  $query
 */
function mcpVisit(User $user, string $route, array $params = [], array $query = []): TestResponse
{
    newBrowser();

    return test()->actingAs(User::query()->findOrFail($user->id))->withHeaders([
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Requested-With' => 'XMLHttpRequest',
        'Accept' => 'text/html, application/xhtml+xml',
    ])->get(route($route, ['communitySlug' => test()->c['community']->slug, ...$params, ...$query]));
}

/**
 * @return array{component: string, props: array<string, mixed>}
 */
function mcpPage(TestResponse $response): array
{
    /** @var array{component: string, props: array<string, mixed>} $page */
    $page = json_decode((string) $response->getContent(), true);

    return $page;
}

/**
 * The props of a page without the props that every page shares, in the order of the alphabet
 *
 * @param  array<string, mixed>  $props
 * @return list<string>
 */
function mcpOwnProps(array $props): array
{
    $shared = [...array_keys(app(HandleInertiaRequests::class)->share(Request::create('/'))), ...array_keys(Inertia::getShared())];
    $own = array_values(array_diff(array_keys($props), $shared));
    sort($own);

    return $own;
}

function mcpModeratorRights(array $rights): void
{
    $community = test()->c['community'];
    $community->forceFill(['moderator_permissions' => [...KnowiiModeratorPermission::defaults(), ...$rights]])->save();
}

test('the queue: the open cases that the person may decide on, oldest first, with the count in the community', function (string $who) {
    $older = mcpCase($this->c['member'], 3);
    $newer = mcpCase($this->c['member'], 1);
    // The content of another moderator: not for a moderator
    $ofModerator = mcpCase($this->otherModerator, 2);
    mcpCase($this->c['member'], 4, ['status' => KnowiiModerationCaseStatus::Gone, 'content_copy' => null, 'content_title' => null, 'closed_at' => now()]);

    $page = mcpPage(mcpVisit($this->c[$who], 'moderation-cases.index')->assertOk());

    $expected = $who === 'moderator' ? [$older->cuid, $newer->cuid] : [$older->cuid, $ofModerator->cuid, $newer->cuid];
    expect($page['component'])->toBe('Moderation/Index')
        ->and(mcpOwnProps($page['props']))->toBe(['cases', 'community', 'nextOffset', 'spaceGroups', 'status'])
        ->and($page['props']['status'])->toBe('open')
        ->and(array_column($page['props']['cases'], 'cuid'))->toBe($expected)
        ->and($page['props']['cases'][0]['result'])->toBe('Open')
        ->and($page['props']['cases'][0])->not->toHaveKey('reports')
        ->and($page['props']['nextOffset'])->toBeNull()
        ->and($page['props']['community']['open_moderation_cases'])->toBe(count($expected));
})->with(['owner', 'admin', 'moderator']);

test('the closed cases come the latest close first, with the words of the result and who decided', function () {
    $kept = mcpCase($this->c['member'], 5, ['status' => KnowiiModerationCaseStatus::Decided, 'content_action' => 'kept', 'decided_by' => $this->c['admin']->id, 'decided_at' => now()->subDay(), 'closed_at' => now()->subDay()]);
    $gone = mcpCase($this->c['member'], 6, ['status' => KnowiiModerationCaseStatus::Gone, 'content_copy' => null, 'content_title' => null, 'closed_at' => now()]);
    mcpCase($this->c['member']);

    $page = mcpPage(mcpVisit($this->c['moderator'], 'moderation-cases.index', [], ['status' => 'closed'])->assertOk());

    expect($page['props']['status'])->toBe('closed')
        ->and(array_column($page['props']['cases'], 'cuid'))->toBe([$gone->cuid, $kept->cuid])
        ->and(array_column($page['props']['cases'], 'result'))->toBe(['No longer there', 'Kept'])
        ->and($page['props']['cases'][1]['decided_by']['cuid'])->toBe($this->c['admin']->cuid);

    // Another value of the parameter is the open list
    expect(mcpPage(mcpVisit($this->c['moderator'], 'moderation-cases.index', [], ['status' => 'anything'])->assertOk())['props']['status'])->toBe('open');
});

test('the queue shows the first page, and the offset of "Load more"', function () {
    foreach (range(1, 21) as $day) {
        mcpCase($this->c['member'], $day);
    }

    $page = mcpPage(mcpVisit($this->c['admin'], 'moderation-cases.index')->assertOk());

    expect($page['props']['cases'])->toHaveCount(20)
        ->and($page['props']['nextOffset'])->toBe(20)
        ->and($page['props']['community']['open_moderation_cases'])->toBe(21);
});

test('the queue answers 403 to a person without "delete content", and the community has no count for them', function (string $who) {
    mcpModeratorRights([KnowiiModeratorPermission::DeleteContent->value => false]);
    mcpCase($this->c['member']);

    mcpVisit($this->c[$who], 'moderation-cases.index')->assertForbidden();
    if ($who !== 'outsider') {
        $members = mcpPage(mcpVisit($this->c[$who], 'members.index')->assertOk());
        expect($members['props']['community'])->not->toHaveKey('open_moderation_cases');
    }
})->with(['moderator', 'member', 'outsider']);

test('the count of the community menu is on every page of the community, for the people who read the queue', function () {
    mcpCase($this->c['member']);
    mcpCase($this->otherModerator);

    $forModerator = mcpPage(mcpVisit($this->c['moderator'], 'members.index')->assertOk());
    $forAdmin = mcpPage(mcpVisit($this->c['admin'], 'messages.index')->assertOk());

    expect($forModerator['props']['community']['open_moderation_cases'])->toBe(1)
        ->and($forAdmin['props']['community']['open_moderation_cases'])->toBe(2);
});

test('the page of a case: the case with its reports, whether the person may remove the member, and the next open case', function () {
    $oldest = mcpCase($this->otherModerator, 9);
    $case = mcpCase($this->c['member'], 5);
    $next = mcpCase($this->c['member'], 2);

    $forAdmin = mcpPage(mcpVisit($this->c['admin'], 'moderation-cases.show', ['moderationCase' => $case->cuid])->assertOk());
    $forModerator = mcpPage(mcpVisit($this->c['moderator'], 'moderation-cases.show', ['moderationCase' => $case->cuid])->assertOk());

    expect($forAdmin['component'])->toBe('Moderation/Show')
        ->and(mcpOwnProps($forAdmin['props']))->toBe(['community', 'moderationCase', 'spaceGroups', 'unseenNotifications'])
        ->and($forAdmin['props']['moderationCase']['cuid'])->toBe($case->cuid)
        ->and($forAdmin['props']['moderationCase']['reports'])->toHaveCount(1)
        ->and($forAdmin['props']['moderationCase']['held'])->toBeFalse()
        ->and($forAdmin['props']['moderationCase']['current']['replies_count'])->toBe(0)
        // The oldest other open case that each person may decide on
        ->and($forAdmin['props']['moderationCase']['next_case_cuid'])->toBe($oldest->cuid)
        ->and($forModerator['props']['moderationCase']['next_case_cuid'])->toBe($next->cuid)
        // An admin manages the members; a moderator does not by default
        ->and($forAdmin['props']['moderationCase']['can_remove_member'])->toBeTrue()
        ->and($forModerator['props']['moderationCase']['can_remove_member'])->toBeFalse();

    mcpModeratorRights([KnowiiModeratorPermission::ManageMembers->value => true]);
    expect(mcpPage(mcpVisit($this->c['moderator'], 'moderation-cases.show', ['moderationCase' => $case->cuid]))['props']['moderationCase']['can_remove_member'])->toBeTrue();

    // The last open case has no next one
    $next->forceFill(['status' => KnowiiModerationCaseStatus::Gone, 'content_title' => null, 'content_copy' => null, 'closed_at' => now()])->save();
    expect(mcpPage(mcpVisit($this->c['moderator'], 'moderation-cases.show', ['moderationCase' => $case->cuid]))['props']['moderationCase']['next_case_cuid'])->toBeNull();
});

test('the page of a case gives the line of the person about this report while it is not seen, and no other line (#1480)', function () {
    $case = mcpCase($this->c['member']);
    $line = static fn (User $user, ModerationCase $of): Notification => Notification::factory()->forCase($of, $user, KnowiiNotificationKind::ReportNew)->create();
    $mine = $line($this->c['admin'], $case);
    $line($this->c['moderator'], $case);
    $line($this->c['admin'], mcpCase($this->c['member']));
    // The result of a report of their own on the same case
    Notification::factory()->forCase($case, $this->c['admin'], KnowiiNotificationKind::ReportResult)->create();
    $unseen = fn (): array => mcpPage(mcpVisit($this->c['admin'], 'moderation-cases.show', ['moderationCase' => $case->cuid])->assertOk())['props']['unseenNotifications'];

    expect($unseen())->toBe([['cuid' => $mine->cuid, 'updated_at' => $mine->refresh()->updated_at->toIso8601ZuluString()]])
        // The page never marks it: the client does, when the tab is visible
        ->and($mine->refresh()->seen_at)->toBeNull();

    $mine->forceFill(['seen_at' => now()])->save();
    expect($unseen())->toBe([]);
});

test('the removal of the member is not offered for an author who left, a deleted account, or a rank that the person cannot act on', function () {
    $ofModerator = mcpCase($this->otherModerator);
    $leaver = User::factory()->withUserProfile()->create();
    $this->c['community']->users()->attach($leaver, ['role' => KnowiiCommunityMemberRole::Member]);
    $ofLeaver = mcpCase($leaver);
    $this->c['community']->users()->detach($leaver);
    $ofDeleted = mcpCase($this->c['member'], 0, ['author_id' => null]);
    mcpModeratorRights([KnowiiModeratorPermission::ManageMembers->value => true]);

    foreach ([$ofLeaver, $ofDeleted] as $case) {
        expect(mcpPage(mcpVisit($this->c['admin'], 'moderation-cases.show', ['moderationCase' => $case->cuid])->assertOk())['props']['moderationCase']['can_remove_member'])->toBeFalse();
    }
    // An admin acts on a moderator
    expect(mcpPage(mcpVisit($this->c['admin'], 'moderation-cases.show', ['moderationCase' => $ofModerator->cuid])->assertOk())['props']['moderationCase']['can_remove_member'])->toBeTrue();
});

test('a case that the person may not read answers as a case that does not exist', function () {
    $ofModerator = mcpCase($this->otherModerator);
    $ofMember = mcpCase($this->c['member']);
    $elsewhere = communityWithMembers();
    $elsewhereSpace = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $elsewhere['community']->id]))->create(['type' => KnowiiSpaceType::Discussion]);
    $otherCommunityPost = Post::factory()->inSpace($elsewhereSpace)->create(['author_id' => $elsewhere['member']->id]);
    $ofOtherCommunity = ModerationCase::factory()->onPost($otherCommunityPost)->create();
    // The admin of this community decides in the other one too: the case is theirs to read, under its own address only
    $elsewhere['community']->users()->attach($this->c['admin'], ['role' => KnowiiCommunityMemberRole::Admin]);
    mcpVisit($this->c['admin'], 'moderation-cases.show', ['moderationCase' => $ofOtherCommunity->cuid, 'communitySlug' => $elsewhere['community']->slug])->assertOk();

    mcpVisit($this->c['moderator'], 'moderation-cases.show', ['moderationCase' => 'nothing-has-this-cuid'])->assertNotFound();
    $answers = [
        mcpVisit($this->c['moderator'], 'moderation-cases.show', ['moderationCase' => $ofModerator->cuid]),
        mcpVisit($this->c['admin'], 'moderation-cases.show', ['moderationCase' => $ofOtherCommunity->cuid]),
        mcpVisit($this->c['member'], 'moderation-cases.show', ['moderationCase' => $ofMember->cuid]),
        mcpVisit($this->c['outsider'], 'moderation-cases.show', ['moderationCase' => $ofMember->cuid]),
    ];

    foreach ($answers as $answer) {
        $answer->assertNotFound();
        expect(str_contains((string) $answer->getContent(), $this->otherModerator->name))->toBeFalse('the answer names the author')
            ->and(str_contains((string) $answer->getContent(), $ofMember->content_copy ?? 'no copy'))->toBeFalse('the answer holds the copy');
    }
});

test('the pages need a community that exists', function () {
    $community = Community::factory()->make(['slug' => 'no-such-community']);
    newBrowser();

    $this->actingAs($this->c['owner'])->get(route('moderation-cases.index', ['communitySlug' => $community->slug]))->assertNotFound();
});

test('the answer of a decision names the next open case, so that the page offers it without a reload', function () {
    $case = mcpCase($this->c['member'], 3);
    $next = mcpCase($this->c['member'], 1);
    Sanctum::actingAs($this->c['moderator'], ['moderation:write']);

    $this->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MODERATION_CASE_DECISION, [
        ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_MODERATION_CASE => $case->cuid,
    ]), ['content_action' => 'kept'])
        ->assertOk()
        ->assertJsonPath('data.status', 'decided')
        ->assertJsonPath('data.result', 'Kept')
        ->assertJsonPath('data.next_case_cuid', $next->cuid)
        ->assertJsonPath('data.can_remove_member', false);
});

test('the count of open reports in an answer of the API needs moderation:read with a token; a session has it', function () {
    mcpCase($this->c['member']);
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid]);

    Sanctum::actingAs($this->c['moderator'], ['communities:read']);
    expect($this->getJson($path)->assertOk()->json('data'))->not->toHaveKey('open_moderation_cases');

    Sanctum::actingAs($this->c['moderator'], ['communities:read', 'moderation:read']);
    expect($this->getJson($path)->assertOk()->json('data.open_moderation_cases'))->toBe(1);

    expect(mcpPage(mcpVisit($this->c['moderator'], 'members.index'))['props']['community']['open_moderation_cases'])->toBe(1);
});

test('what each rule forbids, in the words that the author reads, for the people who decide only (#1480)', function () {
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid]);
    $expected = [];
    foreach (KnowiiModerationGround::cases() as $ground) {
        $expected[$ground->value] = $ground->explanation();
    }

    Sanctum::actingAs($this->c['moderator'], ['communities:read', 'moderation:read']);
    expect($this->getJson($path)->assertOk()->json('data.moderation_rules'))->toBe($expected);
    Sanctum::actingAs($this->c['moderator'], ['communities:read']);
    expect($this->getJson($path)->assertOk()->json('data'))->not->toHaveKey('moderation_rules');
    Sanctum::actingAs($this->c['member'], ['communities:read', 'moderation:read']);
    expect($this->getJson($path)->assertOk()->json('data'))->not->toHaveKey('moderation_rules');

    // The pages with the dialog of a removal
    expect(mcpPage(mcpVisit($this->c['moderator'], 'members.index'))['props']['community']['moderation_rules'])->toBe($expected);
});

test('can_remove_member with a token needs the ability of the decision route that removes a member', function () {
    $case = mcpCase($this->c['member']);
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_MODERATION_CASE, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_MODERATION_CASE => $case->cuid]);

    Sanctum::actingAs($this->c['admin'], ['moderation:read']);
    $this->getJson($path)->assertOk()->assertJsonPath('data.can_remove_member', false);

    Sanctum::actingAs($this->c['admin'], ['moderation:read', 'communities:write']);
    $this->getJson($path)->assertOk()->assertJsonPath('data.can_remove_member', true);
});
