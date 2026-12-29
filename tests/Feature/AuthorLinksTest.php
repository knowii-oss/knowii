<?php

use App\ApiRoutes;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\CommunityResource;
use App\Models\Conversation;
use App\Models\Event as EventModel;
use App\Models\EventAnswer;
use App\Models\Post;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/*
 * `can_open` of an author (#1586): the reader can open the member page of the author. It is true for a reader and an author
 * who are both members of the community now, on every page and in every answer that shows who wrote, hosts or added an item.
 */

beforeEach(function () {
    $this->c = communityWithMembers(KnowiiCommunityVisibility::Public);
    $this->author = User::factory()->withUserProfile()->create();
    $this->c['community']->users()->attach($this->author, ['role' => 'member']);
    $group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    $space = static fn (KnowiiSpaceType $type): Space => Space::factory()->inGroup($group)->create(['type' => $type, 'visibility' => KnowiiSpaceVisibility::Public]);
    $this->discussion = $space(KnowiiSpaceType::Discussion);
    $this->chat = $space(KnowiiSpaceType::Chat);
    $this->library = $space(KnowiiSpaceType::Resources);
    $this->calendar = $space(KnowiiSpaceType::Events);
});

/**
 * One item of each kind by this author, with a comment and a reply on the post
 *
 * @return array{post: Post, comment: Comment, message: ChatMessage, resource: CommunityResource, event: EventModel}
 */
function alItemsOf(User $author): array
{
    $test = test();
    $post = Post::factory()->inSpace($test->discussion)->create(['author_id' => $author->id]);
    $comment = Comment::factory()->onPost($post)->create(['author_id' => $author->id]);
    Comment::factory()->onPost($post)->create(['author_id' => $author->id, 'parent_id' => $comment->id]);
    $message = ChatMessage::factory()->inSpace($test->chat)->create(['author_id' => $author->id]);
    ChatMessage::factory()->inSpace($test->chat)->create(['author_id' => $author->id, 'parent_id' => $message->id]);
    $resource = CommunityResource::factory()->create(['space_id' => $test->library->id, 'community_id' => $test->c['community']->id, 'curator_id' => $author->profile->id]);
    $event = EventModel::factory()->inSpace($test->calendar)->hostedBy($author)->create();

    return ['post' => $post, 'comment' => $comment, 'message' => $message, 'resource' => $resource, 'event' => $event];
}

/**
 * @param  array<string, string>  $more
 */
function alApi(string $route, ?Space $space = null, array $more = []): string
{
    return ApiRoutes::path($route, [ApiRoutes::PARAM_COMMUNITY => test()->c['community']->cuid, ...($space === null ? [] : [ApiRoutes::PARAM_SPACE => $space->cuid]), ...$more]);
}

/**
 * The author of each item that the API and the pages show to this reader (null for a visitor)
 *
 * @param  array{post: Post, comment: Comment, message: ChatMessage, resource: CommunityResource, event: EventModel}  $items
 * @return array<string, array<string, mixed>|null>
 */
