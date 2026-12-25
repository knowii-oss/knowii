<?php

use App\ApiRoutes;
use App\Constants;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\CommunityResource;
use App\Models\Conversation;
use App\Models\Event;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\Report;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;

/*
 * The page "Your reports" (#1394, slice R3 of the reports design, 6.3 and 11.3): the reports that the person sent, the
 * decisions about their content, the address of a reported item (only for a reporter who reads it today), and the note on
 * the marker that a decision of the team left.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    $this->space = Space::factory()->inGroup($this->group)->create(['visibility' => KnowiiSpaceVisibility::Members]);
    $this->post = Post::factory()->inSpace($this->space)->create(['author_id' => $this->c['moderator']->id]);
});

/**
 * The person of a test, read again: a request must not use the memberships that an earlier one loaded
 */
function urpFresh(User $user): User
{
    return User::query()->findOrFail($user->id);
}

function urpPage(User $user, string $query = ''): TestResponse
{
    return test()->actingAs(urpFresh($user))->get('/user/reports'.$query);
}

function urpReported(ModerationCase $case, ?User $by = null): Report
{
    return Report::factory()->on($case)->by($by ?? test()->c['member'])->create();
}

function urpRemoved(User $author, int $daysAgo = 0, array $state = []): ModerationCase
{
    return ModerationCase::factory()->onPost(Post::factory()->inSpace(test()->space)->create(['author_id' => $author->id]))
        ->decided(KnowiiModerationContentAction::Removed, test()->c['admin'])
        ->create(['decided_at' => now()->subDays($daysAgo), 'closed_at' => now()->subDays($daysAgo), ...$state]);
}

/**
 * The address of the one report of the member, as the list sends it to a page or to a token
 */
function urpItemUrl(): ?string
{
    return urpPage(test()->c['member'])->assertOk()->viewData('page')['props']['reports'][0]['item_url'];
}

test('a visitor signs in first', function () {
    $this->get('/user/reports')->assertRedirect('/login');
});

test('the page shows the reports of the person only, newest first, with the words of the result', function () {
    $old = urpReported(ModerationCase::factory()->onPost($this->post)->kept()->create(['member_removed' => true, 'ground' => 'policy_spam']));
    $old->forceFill(['created_at' => now()->subDay()])->save();
    $new = urpReported(ModerationCase::factory()->onPost(Post::factory()->inSpace($this->space)->create())->create());
    urpReported($new->moderationCase, $this->c['admin']);

    urpPage($this->c['member'])->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Reports/Index')->where('view', 'sent')->where('decisions', [])->where('nextOffset', null)
        ->has('reports', 2)
        ->where('reports.0.cuid', $new->cuid)->where('reports.0.result_label', 'Open')
        ->where('reports.1.cuid', $old->cuid)->where('reports.1.result', 'kept_member_removed')
        ->where('reports.1.result_label', 'Kept, and the author was removed from the community'));
});

test('a person who left the community still reads both lists', function () {
    urpReported(ModerationCase::factory()->onPost($this->post)->create());
    $decision = urpRemoved($this->c['member']);
    $this->c['community']->users()->detach($this->c['member']->id);

    urpPage($this->c['member'])->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->has('reports', 1)->where('reports.0.item_url', null));
    urpPage($this->c['member'], '?view=decisions')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('view', 'decisions')->where('reports', [])->has('decisions', 1)->where('decisions.0.cuid', $decision->cuid));
});

test('the first page of the decisions grows until it holds the decision of the link, for a decision about the person only', function () {
    $mine = collect(range(1, Constants::USER_REPORTS_PAGE_SIZE + 3))->map(fn (int $day) => urpRemoved($this->c['member'], $day));
    $theirs = urpRemoved($this->c['moderator']);
    $count = fn (string $query): int => count(urpPage($this->c['member'], '?view=decisions'.$query)->assertOk()->viewData('page')['props']['decisions']);

    expect($count(''))->toBe(Constants::USER_REPORTS_PAGE_SIZE)
        ->and($count('&decision='.$mine[21]->cuid))->toBe(22)
        ->and($count('&decision='.$mine[0]->cuid))->toBe(Constants::USER_REPORTS_PAGE_SIZE)
        ->and($count('&decision='.$theirs->cuid))->toBe(Constants::USER_REPORTS_PAGE_SIZE)
        ->and($count('&decision[]=x'))->toBe(Constants::USER_REPORTS_PAGE_SIZE);
});

