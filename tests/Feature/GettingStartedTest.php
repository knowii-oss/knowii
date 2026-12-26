<?php

use App\ApiRoutes;
use App\Contracts\Chat\DeletesChatMessages;
use App\Contracts\Comments\DeletesComments;
use App\Contracts\Communities\UpdatesGettingStarted;
use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Contracts\CommunityMembers\JoinsCommunities;
use App\Contracts\InviteLinks\JoinsCommunitiesThroughInviteLinks;
use App\Contracts\Notifications\TracksSpaceVisits;
use App\Contracts\Posts\DeletesPosts;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiGettingStartedState;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\Conversation;
use App\Models\InviteLink;
use App\Models\Post;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\GettingStarted;
use App\Support\GettingStartedCard;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;

/*
 * The state of the "Getting started" card (#1398, ADR 0083, design 3.14 to 3.20 and 7.4 to 7.6): one stored state per
 * membership, steps read from the data that exists, `done` stored by a page load, and the routes of the member.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->forceFill(['name' => 'Harbour Of Cards', 'slug' => 'harbour-of-cards', 'join_policy' => KnowiiCommunityJoinPolicy::Open])->save();
    $this->spaceGroup = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $this->welcome = cardSpace('welcome');
    $this->person = User::factory()->withUserProfile()->create();
    $this->person->profile()->update(['headline' => null]);
});

/**
 * A discussion space of the community of the test
 *
 * @param  array<string, mixed>  $attributes
 */
function cardSpace(string $slug, array $attributes = []): Space
{
    return Space::factory()->inGroup(test()->spaceGroup)
        ->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Members, 'name' => ucfirst($slug), 'slug' => $slug, ...$attributes]);
}

function cardLandAt(?Space $space): void
{
    test()->community->forceFill(['landing_space_id' => $space?->id])->save();
}

/**
 * The person of the test joins the community of the test, with the open join
 */
function cardJoin(?Community $community = null): void
{
    app(JoinsCommunities::class)->join(test()->person, $community ?? test()->community);
}

function cardState(?User $user = null, ?Community $community = null): ?string
{
    $value = DB::table('community_members')->where('community_id', ($community ?? test()->community)->id)->where('user_id', ($user ?? test()->person)->id)->value('getting_started');

    return is_string($value) ? $value : null;
}

function cardSetState(?KnowiiGettingStartedState $state, ?User $user = null): void
{
    DB::table('community_members')->where('community_id', test()->community->id)->where('user_id', ($user ?? test()->person)->id)->update(['getting_started' => $state?->value]);
}

/**
 * The steps of the card of the person of the test: done or not, by key
 *
 * @return array<string, bool>
 */
function cardSteps(): array
{
    $card = GettingStarted::of(User::query()->findOrFail(test()->person->id), Community::query()->findOrFail(test()->community->id));

    return array_column($card?->steps ?? [], 'done', 'key');
}

function cardCompleteEveryStep(): void
{
    test()->person->profile()->update(['headline' => 'Grows tomatoes']);
    Post::factory()->inSpace(cardSpace('talk'))->create(['author_id' => test()->person->id]);
}

/**
 * A page as a signed-in person, with fresh models as in a new request
 *
 * @param  array<string, string>  $headers
 */
function cardPage(string $path, ?User $user = null, array $headers = []): TestResponse
{
    return test()->actingAs(User::query()->findOrFail(($user ?? test()->person)->id))->get($path, $headers)->assertOk();
}

function cardHome(?User $user = null): TestResponse
{
    return cardPage('/community/harbour-of-cards', $user);
}

function cardApi(string $method, array $body = [], ?User $user = null, ?Community $community = null): TestResponse
{
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_GETTING_STARTED, [ApiRoutes::PARAM_COMMUNITY => ($community ?? test()->community)->cuid]);

    return test()->actingAs(User::query()->findOrFail(($user ?? test()->person)->id))->json($method, $path, $body);
}

/**
 * Another shared open community, which the person of the test joins
 */
function cardOtherCommunity(string $name): Community
{
    $other = communityWithMembers()['community'];
    $other->forceFill(['name' => $name, 'join_policy' => KnowiiCommunityJoinPolicy::Open])->save();
    cardJoin($other);

    return $other;
}

// ---------------------------------------------------------------------------------------------------------------------
// The stored state
// ---------------------------------------------------------------------------------------------------------------------

test('the table takes the three states and null only, and its check is validated', function () {
    foreach ([null, 'open', 'hidden', 'done'] as $value) {
        DB::table('community_members')->where('user_id', $this->c['member']->id)->update(['getting_started' => $value]);
    }

    expect(DB::table('pg_constraint')->where('conname', 'community_members_getting_started_check')->value('convalidated'))->toBeTrue()
        ->and(fn () => DB::transaction(fn () => DB::table('community_members')->where('user_id', $this->c['member']->id)->update(['getting_started' => 'closed'])))->toThrow(QueryException::class);
});

test('the content has an index on its author and its community', function (string $table) {
    expect(Schema::hasIndex($table, ['author_id', 'community_id']))->toBeTrue();
})->with(['posts', 'comments', 'chat_messages']);