function alAuthorsFor(?User $reader, array $items): array
{
    $test = test();
    app('auth')->forgetGuards();
    if ($reader !== null) {
        $test->actingAs($reader->fresh());
    }
    $onPost = [ApiRoutes::PARAM_POST => $items['post']->cuid];
    $json = static fn (string $path, string $key) => $test->getJson($path)->assertOk()->json($key);
    $slugs = ['communitySlug' => $test->c['community']->slug];
    $page = static fn (string $name, array $more, string $key) => data_get($test->get(route($name, [...$slugs, ...$more]))->assertOk()->inertiaProps(), $key);

    $authors = [
        'post' => $json(alApi(ApiRoutes::COMMUNITY_SPACE_POST, $test->discussion, $onPost), 'data.author'),
        'posts' => $json(alApi(ApiRoutes::COMMUNITY_SPACE_POSTS, $test->discussion), 'data.0.author'),
        'newest posts' => $json(alApi(ApiRoutes::COMMUNITY_NEWEST_POSTS), 'data.0.author'),
        'comment' => $json(alApi(ApiRoutes::COMMUNITY_SPACE_POST_COMMENTS, $test->discussion, $onPost), 'data.0.author'),
        'reply' => $json(alApi(ApiRoutes::COMMUNITY_SPACE_POST_COMMENTS, $test->discussion, $onPost), 'data.0.replies.0.author'),
        'resources' => $json(alApi(ApiRoutes::COMMUNITY_SPACE_RESOURCES, $test->library), 'data.0.curator'),
        'resource' => $json(alApi(ApiRoutes::COMMUNITY_SPACE_RESOURCE, $test->library, [ApiRoutes::PARAM_RESOURCE => $items['resource']->cuid]), 'data.curator'),
        'event' => $json(alApi(ApiRoutes::COMMUNITY_SPACE_EVENT, $test->calendar, [ApiRoutes::PARAM_EVENT => $items['event']->cuid]), 'data.host'),
        'page of the posts' => $page('spaces.show', ['spaceSlug' => $test->discussion->slug], 'posts.items.0.author'),
        'page of the post' => $page('posts.show', ['spaceSlug' => $test->discussion->slug, 'postSlug' => $items['post']->slug], 'post.author'),
        'comment on the page of the post' => $page('posts.show', ['spaceSlug' => $test->discussion->slug, 'postSlug' => $items['post']->slug], 'comments.0.author'),
        'page of the resource' => $page('resources.show', ['spaceSlug' => $test->library->slug, 'resourceSlug' => $items['resource']->slug], 'resource.curator'),
        'page of the event' => $page('events.show', ['spaceSlug' => $test->calendar->slug, 'eventSlug' => $items['event']->slug], 'event.host'),
    ];
    // A chat is for people with an account
    if ($reader !== null) {
        $one = [ApiRoutes::PARAM_MESSAGE => $items['message']->cuid];
        $authors += [
            'message' => $json(alApi(ApiRoutes::COMMUNITY_SPACE_MESSAGE, $test->chat, $one), 'data.author'),
            'messages' => $json(alApi(ApiRoutes::COMMUNITY_SPACE_MESSAGES, $test->chat), 'data.0.author'),
            'thread' => $json(alApi(ApiRoutes::COMMUNITY_SPACE_MESSAGE_THREAD, $test->chat, $one), 'data.message.author'),
            'reply in the thread' => $json(alApi(ApiRoutes::COMMUNITY_SPACE_MESSAGE_THREAD, $test->chat, $one), 'data.replies.0.author'),
            'page of the chat' => $page('spaces.show', ['spaceSlug' => $test->chat->slug], 'chat.messages.0.author'),
        ];
    }

    return $authors;
}

test('a member can open the author who is a member, in every answer and on every page', function (string $reader) {
    foreach (alAuthorsFor($this->c[$reader], alItemsOf($this->author)) as $place => $author) {
        expect($author['can_open'] ?? null)->toBe(true, $place);
    }
})->with(['owner', 'moderator', 'member']);

test('the owner without a membership row, a member who hides from the list and a blocked member can be opened', function (string $who) {
    $author = $who === 'owner' ? $this->c['owner'] : $this->author;
    match ($who) {
        'hidden' => $author->forceFill(['show_in_member_list' => false])->save(),
        'blocked' => $this->c['member']->blockedUsers()->attach($author->id),
        default => expect($this->c['community']->users()->whereKey($author->id)->exists())->toBeFalse(),
    };

    foreach (alAuthorsFor($this->c['member'], alItemsOf($author)) as $place => $found) {
        expect($found['can_open'] ?? null)->toBe(true, $place);
    }
    // The page of the member opens for the same reader
    $this->actingAs($this->c['member'])->get(route('members.show', ['communitySlug' => $this->c['community']->slug, 'username' => $author->username]))->assertOk();
})->with(['owner', 'hidden', 'blocked']);