test('the first page of the reports is long enough to hold the report of the link, and only a report of the person (#1480)', function () {
    $mine = [];
    foreach (range(0, 24) as $index) {
        $mine[] = Report::factory()->on(ModerationCase::factory()->onPost($this->post)->gone()->create())->by($this->c['member'])->create(['created_at' => now()->subHours($index)]);
    }
    $theirs = Report::factory()->on(ModerationCase::factory()->onPost($this->post)->gone()->create())->create();
    $count = fn (string $query): int => count(urpPage($this->c['member'], $query)->assertOk()->viewData('page')['props']['reports']);

    expect($count(''))->toBe(Constants::USER_REPORTS_PAGE_SIZE)
        ->and($count('?report='.$mine[21]->cuid))->toBe(22)
        ->and($count('?report='.$mine[0]->cuid))->toBe(Constants::USER_REPORTS_PAGE_SIZE)
        ->and($count('?report='.$theirs->cuid))->toBe(Constants::USER_REPORTS_PAGE_SIZE)
        ->and($count('?report[]=x'))->toBe(Constants::USER_REPORTS_PAGE_SIZE);
});

test('the first page of the decisions has a longest length', function () {
    $decisions = ModerationCase::factory()->onPost($this->post)->decided(KnowiiModerationContentAction::Removed, $this->c['admin'])
        ->count(Constants::USER_REPORTS_MAX_FIRST_PAGE + 1)
        ->sequence(fn (Sequence $sequence) => ['decided_at' => now()->subDays($sequence->index)])
        ->create();
    $count = fn (int $index): int => count(urpPage($this->c['moderator'], '?view=decisions&decision='.$decisions[$index]->cuid)->assertOk()->viewData('page')['props']['decisions']);

    expect($count(Constants::USER_REPORTS_MAX_FIRST_PAGE - 1))->toBe(Constants::USER_REPORTS_MAX_FIRST_PAGE)
        ->and($count(Constants::USER_REPORTS_MAX_FIRST_PAGE))->toBe(Constants::USER_REPORTS_PAGE_SIZE);
});

// --- The address of the item --------------------------------------------------------------------------------------------------

test('the address of a post: null for a marker, an item that is gone, and a reporter who no longer reads the space', function () {
    urpReported(ModerationCase::factory()->onPost($this->post)->create());
    $url = route('posts.show', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => $this->space->slug, 'postSlug' => $this->post->slug]);
    expect(urpItemUrl())->toBe($url);

    $this->space->forceFill(['visibility' => KnowiiSpaceVisibility::Groups])->save();
    expect(urpItemUrl())->toBeNull();
    $this->space->forceFill(['visibility' => KnowiiSpaceVisibility::Members])->save();
    expect(urpItemUrl())->toBe($url);

    $this->post->forceFill(['deleted_at' => now()])->save();
    expect(urpItemUrl())->toBeNull();

    ModerationCase::query()->update(['post_id' => null]);
    expect(urpItemUrl())->toBeNull();
});

test('the address of a comment has its anchor; a resource, an event and a profile have their pages', function () {
    $community = $this->c['community'];
    $comment = Comment::factory()->onPost($this->post)->create(['author_id' => $this->c['moderator']->id]);
    $case = ModerationCase::factory()->onPost($this->post)->create();
    $case->forceFill(['item_kind' => 'comment', 'post_id' => null, 'comment_id' => $comment->id, 'item_cuid' => $comment->cuid])->save();
    urpReported($case);
    expect(urpItemUrl())->toBe(route('posts.show', ['communitySlug' => $community->slug, 'spaceSlug' => $this->space->slug, 'postSlug' => $this->post->slug]).'#comment-'.$comment->cuid);

    $resource = CommunityResource::factory()->create(['community_id' => $community->id, 'space_id' => $this->space->id]);
    $case->forceFill(['item_kind' => 'resource', 'comment_id' => null, 'community_resource_id' => $resource->id, 'item_cuid' => $resource->cuid])->save();
    expect(urpItemUrl())->toContain('/'.$this->space->slug.'/');

    $event = Event::factory()->inSpace($this->space)->create();
    $case->forceFill(['item_kind' => 'event', 'community_resource_id' => null, 'event_id' => $event->id, 'item_cuid' => $event->cuid])->save();
    expect(urpItemUrl())->toBe(route('events.show', ['communitySlug' => $community->slug, 'spaceSlug' => $this->space->slug, 'eventSlug' => $event->slug]));
    // Its host put it back to draft: only the host, the owner and the admins open it
    $event->update(['state' => KnowiiEventState::Draft]);
    expect(urpItemUrl())->toBeNull();

    $case->forceFill(['item_kind' => 'profile', 'event_id' => null, 'space_id' => null, 'profile_user_id' => $this->c['moderator']->id, 'item_cuid' => $this->c['moderator']->cuid])->save();
    expect(urpItemUrl())->toBe(route('members.show', ['communitySlug' => $community->slug, 'username' => $this->c['moderator']->username]));

    $community->users()->detach($this->c['moderator']->id);
    expect(urpItemUrl())->toBeNull();
});