test('each join opens the card', function (string $way) {
    match ($way) {
        'an open join' => cardJoin(),
        'an invitation' => app(AcceptsCommunityInvitations::class)->accept($this->person, $this->community->communityInvitations()->create(['email' => $this->person->email, 'role' => KnowiiCommunityMemberRole::Admin])),
        'an invite link' => app(JoinsCommunitiesThroughInviteLinks::class)->join($this->person, InviteLink::factory()->create(['community_id' => $this->community->id])->token),
    };

    expect(cardState())->toBe('open');
})->with(['an open join', 'an invitation', 'an invite link']);

test('a member who accepts an invitation keeps the state', function (?KnowiiGettingStartedState $state) {
    $member = $this->c['member'];
    cardSetState($state, $member);

    app(AcceptsCommunityInvitations::class)->accept($member, $this->community->communityInvitations()->create(['email' => $member->email, 'role' => KnowiiCommunityMemberRole::Member]));

    expect(cardState($member))->toBe($state?->value);
})->with(['no card' => [null], 'hidden' => [KnowiiGettingStartedState::Hidden], 'done' => [KnowiiGettingStartedState::Done]]);

test('a leave deletes the state, and a return opens a new card', function () {
    cardJoin();
    cardSetState(KnowiiGettingStartedState::Done);
    $this->community->removeUser($this->person);
    expect(CommunityMember::query()->where('user_id', $this->person->id)->exists())->toBeFalse();

    $this->person->unsetRelations();
    cardJoin();

    expect(cardState())->toBe('open');
});

test('a former owner gets no card from a transfer', function () {
    $this->actingAs($this->c['owner'])->postJson(
        ApiRoutes::path(ApiRoutes::COMMUNITY_OWNERSHIP, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]),
        ['member' => $this->c['admin']->cuid, 'password' => 'password'],
    )->assertOk();

    expect(CommunityMember::query()->where('community_id', $this->community->id)->where('user_id', $this->c['owner']->id)->exists())->toBeTrue()
        ->and(cardState($this->c['owner']))->toBeNull();
});

// ---------------------------------------------------------------------------------------------------------------------
// The steps
// ---------------------------------------------------------------------------------------------------------------------

test('a new member has every step to do', function () {
    cardLandAt($this->welcome);
    cardJoin();

    expect(cardSteps())->toBe(['profile' => false, 'landing_space' => false, 'first_post' => false]);
});

test('a picture or a headline that is not blank completes the profile', function (array $user, array $profile, bool $done) {
    cardJoin();
    User::query()->whereKey($this->person->id)->update($user === [] ? ['name' => 'Ada'] : $user);
    $this->person->profile()->update($profile);

    expect(cardSteps()['profile'])->toBe($done);
})->with([
    'a picture' => [['avatar_path' => 'avatars/ada.png'], ['headline' => null], true],
    'a headline' => [[], ['headline' => 'Grows tomatoes'], true],
    'an empty headline' => [[], ['headline' => ''], false],
    'a blank headline' => [[], ['headline' => "  \u{00A0} "], false],
]);

test('a visit of the landing space ticks its step, a visit of another space does not', function () {
    cardLandAt($this->welcome);
    cardJoin();
    app(TracksSpaceVisits::class)->visit($this->person, cardSpace('other'));
    expect(cardSteps()['landing_space'])->toBeFalse();

    app(TracksSpaceVisits::class)->visit($this->person, $this->welcome);
    expect(cardSteps()['landing_space'])->toBeTrue();
});

test('a visit of the landing space by another member does not tick the step', function () {
    cardLandAt($this->welcome);
    cardJoin();

    app(TracksSpaceVisits::class)->visit($this->c['member'], $this->welcome);

    expect(cardSteps()['landing_space'])->toBeFalse();
});

test('a space of another community, stored by hand, is no landing space, also for a member of both', function () {
    $group = SpaceGroup::factory()->create(['community_id' => cardOtherCommunity('Far Harbour')->id]);
    cardLandAt(Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Members]));
    cardJoin();

    expect(array_keys(cardSteps()))->toBe(['profile', 'first_post']);
});

test('the card has two steps without a landing space that the member reads', function (string $case) {
    $groups = ['visibility' => KnowiiSpaceVisibility::Groups];
    cardLandAt(match ($case) {
        'none' => null,
        'not readable' => cardSpace('staff', $groups),
        'shown locked' => cardSpace('paid', [...$groups, 'show_locked' => true]),
        'a link space stored by hand' => cardSpace('site', ['type' => KnowiiSpaceType::Link, 'url' => 'https://example.com/']),
    });
    cardJoin();

    expect(array_keys(cardSteps()))->toBe(['profile', 'first_post']);
})->with(['none', 'not readable', 'shown locked', 'a link space stored by hand']);

test('a change of the landing space changes the step of an open card', function () {
    cardLandAt($this->welcome);
    cardJoin();
    app(TracksSpaceVisits::class)->visit($this->person, $this->welcome);
    expect(cardSteps()['landing_space'])->toBeTrue();

    cardLandAt(cardSpace('second'));

    expect(cardSteps()['landing_space'])->toBeFalse();
});