test('an author who left the community cannot be opened, and nothing else changes in the author', function () {
    $items = alItemsOf($this->author);
    $before = alAuthorsFor($this->c['member'], $items);
    app(LeavesCommunities::class)->leave($this->author->fresh(), $this->c['community']);

    foreach (alAuthorsFor($this->c['member'], $items) as $place => $author) {
        expect($author)->toBe([...$before[$place], 'can_open' => false], $place);
    }
    $this->actingAs($this->c['member'])->get(route('members.show', ['communitySlug' => $this->c['community']->slug, 'username' => $this->author->username]))->assertNotFound();
});

test('a visitor and a person who is not a member get the author without the field', function (?string $reader) {
    foreach (alAuthorsFor($reader === null ? null : $this->c[$reader], alItemsOf($this->author)) as $place => $author) {
        expect(array_keys($author))->toBe(['cuid', 'name', 'username', 'avatar_url'], $place);
    }
})->with(['a visitor' => null, 'a person who is not a member' => 'outsider']);

test('the item of a deleted account has no author', function () {
    $items = alItemsOf($this->author);
    $items['post']->forceFill(['author_id' => null])->save();
    $items['message']->forceFill(['author_id' => null])->save();
    $items['event']->forceFill(['host_id' => null])->save();
    $items['resource']->forceFill(['curator_id' => null])->save();
    $authors = alAuthorsFor($this->c['member'], $items);

    foreach (['post', 'posts', 'message', 'thread', 'event', 'resource', 'resources', 'page of the post'] as $place) {
        expect($authors[$place])->toBeNull($place);
    }
    // The others on the same page keep theirs
    expect($authors['comment']['can_open'])->toBeTrue()->and($authors['reply in the thread']['can_open'])->toBeTrue();
});

test('a membership in another community does not open the author', function () {
    $items = alItemsOf($this->author);
    $other = communityWithMembers();
    $other['community']->users()->attach([$this->author->id, $this->c['member']->id], ['role' => 'member']);
    app(LeavesCommunities::class)->leave($this->author->fresh(), $this->c['community']);

    foreach (alAuthorsFor($this->c['member'], $items) as $place => $author) {
        expect($author['can_open'])->toBe(false, $place);
    }
});

test('the answer for a new or a changed item holds the field, so the live item is the one of the page', function () {
    $post = Post::factory()->inSpace($this->discussion)->create(['author_id' => $this->author->id]);
    $this->actingAs($this->c['member']);
    $comments = alApi(ApiRoutes::COMMUNITY_SPACE_POST_COMMENTS, $this->discussion, [ApiRoutes::PARAM_POST => $post->cuid]);
    $messages = alApi(ApiRoutes::COMMUNITY_SPACE_MESSAGES, $this->chat);

    foreach ([$comments, $messages] as $path) {
        $cuid = $this->postJson($path, ['body' => 'Mine'])->assertCreated()->assertJsonPath('data.author.can_open', true)->json('data.cuid');
        $this->patchJson($path.'/'.$cuid, ['body' => 'Mine again'])->assertOk()->assertJsonPath('data.author.can_open', true);
    }
    $this->postJson(alApi(ApiRoutes::COMMUNITY_SPACE_POSTS, $this->discussion), ['title' => 'My first post', 'body' => 'Hello'])
        ->assertCreated()->assertJsonPath('data.author.can_open', true);
});