test('the address of a direct message: its conversation, for a participant only, and for a token with messages:read', function () {
    $community = $this->c['community'];
    $conversation = Conversation::query()->create(['community_id' => $community->id, 'created_by' => $this->c['moderator']->id, 'direct_key' => Conversation::directKey($this->c['moderator'], $this->c['member'])]);
    $conversation->participants()->attach([$this->c['moderator']->id, $this->c['member']->id]);
    $message = ChatMessage::factory()->create(['space_id' => null, 'conversation_id' => $conversation->id, 'community_id' => $community->id, 'author_id' => $this->c['moderator']->id]);
    $case = ModerationCase::factory()->onPost($this->post)->create();
    $case->forceFill(['item_kind' => 'direct_message', 'post_id' => null, 'space_id' => null, 'chat_message_id' => $message->id, 'item_cuid' => $message->cuid])->save();
    urpReported($case);
    $url = route('messages.show', ['communitySlug' => $community->slug, 'conversationCuid' => $conversation->cuid]);
    expect(urpItemUrl())->toBe($url);

    $path = ApiRoutes::path(ApiRoutes::USER_REPORTS);
    Sanctum::actingAs(urpFresh($this->c['member']), ['reports:read']);
    $this->getJson($path)->assertOk()->assertJsonPath('data.0.item_url', null);
    Sanctum::actingAs(urpFresh($this->c['member']), ['reports:read', 'messages:read']);
    $this->getJson($path)->assertOk()->assertJsonPath('data.0.item_url', $url);

    $conversation->participants()->detach($this->c['member']->id);
    Sanctum::actingAs(urpFresh($this->c['member']), ['reports:read', 'messages:read']);
    $this->getJson($path)->assertOk()->assertJsonPath('data.0.item_url', null);
});

/**
 * A report of the member on a new item of the kind, by its own author, in its own space (or its own conversation). The
 * member reads a "groups" space through an access group.
 */
function urpReportOf(string $kind, KnowiiSpaceVisibility $visibility): void
{
    ['community' => $community, 'member' => $member] = test()->c;
    $author = User::factory()->create();
    $community->users()->attach($author->id, ['role' => 'member']);
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create(['visibility' => $visibility]);
    if ($visibility === KnowiiSpaceVisibility::Groups) {
        $group = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Group of '.$space->slug]);
        $group->members()->attach($member);
        $space->accessGroups()->attach($group);
    }
    $post = Post::factory()->inSpace($space)->create(['author_id' => $author->id]);
    $resource = fn () => CommunityResource::factory()->create(['community_id' => $community->id, 'space_id' => $space->id]);
    $commentOn = fn (array $subject) => Comment::factory()->onPost($post)->create(['author_id' => $author->id, ...$subject]);
    $message = fn (array $place) => ChatMessage::factory()->create(['community_id' => $community->id, 'author_id' => $author->id, ...$place]);
    $talk = function () use ($community, $author, $member): Conversation {
        $conversation = Conversation::query()->create(['community_id' => $community->id, 'created_by' => $author->id, 'direct_key' => Conversation::directKey($author, $member)]);
        $conversation->participants()->attach([$author->id, $member->id]);

        return $conversation;
    };
    [$itemKind, $column, $item] = match ($kind) {
        'post' => ['post', 'post_id', $post],
        'comment of a post' => ['comment', 'comment_id', $commentOn([])],
        'comment of a resource' => ['comment', 'comment_id', $commentOn(['post_id' => null, 'community_resource_id' => $resource()->id])],
        'comment of an event' => ['comment', 'comment_id', $commentOn(['post_id' => null, 'event_id' => Event::factory()->inSpace($space)->create()->id])],
        'resource' => ['resource', 'community_resource_id', $resource()],
        'event' => ['event', 'event_id', Event::factory()->inSpace($space)->create()],
        'chat message' => ['chat_message', 'chat_message_id', $message(['space_id' => $space->id])],
        'direct message' => ['direct_message', 'chat_message_id', $message(['space_id' => null, 'conversation_id' => $talk()->id])],
        'profile' => ['profile', 'profile_user_id', $author],
    };
    $case = ModerationCase::factory()->onPost($post)->create();
    $case->forceFill(['post_id' => null, 'space_id' => in_array($itemKind, ['direct_message', 'profile'], true) ? null : $space->id,
        'item_kind' => $itemKind, $column => $item->id, 'item_cuid' => $item->cuid])->save();
    urpReported($case);
}