test('the landing space tells whether the member may write there, by the rule of the space', function (KnowiiSpacePostingPolicy $policy, bool $may) {
    $this->welcome->update(['posting_policy' => $policy]);
    cardLandAt($this->welcome);
    cardJoin();

    cardApi('GET')->assertOk()->assertJsonPath('data.steps.1', [
        'key' => 'landing_space',
        'done' => false,
        'space' => ['cuid' => $this->welcome->cuid, 'name' => 'Welcome', 'slug' => 'welcome', 'type' => 'discussion', 'can_contribute' => $may],
    ]);
})->with(['everyone posts' => [KnowiiSpacePostingPolicy::Members, true], 'the moderators post' => [KnowiiSpacePostingPolicy::Moderators, false]]);

/**
 * The slug of the space that the step "first post" leads to
 */
function cardPostSpace(): ?string
{
    $steps = collect(cardApi('GET')->assertOk()->json('data.steps'));
    expect($steps->firstWhere('key', 'first_post'))->toHaveKeys(['key', 'done']);

    return $steps->firstWhere('key', 'first_post')['space']['slug'] ?? null;
}

test('the first post leads to the landing space, else to the first space of the navigation that takes a post of the member', function () {
    $first = SpaceGroup::factory()->create(['community_id' => $this->community->id, 'position' => 1]);
    $this->spaceGroup->update(['position' => 2]);
    $this->welcome->update(['position' => 5]);
    cardJoin();
    // Not one of these takes a post of this member
    Space::factory()->inGroup($first)->create(['type' => KnowiiSpaceType::Pages, 'visibility' => KnowiiSpaceVisibility::Members, 'slug' => 'library', 'position' => 1]);
    Space::factory()->inGroup($first)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Groups, 'show_locked' => true, 'slug' => 'paid', 'position' => 2]);
    Space::factory()->inGroup($first)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Members, 'posting_policy' => KnowiiSpacePostingPolicy::Moderators, 'slug' => 'news', 'position' => 3]);
    expect(cardPostSpace())->toBe('welcome');

    $chat = cardSpace('talk', ['type' => KnowiiSpaceType::Chat, 'position' => 4]);
    expect(cardPostSpace())->toBe('talk');
    // The order of the groups comes before the order in a group
    Space::factory()->inGroup($first)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Members, 'slug' => 'start', 'position' => 9]);
    expect(cardPostSpace())->toBe('start');

    cardLandAt($chat);
    expect(cardPostSpace())->toBe('talk');
    // A landing space that takes no post of the member
    cardLandAt(Space::query()->where('slug', 'news')->sole());
    expect(cardPostSpace())->toBe('start');
});

test('a landing space where nobody writes posts is not the space of the first post, also when its members may write there', function (KnowiiSpaceType $type) {
    $landing = cardSpace('library', ['type' => $type, 'posting_policy' => KnowiiSpacePostingPolicy::Members, 'position' => 1]);
    $this->welcome->update(['position' => 2]);
    cardLandAt($landing);
    cardJoin();
    expect($this->person->can('contribute', $landing->fresh()))->toBeTrue()
        ->and(cardPostSpace())->toBe('welcome');
})->with([[KnowiiSpaceType::Pages], [KnowiiSpaceType::Course]]);

test('the first post leads nowhere when no space takes a post of the member', function () {
    $this->welcome->update(['posting_policy' => KnowiiSpacePostingPolicy::Moderators]);
    cardSpace('library', ['type' => KnowiiSpaceType::Pages]);
    cardSpace('staff', ['visibility' => KnowiiSpaceVisibility::Groups]);
    $other = cardOtherCommunity('Far Harbour');
    Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $other->id]))->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Members]);
    cardJoin();
    expect(cardPostSpace())->toBeNull();

    // The people who moderate the content post there
    CommunityMember::query()->where('community_id', $this->community->id)->where('user_id', $this->person->id)->sole()->update(['role' => KnowiiCommunityMemberRole::Moderator]);
    expect(cardPostSpace())->toBe('welcome');
});

test('the search for the space of the first post has a fixed number of queries', function (KnowiiSpacePostingPolicy $policy) {
    cardJoin();
    $count = static function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        GettingStarted::of(User::query()->findOrFail(test()->person->id), Community::query()->findOrFail(test()->community->id));
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Free tier']);
    $group->members()->attach($this->person, ['manual' => true]);
    $add = static function (int $n) use ($group, $policy): void {
        $attributes = ['posting_policy' => $policy, 'position' => $n];
        cardSpace("space-{$n}", $attributes);
        cardSpace("closed-{$n}", [...$attributes, 'visibility' => KnowiiSpaceVisibility::Groups]);
        cardSpace("open-{$n}", [...$attributes, 'visibility' => KnowiiSpaceVisibility::Groups])->accessGroups()->attach($group);
    };
    $this->welcome->update(['posting_policy' => $policy]);
    $add(1);
    $few = $count();

    foreach (range(2, 12) as $n) {
        $add($n);
    }
    expect($count())->toBe($few);
})->with([[KnowiiSpacePostingPolicy::Members], [KnowiiSpacePostingPolicy::Moderators]]);