test('a direct message: the other person, until they leave the community', function () {
    $conversation = Conversation::query()->create(['community_id' => $this->c['community']->id, 'created_by' => $this->c['member']->id]);
    $conversation->participants()->attach([$this->c['member']->id, $this->author->id]);
    ChatMessage::factory()->create(['space_id' => null, 'conversation_id' => $conversation->id, 'community_id' => $this->c['community']->id, 'author_id' => $this->author->id]);
    $path = alApi(ApiRoutes::COMMUNITY_CONVERSATION_MESSAGES, null, [ApiRoutes::PARAM_CONVERSATION => $conversation->cuid]);

    $this->actingAs($this->c['member'])->getJson($path)->assertOk()->assertJsonPath('data.0.author.can_open', true);
    $this->c['community']->users()->detach($this->author->id);
    $this->actingAs($this->c['member'])->getJson($path)->assertOk()->assertJsonPath('data.0.author.can_open', false);
});

test('a page asks one query for its authors, and the same number of queries for 3 and for 30 authors', function (string $place) {
    $post = Post::factory()->inSpace($this->discussion)->create(['author_id' => $this->author->id, 'created_at' => now()->addMinute()]);
    $message = ChatMessage::factory()->inSpace($this->chat)->create(['author_id' => $this->author->id]);
    $people = function (int $count): array {
        $users = User::factory()->withUserProfile()->count($count)->create();
        $this->c['community']->users()->attach($users->modelKeys(), ['role' => 'member']);

        return $users->all();
    };
    $resource = CommunityResource::factory()->create(['space_id' => $this->library->id, 'community_id' => $this->c['community']->id, 'curator_id' => $this->author->profile->id]);
    $event = EventModel::factory()->inSpace($this->calendar)->hostedBy($this->author)->create();
    $add = fn (User $author) => match ($place) {
        // The thread is by another member than its reply
        'the page of a post' => Comment::factory()->onPost($post)->create(['author_id' => $author->id, 'parent_id' => Comment::factory()->onPost($post)->create(['author_id' => $this->c['admin']->id])->id]),
        'the page of a resource' => Comment::factory()->create(['post_id' => null, 'community_resource_id' => $resource->id, 'community_id' => $this->c['community']->id, 'author_id' => $author->id]),
        'the page of an event' => Comment::factory()->onEvent($event)->create(['author_id' => $author->id]),
        'the comments in the API' => Comment::factory()->onPost($post)->create(['author_id' => $author->id]),
        'a thread' => ChatMessage::factory()->inSpace($this->chat)->create(['author_id' => $author->id, 'parent_id' => $message->id]),
        'the page of a chat' => ChatMessage::factory()->inSpace($this->chat)->create(['author_id' => $author->id]),
        'the resources' => CommunityResource::factory()->create(['space_id' => $this->library->id, 'community_id' => $this->c['community']->id, 'curator_id' => $author->profile->id]),
        'the events' => EventModel::factory()->inSpace($this->calendar)->hostedBy($author)->create(),
        default => Post::factory()->inSpace($this->discussion)->create(['author_id' => $author->id]),
    };
    $all = ['limit' => 100];
    $path = match ($place) {
        'the page of a post' => route('posts.show', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => $this->discussion->slug, 'postSlug' => $post->slug]),
        'the page of a resource' => route('resources.show', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => $this->library->slug, 'resourceSlug' => $resource->slug]),
        'the page of an event' => route('events.show', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => $this->calendar->slug, 'eventSlug' => $event->slug]),
        'the comments in the API' => alApi(ApiRoutes::COMMUNITY_SPACE_POST_COMMENTS, $this->discussion, [ApiRoutes::PARAM_POST => $post->cuid]),
        'a thread' => alApi(ApiRoutes::COMMUNITY_SPACE_MESSAGE_THREAD, $this->chat, [ApiRoutes::PARAM_MESSAGE => $message->cuid]),
        'the page of a chat' => route('spaces.show', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => $this->chat->slug]),
        'the resources' => alApi(ApiRoutes::COMMUNITY_SPACE_RESOURCES, $this->library).'?'.http_build_query($all),
        'the events' => alApi(ApiRoutes::COMMUNITY_SPACE_EVENTS, $this->calendar).'?'.http_build_query($all),
        default => alApi(ApiRoutes::COMMUNITY_SPACE_POSTS, $this->discussion).'?'.http_build_query($all),
    };
    $read = function () use ($path): array {
        $this->actingAs(User::query()->findOrFail($this->c['member']->id));
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($path)->assertOk();
        DB::disableQueryLog();
        $queries = array_column(DB::getQueryLog(), 'query');

        return ['all' => count($queries), 'authors' => count(array_filter($queries, static fn (string $query): bool => str_contains($query, 'union') && str_contains($query, 'community_members')))];
    };

    array_map($add, $people(3));
    // The first request of a test warms the caches
    $read();
    $three = $read();
    array_map($add, $people(27));

    expect($three['authors'])->toBe(1)->and($read())->toBe($three);
})->with(['the page of a post', 'the page of a resource', 'the page of an event', 'the comments in the API', 'a thread', 'the page of a chat', 'the resources', 'the events', 'the posts in the API']);