/*
 * Lazy loading throws in the tests, and only from two models on: two reports of a kind, each with its own space and author,
 * show each relation that the page forgets to load.
 */
test('two reports of a kind have their addresses, and more reports add at most the read of the rights of the reader', function (string $kind, KnowiiSpaceVisibility $visibility, int $eachItem) {
    $queries = function (int $rows): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $reports = urpPage($this->c['member'])->assertOk()->viewData('page')['props']['reports'];
        DB::disableQueryLog();
        expect(array_filter(array_column($reports, 'item_url')))->toHaveCount($rows);

        return count(DB::getQueryLog());
    };
    urpReportOf($kind, $visibility);
    urpReportOf($kind, $visibility);
    // The first request can fill a cache
    $queries(2);
    $two = $queries(2);
    foreach (range(1, 4) as $i) {
        urpReportOf($kind, $visibility);
    }

    expect($queries(6) - $two)->toBe(4 * $eachItem);
})->with(function () {
    foreach (['post', 'comment of a post', 'comment of a resource', 'comment of an event', 'resource', 'event', 'chat message'] as $kind) {
        foreach (KnowiiSpaceVisibility::cases() as $visibility) {
            yield $kind.', '.$visibility->value => [$kind, $visibility, $visibility === KnowiiSpaceVisibility::Groups ? 1 : 0];
        }
    }
    yield 'direct message' => ['direct message', KnowiiSpaceVisibility::Members, 1];
    yield 'profile' => ['profile', KnowiiSpaceVisibility::Members, 0];
});

test('a person who left keeps the address of an item in a public space only', function () {
    urpReportOf('post', KnowiiSpaceVisibility::Public);
    urpReportOf('post', KnowiiSpaceVisibility::Members);
    $this->c['community']->users()->detach($this->c['member']->id);

    $urls = array_column(urpPage($this->c['member'])->assertOk()->viewData('page')['props']['reports'], 'item_url');
    expect($urls)->toHaveCount(2)->and($urls[0])->toBeNull()->and($urls[1])->toBeString();
});

// --- The note on a marker (7.1 point 3) ---------------------------------------------------------------------------------------

/**
 * A marker of a comment of the member that a decision removed, on the post of the test
 *
 * @return array{Comment, ModerationCase}
 */
function urpRemovedComment(array $state = []): array
{
    $comment = Comment::factory()->onPost(test()->post)->create(['author_id' => test()->c['member']->id]);
    $comment->forceFill(['deleted_at' => now(), 'body' => '', 'author_id' => null])->save();
    $case = urpRemoved(test()->c['member']);
    $case->forceFill(['item_kind' => 'comment', 'post_id' => null, 'comment_id' => $comment->id, 'item_cuid' => $comment->cuid, ...$state])->save();

    return [$comment, $case];
}

test('the marker names the decision to its author only, on the page and in the API', function () {
    [, $case] = urpRemovedComment();
    $url = route('posts.show', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => $this->space->slug, 'postSlug' => $this->post->slug]);
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_POST_COMMENTS, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid, ApiRoutes::PARAM_POST => $this->post->cuid]);

    $this->actingAs(urpFresh($this->c['member']))->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('comments.0.removal_case_cuid', $case->cuid));
    foreach (['admin', 'owner', 'moderator'] as $who) {
        $this->actingAs(urpFresh($this->c[$who]))->get($url)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('comments.0.removal_case_cuid'));
    }

    // A token also needs the ability of the decisions
    Sanctum::actingAs(urpFresh($this->c['member']), ['posts:read', 'reports:read']);
    $this->getJson($path)->assertOk()->assertJsonPath('data.0.removal_case_cuid', $case->cuid);
    Sanctum::actingAs(urpFresh($this->c['member']), ['posts:read']);
    $this->getJson($path)->assertOk()->assertJsonMissingPath('data.0.removal_case_cuid');
});