test('the landing space tells its type', function (KnowiiSpaceType $type) {
    $this->welcome->update(['type' => $type]);
    cardLandAt($this->welcome);
    cardJoin();

    cardApi('GET')->assertOk()->assertJsonPath('data.steps.1.space.type', $type->value);
})->with([
    'discussion' => [KnowiiSpaceType::Discussion],
    'chat' => [KnowiiSpaceType::Chat],
    'pages' => [KnowiiSpaceType::Pages],
    'course' => [KnowiiSpaceType::Course],
    'resources' => [KnowiiSpaceType::Resources],
    'events' => [KnowiiSpaceType::Events],
]);

/**
 * A direct message or a notice of the author, in a conversation of the community of the test
 *
 * @param  array<string, mixed>  $state
 */
function cardDirectMessage(User $author, array $state = []): ChatMessage
{
    $community = test()->community;
    $conversation = Conversation::create(['community_id' => $community->id, 'created_by' => $author->id]);

    return ChatMessage::factory()->state(['space_id' => null, 'conversation_id' => $conversation->id, 'community_id' => $community->id, 'author_id' => $author->id, ...$state])->create();
}

test('what the member wrote in the community ticks the first post', function (string $what, bool $done) {
    cardJoin();
    $own = ['author_id' => $this->person->id];
    $talk = cardSpace('talk');
    $chat = cardSpace('chat', ['type' => KnowiiSpaceType::Chat]);
    match ($what) {
        'a post' => Post::factory()->inSpace($talk)->create($own),
        'a comment' => Comment::factory()->onPost(Post::factory()->inSpace($talk)->create())->create($own),
        'a chat message' => ChatMessage::factory()->inSpace($chat)->create($own),
        'a direct message' => cardDirectMessage($this->person),
        'the notice of a leave' => cardDirectMessage($this->person, ['body' => '', 'body_html' => '', 'notice' => ChatMessage::NOTICE_LEFT]),
        'a post of another member' => Post::factory()->inSpace($talk)->create(['author_id' => $this->c['member']->id]),
        'a post in another community' => Post::factory()->create($own),
    };

    expect(cardSteps()['first_post'])->toBe($done);
})->with([
    ['a post', true],
    ['a comment', true],
    ['a chat message', true],
    ['a direct message', true],
    ['the notice of a leave', false],
    ['a post of another member', false],
    ['a post in another community', false],
]);

test('a deleted post or comment does not count, a deleted chat message still counts', function (string $what, bool $done) {
    cardJoin();
    $own = ['author_id' => $this->person->id];
    $member = $this->c['member'];
    $talk = cardSpace('talk');
    if ($what === 'a post' || $what === 'a post with comments of others') {
        $post = Post::factory()->inSpace($talk)->create($own);
        if ($what !== 'a post') {
            Comment::factory()->onPost($post)->create(['author_id' => $member->id]);
        }
        $delete = fn () => app(DeletesPosts::class)->delete($this->person, $post);
    } elseif ($what === 'a chat message') {
        $message = ChatMessage::factory()->inSpace(cardSpace('chat', ['type' => KnowiiSpaceType::Chat]))->create($own);
        $delete = fn () => app(DeletesChatMessages::class)->delete($this->person, $message);
    } else {
        $comment = Comment::factory()->onPost(Post::factory()->inSpace($talk)->create(['author_id' => $member->id]))->create($own);
        if ($what !== 'a comment') {
            Comment::factory()->replyTo($comment)->create(['author_id' => $member->id]);
        }
        $delete = fn () => app(DeletesComments::class)->delete($this->person, $comment);
    }
    expect(cardSteps()['first_post'])->toBeTrue();

    $delete();

    expect(cardSteps()['first_post'])->toBe($done);
})->with([
    ['a post', false],
    ['a post with comments of others', false],
    ['a comment', false],
    ['a comment with replies of others', false],
    ['a chat message', true],
]);

// ---------------------------------------------------------------------------------------------------------------------
// The pages
// ---------------------------------------------------------------------------------------------------------------------

test('the community home shows the open card with its steps', function () {
    cardLandAt($this->welcome);
    cardJoin();

    cardHome()->assertInertia(fn (AssertableInertia $page) => $page->component('Communities/Show')
        ->where('gettingStarted.state', 'open')
        ->has('gettingStarted.steps', 3)
        ->where('gettingStarted.steps.1.space.slug', 'welcome')
        ->where('gettingStarted.done_count', 0)
        ->where('gettingStarted.total', 3)
        ->where('gettingStarted.all_done', false)
        ->missing('gettingStarted.community'));
    expect(cardState())->toBe('open');
});