test('the home of a community asks one query for the authors of its resources and its events', function () {
    // The resource and the event are by two different members
    alItemsOf($this->author)['event']->delete();
    alItemsOf($this->c['admin'])['resource']->delete();
    $this->actingAs($this->c['member']);
    DB::enableQueryLog();
    $props = $this->get(route('communities.show', ['communitySlug' => $this->c['community']->slug]))->assertOk()->inertiaProps();
    $queries = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => str_contains($query, 'union') && str_contains($query, 'community_members'));

    expect($props['recentResources'][0]['curator']['can_open'])->toBeTrue()
        ->and($props['nextEvents'][0]['host']['can_open'])->toBeTrue()
        ->and($queries)->toHaveCount(1);
});

test('"My events" answers for each community on its own, with one query for the hosts', function () {
    $other = communityWithMembers();
    $other['community']->users()->attach([$this->author->id, $this->c['member']->id], ['role' => 'member']);
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $other['community']->id]))->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Members]);
    $here = EventModel::factory()->inSpace($this->calendar)->hostedBy($this->author)->create();
    $there = EventModel::factory()->inSpace($space)->hostedBy($this->author)->create();
    foreach ([$here, $there] as $event) {
        EventAnswer::factory()->to($event)->of($this->c['member'])->state(['answer' => 'yes'])->create();
    }
    // The host leaves one of the two communities, and the reader stays in both
    $this->c['community']->users()->detach($this->author->id);

    $this->actingAs($this->c['member']->fresh());
    DB::enableQueryLog();
    $hosts = collect($this->getJson(ApiRoutes::path(ApiRoutes::USER_EVENTS))->assertOk()->json('data'))->pluck('host.can_open', 'cuid');
    $queries = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => str_contains($query, 'union') && str_contains($query, 'community_members'));

    expect($hosts->all())->toEqual([$here->cuid => false, $there->cuid => true])->and($queries)->toHaveCount(1);
});

test('each reply of a thread names the first message', function () {
    $message = alItemsOf($this->author)['message'];
    $path = alApi(ApiRoutes::COMMUNITY_SPACE_MESSAGE_THREAD, $this->chat, [ApiRoutes::PARAM_MESSAGE => $message->cuid]);

    $this->actingAs($this->c['member'])->getJson($path)->assertOk()
        ->assertJsonPath('data.message.parent_cuid', null)
        ->assertJsonPath('data.replies.0.parent_cuid', $message->cuid);
});

test('the creator of an event has the field too, on the page with one query for the host and the creator', function () {
    $event = EventModel::factory()->inSpace($this->calendar)->hostedBy($this->author)->create(['created_by' => $this->c['admin']->id]);
    $url = route('events.show', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => $this->calendar->slug, 'eventSlug' => $event->slug]);
    $creator = fn (): mixed => data_get($this->actingAs($this->c['owner']->fresh())->get($url)->assertOk()->inertiaProps(), 'event.created_by.can_open');

    DB::enableQueryLog();
    expect($creator())->toBeTrue();
    $queries = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => str_contains($query, 'union') && str_contains($query, 'community_members'));
    expect($queries)->toHaveCount(1);

    $this->c['community']->users()->detach($this->c['admin']->id);
    expect($creator())->toBeFalse();
});