test('the marker of a comment of a resource and of an event names the decision to its author only, on the page and in the API', function (string $kind) {
    [$comment, $case] = urpRemovedComment();
    $place = ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => $this->space->slug];
    $parameters = [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid];
    $this->space->forceFill(['type' => $kind === 'resource' ? KnowiiSpaceType::Resources : KnowiiSpaceType::Events])->save();
    if ($kind === 'resource') {
        $subject = CommunityResource::factory()->create(['community_id' => $this->c['community']->id, 'space_id' => $this->space->id]);
        $comment->forceFill(['post_id' => null, 'community_resource_id' => $subject->id])->save();
        $url = route('resources.show', [...$place, 'resourceSlug' => $subject->slug]);
        $path = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_RESOURCE_COMMENTS, [...$parameters, ApiRoutes::PARAM_RESOURCE => $subject->cuid]);
    } else {
        $subject = Event::factory()->inSpace($this->space)->create();
        $comment->forceFill(['post_id' => null, 'event_id' => $subject->id])->save();
        $url = route('events.show', [...$place, 'eventSlug' => $subject->slug]);
        $path = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_COMMENTS, [...$parameters, ApiRoutes::PARAM_EVENT => $subject->cuid]);
    }

    $this->actingAs(urpFresh($this->c['member']))->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('comments.0.removal_case_cuid', $case->cuid));
    $this->actingAs(urpFresh($this->c['admin']))->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('comments', 1)->missing('comments.0.removal_case_cuid'));

    Sanctum::actingAs(urpFresh($this->c['member']), [$kind.'s:read', 'reports:read']);
    $this->getJson($path)->assertOk()->assertJsonPath('data.0.removal_case_cuid', $case->cuid);
    Sanctum::actingAs(urpFresh($this->c['admin']), [$kind.'s:read', 'reports:read']);
    $this->getJson($path)->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.removal_case_cuid');
})->with(['resource', 'event']);

test('a marker of an item that the team kept, or that its author deleted, names no decision', function () {
    urpRemovedComment(['content_action' => KnowiiModerationContentAction::Kept, 'member_removed' => true]);
    $url = route('posts.show', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => $this->space->slug, 'postSlug' => $this->post->slug]);
    $this->actingAs(urpFresh($this->c['member']))->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->missing('comments.0.removal_case_cuid'));

    ModerationCase::query()->delete();
    $this->actingAs(urpFresh($this->c['member']))->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->missing('comments.0.removal_case_cuid'));
});

test('the marker of a removed post names the decision to its author', function () {
    $case = ModerationCase::factory()->onPost($this->post)->decided(KnowiiModerationContentAction::Removed, $this->c['admin'])->create();
    $this->post->forceFill(['deleted_at' => now(), 'author_id' => null])->save();
    $url = route('posts.show', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => $this->space->slug, 'postSlug' => $this->post->slug]);

    $this->actingAs(urpFresh($this->c['moderator']))->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('post.removal_case_cuid', $case->cuid));
    $this->actingAs(urpFresh($this->c['member']))->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->missing('post.removal_case_cuid'));

    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_POST, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid, ApiRoutes::PARAM_POST => $this->post->cuid]);
    Sanctum::actingAs(urpFresh($this->c['moderator']), ['posts:read', 'reports:read']);
    $this->getJson($path)->assertOk()->assertJsonPath('data.removal_case_cuid', $case->cuid);
    Sanctum::actingAs(urpFresh($this->c['member']), ['posts:read', 'reports:read']);
    $this->getJson($path)->assertOk()->assertJsonMissingPath('data.removal_case_cuid');
});

// --- The owner in the community (6.2 point 7) ---------------------------------------------------------------------------------

test('a member gets the owner and whether the owner runs the platform, never the address; no other reader and no list gets them', function () {
    config(['legal.operator_account' => mb_strtoupper($this->c['owner']->email)]);
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid]);
    $this->c['community']->forceFill(['visibility' => 'public'])->save();
    Space::factory()->inGroup($this->group)->create(['visibility' => KnowiiSpaceVisibility::Public]);

    Sanctum::actingAs(urpFresh($this->c['member']), ['communities:read']);
    $answer = $this->getJson($path)->assertOk()->assertJsonPath('data.owner.username', $this->c['owner']->username)->assertJsonPath('data.owner_runs_platform', true);
    expect(mb_strtolower((string) $answer->getContent()))->not->toContain(mb_strtolower($this->c['owner']->email));
    $list = $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITIES))->assertOk();
    expect((string) $list->getContent())->toContain($this->c['community']->cuid)->not->toContain('owner_runs_platform')->not->toContain('"owner"');

    config(['legal.operator_account' => 'someone-else@example.com']);
    $this->getJson($path)->assertOk()->assertJsonPath('data.owner_runs_platform', false);
    config(['legal.operator_account' => '']);
    $this->getJson($path)->assertOk()->assertJsonPath('data.owner_runs_platform', false);

    $page = '/community/'.$this->c['community']->slug;
    foreach ([$this->c['outsider'], null] as $reader) {
        app('auth')->forgetGuards();
        $request = $reader === null ? $this : $this->actingAs(urpFresh($reader));
        expect((string) $request->get($page)->getContent())->not->toContain('owner_runs_platform');
    }
});
