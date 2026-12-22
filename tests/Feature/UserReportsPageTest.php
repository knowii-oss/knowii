<?php

use App\ApiRoutes;
use App\Constants;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\CommunityResource;
use App\Models\Conversation;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\Report;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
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

test('the address of a comment has its anchor; a resource and a profile have their pages', function () {
    $community = $this->c['community'];
    $comment = Comment::factory()->onPost($this->post)->create(['author_id' => $this->c['moderator']->id]);
    $case = ModerationCase::factory()->onPost($this->post)->create();
    $case->forceFill(['item_kind' => 'comment', 'post_id' => null, 'comment_id' => $comment->id, 'item_cuid' => $comment->cuid])->save();
    urpReported($case);
    expect(urpItemUrl())->toBe(route('posts.show', ['communitySlug' => $community->slug, 'spaceSlug' => $this->space->slug, 'postSlug' => $this->post->slug]).'#comment-'.$comment->cuid);

    $resource = CommunityResource::factory()->create(['community_id' => $community->id, 'space_id' => $this->space->id]);
    $case->forceFill(['item_kind' => 'resource', 'comment_id' => null, 'community_resource_id' => $resource->id, 'item_cuid' => $resource->cuid])->save();
    expect(urpItemUrl())->toContain('/'.$this->space->slug.'/');

    $case->forceFill(['item_kind' => 'profile', 'community_resource_id' => null, 'space_id' => null, 'profile_user_id' => $this->c['moderator']->id, 'item_cuid' => $this->c['moderator']->cuid])->save();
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

test('more reports of one kind add no query', function () {
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        urpPage($this->c['member'])->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    urpReported(ModerationCase::factory()->onPost($this->post)->create());
    urpReported(ModerationCase::factory()->onPost(Post::factory()->inSpace($this->space)->create())->create());
    $queries();
    $two = $queries();
    foreach (range(1, 5) as $i) {
        urpReported(ModerationCase::factory()->onPost(Post::factory()->inSpace($this->space)->create())->create());
    }

    expect($queries())->toBe($two);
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