test('a resource shows the picture of the member who added it, as a post shows the one of its author', function () {
    $this->author->forceFill(['avatar_path' => 'avatars/x/y.webp', 'avatar_disk' => 'public'])->save();

    foreach (['a visitor' => null, 'a member' => $this->c['member']] as $who => $reader) {
        $authors = alAuthorsFor($reader, $items ??= alItemsOf($this->author));
        foreach (['post', 'resource', 'resources', 'page of the resource'] as $place) {
            expect($authors[$place]['avatar_url'])->toBe(Storage::disk('public')->url('avatars/x/y.webp'), $who.', '.$place);
        }
    }
});

test('a token gets the field with the ability of the member list only, and the rest of the author in both cases', function (string $kind, string $ability) {
    $items = alItemsOf($this->author);
    [$paths, $key] = match ($kind) {
        'post' => [[
            alApi(ApiRoutes::COMMUNITY_SPACE_POST, $this->discussion, [ApiRoutes::PARAM_POST => $items['post']->cuid]) => 'data',
            alApi(ApiRoutes::COMMUNITY_SPACE_POSTS, $this->discussion) => 'data.0',
        ], 'author'],
        'comment' => [[alApi(ApiRoutes::COMMUNITY_SPACE_POST_COMMENTS, $this->discussion, [ApiRoutes::PARAM_POST => $items['post']->cuid]) => 'data.0'], 'author'],
        'chat message' => [[
            alApi(ApiRoutes::COMMUNITY_SPACE_MESSAGE, $this->chat, [ApiRoutes::PARAM_MESSAGE => $items['message']->cuid]) => 'data',
            alApi(ApiRoutes::COMMUNITY_SPACE_MESSAGES, $this->chat) => 'data.0',
            alApi(ApiRoutes::COMMUNITY_SPACE_MESSAGE_THREAD, $this->chat, [ApiRoutes::PARAM_MESSAGE => $items['message']->cuid]) => 'data.replies.0',
        ], 'author'],
        'resource' => [[
            alApi(ApiRoutes::COMMUNITY_SPACE_RESOURCE, $this->library, [ApiRoutes::PARAM_RESOURCE => $items['resource']->cuid]) => 'data',
            alApi(ApiRoutes::COMMUNITY_SPACE_RESOURCES, $this->library) => 'data.0',
        ], 'curator'],
        default => [[
            alApi(ApiRoutes::COMMUNITY_SPACE_EVENT, $this->calendar, [ApiRoutes::PARAM_EVENT => $items['event']->cuid]) => 'data',
            alApi(ApiRoutes::COMMUNITY_SPACE_EVENTS, $this->calendar) => 'data.0',
        ], 'host'],
    };
    $read = function (array $abilities) use ($paths, $key): array {
        app('auth')->forgetGuards();
        Sanctum::actingAs($this->c['member']->fresh(), $abilities);

        return array_map(fn (string $path, string $item): mixed => $this->getJson($path)->assertOk()->json($item.'.'.$key), array_keys($paths), $paths);
    };

    $with = $read([$ability, 'communities:read']);
    $without = $read([$ability]);
    foreach ($with as $i => $author) {
        expect($author)->toHaveKey('can_open', true)
            ->and([...$without[$i], 'can_open' => true])->toBe($author)
            ->and($without[$i])->not->toHaveKey('can_open');
    }
})->with([
    ['post', 'posts:read'],
    ['comment', 'posts:read'],
    ['chat message', 'chat:read'],
    ['resource', 'resources:read'],
    ['event', 'events:read'],
]);