test('the community home and the dashboard show no card to the owner, to an older member and for a hidden or finished card', function (string $case) {
    $reader = match ($case) {
        'the owner' => $this->c['owner'],
        'an older member' => $this->c['member'],
        default => $this->person,
    };
    if ($reader === $this->person) {
        cardJoin();
        cardCompleteEveryStep();
        cardSetState(KnowiiGettingStartedState::from($case));
    }
    $before = cardState($reader);

    cardHome($reader)->assertInertia(fn (AssertableInertia $page) => $page->where('gettingStarted', null));
    cardPage('/dashboard', $reader)->assertInertia(fn (AssertableInertia $page) => $page->where('gettingStarted', null));

    expect(cardState($reader))->toBe($before);
})->with(['the owner', 'an older member', 'hidden', 'done']);

test('a page load stores done once, shows the finished card one last time, and the card never comes back', function (string $path) {
    cardJoin();
    cardCompleteEveryStep();
    DB::table('community_members')->where('user_id', $this->person->id)->update(['updated_at' => '2026-01-01 00:00:00']);

    cardPage($path)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('gettingStarted.state', 'done')
        ->where('gettingStarted.all_done', true)
        ->has('gettingStarted.steps', 2));
    expect(cardState())->toBe('done')
        ->and(DB::table('community_members')->where('user_id', $this->person->id)->value('updated_at'))->toStartWith('2026-01-01');

    // A step that later reads as not done opens nothing
    Post::query()->where('author_id', $this->person->id)->delete();
    cardPage($path)->assertInertia(fn (AssertableInertia $page) => $page->where('gettingStarted', null));
    expect(cardState())->toBe('done');
})->with(['/community/harbour-of-cards', '/dashboard']);

test('a visit of a browser with an earlier version does not finish the card: the full load that follows shows it', function (string $path) {
    cardJoin();
    cardCompleteEveryStep();
    $user = User::query()->findOrFail($this->person->id);

    $this->actingAs($user)->get($path, ['X-Inertia' => 'true', 'X-Inertia-Version' => 'an-earlier-version'])
        ->assertConflict()->assertHeader('X-Inertia-Location', url($path));
    expect(cardState())->toBe('open');

    $this->flushHeaders();
    cardPage($path)->assertInertia(fn (AssertableInertia $page) => $page->where('gettingStarted.state', 'done')->where('gettingStarted.all_done', true));
    expect(cardState())->toBe('done');
})->with(['/community/harbour-of-cards', '/dashboard']);

test('a reload of other props does not finish the card', function (string $path, string $component, string $props) {
    cardJoin();
    cardCompleteEveryStep();
    $version = cardPage('/community/harbour-of-cards/about')->inertiaPage()['version'] ?? '';

    $page = cardPage($path, null, [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) $version,
        'X-Inertia-Partial-Component' => $component,
        'X-Inertia-Partial-Data' => $props,
    ]);

    expect($page->json('props'))->toHaveKey($props)->not->toHaveKey('gettingStarted')
        ->and(cardState())->toBe('open');
})->with([
    ['/community/harbour-of-cards', 'Communities/Show', 'community'],
    ['/dashboard', 'Dashboard', 'communities'],
]);

/**
 * Another request writes a state right after this one read the steps, before it stores `done`
 */
function cardMeanwhile(KnowiiGettingStartedState $state): void
{
    $ran = false;
    DB::listen(static function (QueryExecuted $query) use ($state, &$ran): void {
        if (! $ran && str_contains($query->sql, 'from "posts"') && str_contains($query->sql, 'exists')) {
            $ran = true;
            cardSetState($state);
        }
    });
}

test('a page load never overwrites a card that the member hid at the same moment', function () {
    cardJoin();
    cardCompleteEveryStep();
    cardMeanwhile(KnowiiGettingStartedState::Hidden);

    $card = app(UpdatesGettingStarted::class)->showOnPage($this->person, $this->community);

    expect($card)->toBeNull()->and(cardState())->toBe('hidden');
});

test('two pages that load at the same moment both show the finished card, and done is stored once', function () {
    cardJoin();
    cardCompleteEveryStep();
    cardMeanwhile(KnowiiGettingStartedState::Done);
    $changed = [];
    DB::listen(static function (QueryExecuted $query) use (&$changed): void {
        if (str_starts_with($query->sql, 'update "community_members"') && in_array('open', $query->bindings, true)) {
            $changed[] = $query->sql;
        }
    });

    $card = app(UpdatesGettingStarted::class)->showOnPage($this->person, $this->community);

    // The update of this page asked for the state `open`, so it changed no row
    expect($card?->state)->toBe(KnowiiGettingStartedState::Done)
        ->and($card?->allDone())->toBeTrue()
        ->and($changed)->toHaveCount(1)
        ->and(cardState())->toBe('done');
});

test('the dashboard shows the newest open card with its community, then the next one', function () {
    $this->travelTo(now()->subDays(2));
    cardJoin();
    $this->travelBack();
    $newest = cardOtherCommunity('Newest Harbour');

    cardPage('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page->component('Dashboard')
        ->where('gettingStarted.state', 'open')
        ->where('gettingStarted.community', ['cuid' => $newest->cuid, 'name' => 'Newest Harbour', 'slug' => $newest->slug])
        ->has('gettingStarted.steps', 2));

    cardApi('PATCH', ['state' => 'hidden'], null, $newest)->assertOk();

    cardPage('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page->where('gettingStarted.community.slug', 'harbour-of-cards'));
});

test('the page "About" gives the card to the member who hid it, and to nobody else', function (?KnowiiGettingStartedState $state) {
    cardJoin();
    cardCompleteEveryStep();
    cardSetState($state);

    cardPage('/community/harbour-of-cards/about')->assertInertia(fn (AssertableInertia $page) => $state === KnowiiGettingStartedState::Hidden
        ? $page->where('gettingStarted.state', 'hidden')->where('gettingStarted.done_count', 2)->where('gettingStarted.total', 2)
        : $page->where('gettingStarted', null));
    expect(cardState())->toBe($state?->value);

    // Another member never gets it
    cardPage('/community/harbour-of-cards/about', $this->c['admin'])->assertInertia(fn (AssertableInertia $page) => $page->where('gettingStarted', null));
})->with(['hidden' => [KnowiiGettingStartedState::Hidden], 'open' => [KnowiiGettingStartedState::Open], 'done' => [KnowiiGettingStartedState::Done], 'no card' => [null]]);

// ---------------------------------------------------------------------------------------------------------------------
// The API
// ---------------------------------------------------------------------------------------------------------------------

test('a read of the card through the API writes nothing', function () {
    cardJoin();
    cardCompleteEveryStep();

    cardApi('GET')->assertOk()->assertJsonPath('data', [
        'state' => 'open',
        'steps' => [
            ['key' => 'profile', 'done' => true],
            ['key' => 'first_post', 'done' => true, 'space' => ['cuid' => $this->welcome->cuid, 'name' => 'Welcome', 'slug' => 'welcome', 'type' => 'discussion', 'can_contribute' => true]],
        ],
        'done_count' => 2,
        'total' => 2,
        'all_done' => true,
    ]);
    $this->getJson(ApiRoutes::path(ApiRoutes::USER_GETTING_STARTED))->assertOk()->assertJsonPath('data.0.all_done', true);

    expect(cardState())->toBe('open');
});

test('a member hides the card, shows it again and finishes it', function () {
    cardJoin();
    cardCompleteEveryStep();

    foreach (['hidden', 'hidden', 'open', 'open', 'done'] as $state) {
        cardApi('PATCH', ['state' => $state])->assertOk()->assertJsonPath('data.state', $state)->assertJsonPath('data.total', 2);
        expect(cardState())->toBe($state);
    }
});

test('done is refused with a step to do or on a hidden card', function (KnowiiGettingStartedState $state, bool $complete, string $message) {
    cardJoin();
    cardSetState($state);
    if ($complete) {
        cardCompleteEveryStep();
    }

    cardApi('PATCH', ['state' => 'done'])->assertConflict()->assertJsonPath('message', $message);

    expect(cardState())->toBe($state->value);
})->with([
    'open, a step to do' => [KnowiiGettingStartedState::Open, false, 'Some steps are not done yet'],
    'hidden, every step done' => [KnowiiGettingStartedState::Hidden, true, 'Show the card again first'],
    'hidden, a step to do' => [KnowiiGettingStartedState::Hidden, false, 'Show the card again first'],
]);

test('a finished card takes no other state, and its steps still tell the data of now', function () {
    cardJoin();
    cardSetState(KnowiiGettingStartedState::Done);

    foreach (['open', 'hidden', 'done'] as $state) {
        cardApi('PATCH', ['state' => $state])->assertUnprocessable()->assertJsonPath('message', 'Getting started is done');
    }

    expect(cardState())->toBe('done');
    cardApi('GET')->assertOk()->assertJsonPath('data.state', 'done')->assertJsonPath('data.done_count', 0)->assertJsonPath('data.all_done', false);
});

test('another value is refused', function (array $body) {
    cardJoin();

    cardApi('PATCH', $body)->assertBadRequest()->assertJsonStructure(['errors' => ['state']]);

    expect(cardState())->toBe('open');
})->with([
    'nothing' => [[]],
    'null' => [['state' => null]],
    'an unknown state' => [['state' => 'closed']],
    'a list' => [['state' => ['open']]],
    'a number' => [['state' => 1]],
]);

test('the refusals come in order: not a member, no card, the value, a finished card', function () {
    // Each request also has the fault of the next refusals
    cardApi('PATCH', ['state' => 'closed'])->assertForbidden();
    cardApi('GET')->assertForbidden();
    foreach (['owner', 'member'] as $who) {
        cardApi('PATCH', ['state' => 'closed'], $this->c[$who])->assertNotFound();
        cardApi('GET', [], $this->c[$who])->assertNotFound();
    }
    cardJoin();
    cardSetState(KnowiiGettingStartedState::Done);
    cardApi('PATCH', ['state' => 'closed'])->assertBadRequest();
});

test('a change locks the membership, then reads the card, then writes', function () {
    cardJoin();
    $statements = [];
    DB::listen(static function (QueryExecuted $query) use (&$statements): void {
        if (str_starts_with($query->sql, 'update "community_members"')) {
            $statements[] = 'write';
        } elseif (str_contains($query->sql, 'from "community_members"')) {
            $statements[] = str_contains($query->sql, 'for update') ? 'lock' : 'read';
        }
    });

    app(UpdatesGettingStarted::class)->update($this->person, $this->community, ['state' => 'hidden']);

    $fromLock = array_slice($statements, (int) array_search('lock', $statements, true));
    expect(array_values(array_unique($fromLock)))->toBe(['lock', 'read', 'write'])->and(end($fromLock))->toBe('write');
});

test('a change and a page load write the card of the member only', function () {
    cardJoin();
    $other = $this->c['member'];
    cardSetState(KnowiiGettingStartedState::Open, $other);

    cardApi('PATCH', ['state' => 'hidden'])->assertOk();
    expect(cardState())->toBe('hidden')->and(cardState($other))->toBe('open');

    cardApi('PATCH', ['state' => 'open'])->assertOk();
    cardCompleteEveryStep();
    cardHome()->assertInertia(fn (AssertableInertia $page) => $page->where('gettingStarted.state', 'done'));
    expect(cardState())->toBe('done')->and(cardState($other))->toBe('open');
});

test('the open cards of the account come newest first, with the steps of the first only', function () {
    $this->travelTo(now()->subDays(3));
    cardJoin();
    $this->travelTo(now()->addDay());
    $second = cardOtherCommunity('Second Harbour');
    $this->travelTo(now()->addDay());
    $third = cardOtherCommunity('Third Harbour');
    $this->travelTo(now()->addHour());
    $hidden = cardOtherCommunity('Hidden Harbour');
    cardApi('PATCH', ['state' => 'hidden'], null, $hidden)->assertOk();

    $cards = $this->getJson(ApiRoutes::path(ApiRoutes::USER_GETTING_STARTED))->assertOk()->json('data');

    expect(array_column(array_column($cards, 'community'), 'cuid'))->toBe([$third->cuid, $second->cuid, $this->community->cuid])
        ->and(array_keys($cards[0]))->toBe(['state', 'community', 'steps', 'done_count', 'total', 'all_done'])
        ->and(array_keys($cards[1]))->toBe(['state', 'community'])
        ->and(array_keys($cards[2]))->toBe(['state', 'community']);

    // Another account reads its own cards only
    $this->actingAs($this->c['member'])->getJson(ApiRoutes::path(ApiRoutes::USER_GETTING_STARTED))->assertOk()->assertJsonPath('data', []);
});

test('of two joins with the same date, the later one comes first', function () {
    $this->freezeSecond();
    cardJoin();
    $later = cardOtherCommunity('Later Harbour');

    expect(array_map(static fn (GettingStartedCard $card): ?int => $card->community?->id, GettingStarted::openOf($this->person)))->toBe([$later->id, $this->community->id])
        ->and(GettingStarted::newestOpenCommunity($this->person)?->id)->toBe($later->id);
});

test('no answer about the members holds the state of a card', function () {
    cardJoin();
    $members = ApiRoutes::path(ApiRoutes::COMMUNITY_MEMBERS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]);
    $list = $this->actingAs($this->c['owner'])->getJson($members)->assertOk();

    expect($list->getContent())->toContain($this->person->cuid)->not->toContain('getting_started')
        ->and(CommunityMember::query()->where('user_id', $this->person->id)->sole()->toArray())->not->toHaveKey('getting_started');
});

test('the number of queries does not grow with the spaces or with the open cards', function () {
    cardLandAt($this->welcome);
    cardJoin();
    $count = static function (Closure $read): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $read(User::query()->findOrFail(test()->person->id));
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };
    $card = static fn (User $user) => GettingStarted::of($user, Community::query()->findOrFail(test()->community->id));
    $list = static fn (User $user) => GettingStarted::openOf($user);

    // The landing space opens to a group, so the read of the groups counts too
    $this->welcome->update(['visibility' => KnowiiSpaceVisibility::Groups]);
    $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Free tier']);
    $this->welcome->accessGroups()->attach($group);
    $group->members()->attach($this->person, ['manual' => true]);
    cardSpace('second');
    cardSpace('third');
    [$few, $one] = [$count($card), $count($list)];
    expect(array_keys(cardSteps()))->toContain('landing_space');

    foreach (range(4, 30) as $n) {
        cardSpace("space-{$n}")->accessGroups()->attach($group);
    }
    expect($count($card))->toBe($few);

    // The newest card is the one of the first community: its steps are the ones that the list reads
    $this->travelTo(now()->subDays(5));
    cardOtherCommunity('Second Harbour');
    cardOtherCommunity('Third Harbour');
    $this->travelBack();
    expect(GettingStarted::openOf($this->person))->toHaveCount(3)
        ->and($count($list))->toBe($one);
});

test('the step of the programs is there only when a published one is marked "Start here", and it is done when the person starts any program of the community (#1864)', function () {
    cardJoin();
    $program = fn (array $attributes): Program => Program::factory()->published()->create(['community_id' => $this->community->id, ...$attributes]);
    $step = fn (): ?array => collect(GettingStarted::of(User::query()->findOrFail($this->person->id), Community::query()->findOrFail($this->community->id))->steps)->firstWhere('key', 'program');
    $other = $program(['title' => 'Not for the start']);
    Program::factory()->create(['community_id' => $this->community->id, 'start_here_for' => 'Nobody yet']);
    Program::factory()->published()->create(['start_here_for' => 'Another community']);
    expect($step())->toBeNull();

    $first = $program(['title' => 'Notes that work', 'start_here_for' => 'You are new', 'position' => 2]);
    expect($step())->toBe(['key' => 'program', 'done' => false, 'programs' => 1, 'program' => ['cuid' => $first->cuid, 'title' => 'Notes that work', 'slug' => $first->slug]])
        ->and(array_keys(cardSteps()))->toBe(['profile', 'program', 'first_post']);

    // Neither the program of another person nor one of another community

    $start = fn (Program $program, User $user) => ProgramEnrolment::query()->create(['user_id' => $user->id, 'community_id' => $this->community->id, 'program_id' => $program->id, 'started_at' => now(), 'last_activity_at' => now()]);
    $start($first, $this->c['member']);
    $elsewhere = Program::factory()->published()->create();
    ProgramEnrolment::query()->create(['user_id' => $this->person->id, 'community_id' => $elsewhere->community_id, 'program_id' => $elsewhere->id, 'started_at' => now(), 'last_activity_at' => now()]);
    expect($step()['done'])->toBeFalse();

    // They chose another program: the step is done, and does not say that they started with the one that is marked
    $start($other, $this->person);
    expect($step())->toBe(['key' => 'program', 'done' => true, 'programs' => 1]);
    $start($first, $this->person);
    expect($step())->toMatchArray(['done' => true, 'program' => ['cuid' => $first->cuid, 'title' => 'Notes that work', 'slug' => $first->slug]]);

    $program(['start_here_for' => 'You read a lot', 'position' => 1]);
    expect($step())->toBe(['key' => 'program', 'done' => true, 'programs' => 2]);
    ProgramEnrolment::query()->where('user_id', $this->person->id)->where('community_id', $this->community->id)->delete();
    expect($step())->toBe(['key' => 'program', 'done' => false, 'programs' => 2]);
});

test('the step of the programs is never there in a personal community (#1864)', function () {
    cardJoin();
    Program::factory()->published()->create(['community_id' => $this->community->id, 'start_here_for' => 'You are new']);
    expect(array_keys(cardSteps()))->toContain('program');

    $this->community->forceFill(['visibility' => KnowiiCommunityVisibility::Personal])->save();
    expect(array_keys(cardSteps()))->not->toContain('program');
});

test('a token reads which program the step is about with programs:read only (#1864)', function (array $abilities, array $keys) {
    cardJoin();
    Program::factory()->published()->create(['community_id' => $this->community->id, 'start_here_for' => 'You are new']);
    Sanctum::actingAs(User::query()->findOrFail($this->person->id), $abilities);

    $steps = $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_GETTING_STARTED, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]))->assertOk()->json('data.steps');
    expect(array_keys(collect($steps)->firstWhere('key', 'program')))->toBe($keys);
})->with([[['user:read', 'programs:read'], ['key', 'done', 'programs', 'program']], [['user:read'], ['key', 'done']]]);

test('an open card adds a fixed number of queries to a page', function (string $path, KnowiiSpacePostingPolicy $policy, int $most) {
    // The landing space opens to a group: the longest way to read the steps. When it takes no post of the member, the card
    // looks for another space
    $this->welcome->update(['visibility' => KnowiiSpaceVisibility::Groups, 'posting_policy' => $policy]);
    $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Free tier']);
    $this->welcome->accessGroups()->attach($group);
    cardLandAt($this->welcome);
    cardJoin();
    $group->members()->attach($this->person, ['manual' => true]);
    // The first page of the day also records the visit
    cardPage($path);
    $added = static function () use ($path): int {
        $counts = [];
        foreach ([null, KnowiiGettingStartedState::Open] as $state) {
            cardSetState($state);
            $user = User::query()->findOrFail(test()->person->id);
            DB::flushQueryLog();
            DB::enableQueryLog();
            test()->actingAs($user)->get($path)->assertOk()
                ->assertInertia(static fn (AssertableInertia $page) => $state === null ? $page->where('gettingStarted', null) : $page->where('gettingStarted.state', 'open'));
            $counts[] = count(DB::getQueryLog());
            DB::disableQueryLog();
        }

        return $counts[1] - $counts[0];
    };

    $few = $added();
    expect($few)->toBeLessThanOrEqual($most);

    foreach (range(2, 30) as $n) {
        cardSpace("space-{$n}")->accessGroups()->attach($group);
    }
    expect($added())->toBe($few);
})->with([
    'the community home' => ['/community/harbour-of-cards', KnowiiSpacePostingPolicy::Members, 10],
    'the dashboard' => ['/dashboard', KnowiiSpacePostingPolicy::Members, 13],
    'the community home, with a search for the first post' => ['/community/harbour-of-cards', KnowiiSpacePostingPolicy::Moderators, 20],
    'the dashboard, with a search for the first post' => ['/dashboard', KnowiiSpacePostingPolicy::Moderators, 23],
]);
