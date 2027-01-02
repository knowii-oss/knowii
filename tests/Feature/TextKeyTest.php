<?php

use App\Contracts\Chat\CreatesChatMessages;
use App\Contracts\Comments\DeletesComments;
use App\Contracts\Notifications\Notifies;
use App\Contracts\Posts\CreatesPosts;
use App\Contracts\Posts\DeletesPosts;
use App\Contracts\Retention\PrunesExpiredData;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Exceptions\ConflictException;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\CommunityResource;
use App\Models\Conversation;
use App\Models\Event;
use App\Models\Page;
use App\Models\Post;
use App\Models\Space;
use App\Models\User;
use App\Support\TextKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Testing\TestResponse;

/*
 * A text that a person sends again with the same key is saved once (ADR 0109, App\Support\TextKey)
 */

beforeEach(function () {
    Queue::fake();
    $this->c = communityWithMembers();
    $this->actingAs($this->c['member']);
});

function textKeySpace(KnowiiSpaceType $type): Space
{
    return Space::factory()->create(['community_id' => test()->c['community']->id, 'type' => $type]);
}

function textKeyPath(Space $space, string $rest): string
{
    return '/api/v1/communities/'.test()->c['community']->cuid."/spaces/{$space->cuid}/{$rest}";
}

/**
 * @param  array<string, string|bool|list<string>>  $text
 */
function textKeySend(string $path, array $text, ?string $key = 'key-1'): TestResponse
{
    return test()->postJson($path, $text, $key === null ? [] : [TextKey::HEADER => $key]);
}

function keyOfText(): TextKey
{
    return TextKey::of(Request::create('/', server: ['HTTP_IDEMPOTENCY_KEY' => 'key-1']));
}

/**
 * Each route that saves a new text: its address, a text, another text, and the model of what it saves
 *
 * @return array<string, array{Closure(): array{string, array<string, string|bool|list<string>>, array<string, string|bool|list<string>>, class-string<Model>}}>
 */
function textKeyRoutes(): array
{
    $words = [['body' => 'Hello'], ['body' => 'Hello all']];
    $comment = static fn (KnowiiSpaceType $type, string $rest, Closure $item): Closure => static function () use ($type, $rest, $item, $words): array {
        $space = textKeySpace($type);

        return [textKeyPath($space, $rest.'/'.$item($space)->cuid.'/comments'), ...$words, Comment::class];
    };
    $member = static fn (): string => test()->c['moderator']->cuid;

    return [
        'PostApiController@store' => [static fn (): array => [textKeyPath(textKeySpace(KnowiiSpaceType::Discussion), 'posts'), ['title' => 'A post', ...$words[0]], ['title' => 'A post', ...$words[1]], Post::class]],
        'CommentApiController@store' => [$comment(KnowiiSpaceType::Discussion, 'posts', static fn (Space $space): Post => Post::factory()->create(['space_id' => $space->id, 'community_id' => $space->community_id]))],
        'CommunityResourceCommentApiController@store' => [$comment(KnowiiSpaceType::Resources, 'resources', static fn (Space $space): CommunityResource => CommunityResource::factory()->create(['space_id' => $space->id, 'community_id' => $space->community_id]))],
        'EventCommentApiController@store' => [$comment(KnowiiSpaceType::Events, 'events', static fn (Space $space): Event => Event::factory()->inSpace($space)->create(['state' => KnowiiEventState::Published]))],
        'PageCommentApiController@store' => [$comment(KnowiiSpaceType::Course, 'pages', static fn (Space $space): Page => Page::factory()->inSpace($space)->create())],
        'ChatMessageApiController@store' => [static fn (): array => [textKeyPath(textKeySpace(KnowiiSpaceType::Chat), 'messages'), ...$words, ChatMessage::class]],
        'EventMessageApiController@store' => [static function () use ($words): array {
            roomsSetUp(test()->target);
            roomOpen();
            roomEnter('member');
            test()->actingAs(test()->c['member']);

            return ['/api/v1/communities/'.test()->event->community->cuid.'/spaces/'.test()->event->space->cuid.'/events/'.test()->event->cuid.'/messages', ...$words, ChatMessage::class];
        }],
        'ConversationApiController@store' => [static fn (): array => ['/api/v1/communities/'.test()->c['community']->cuid.'/conversations', ['participant_cuids' => [$member()], ...$words[0]], ['participant_cuids' => [$member()], ...$words[1]], ChatMessage::class]],
        'ConversationApiController@send' => [static function () use ($member, $words): array {
            $path = '/api/v1/communities/'.test()->c['community']->cuid.'/conversations';
            $conversation = textKeySend($path, ['participant_cuids' => [$member()], 'body' => 'First'], null)->json('data.cuid');
            // What the test counts starts after it
            ChatMessage::query()->whereNotNull('conversation_id')->update(['created_at' => now()->subHour()]);

            return ["{$path}/{$conversation}/messages", ...$words, ChatMessage::class];
        }],
        'CommunityResourceApiController@store' => [static fn (): array => [textKeyPath(textKeySpace(KnowiiSpaceType::Resources), 'resources'), ['url' => 'https://93.184.215.14/a', 'level' => 'beginner'], ['url' => 'https://93.184.215.14/b', 'level' => 'beginner'], CommunityResource::class]],
    ];
}

test('the same key gives the first result, saves nothing and tells nobody again, and another text gets a refusal', function (Closure $route) {
    [$path, $text, $other, $model] = $route();
    $count = static fn (): int => $model::query()->where('created_at', '>', now()->subMinute())->count();
    $before = $count();

    $told = 0;
    $tells = static function () use (&$told): void {
        $told++;
    };
    EventFacade::listen('App\Events\*', $tells);
    $this->mock(Notifies::class)->shouldIgnoreMissing()->allows('notify')->andReturnUsing($tells);

    $first = textKeySend($path, $text)->assertCreated();
    $toldAtFirst = [$told, count(array_merge(...array_values(Queue::pushedJobs())))];
    // A job that is unique goes out again after its end
    Cache::flushLocks();
    $second = textKeySend($path, $text)->assertCreated();
    expect($told)->toBeGreaterThan(0)->and([$told, count(array_merge(...array_values(Queue::pushedJobs())))])->toBe($toldAtFirst);

    expect($second->json('data.cuid'))->toBe($first->json('data.cuid'))
        ->and($second->json('data'))->toEqual($first->json('data'))
        ->and($count())->toBe($before + 1);

    textKeySend($path, $other)->assertConflict()
        ->assertJsonPath('message', TextKey::OTHER_TEXT_MESSAGE)
        ->assertJsonPath('category', 'business')
        // The item that the route gives: a first direct message gives its conversation
        ->assertJsonPath('metadata.saved_cuid', $first->json('data.cuid'));
    expect($count())->toBe($before + 1);

    textKeySend($path, $other, 'key-2')->assertCreated();
    expect($count())->toBe($before + 2);

    // No key: each request is a new text
    if ($model !== CommunityResource::class) {
        textKeySend($path, $text, null)->assertCreated();
        expect($count())->toBe($before + 3)->and(DB::table('sent_texts')->count())->toBe(2);
    }
})->with(textKeyRoutes());

test('every route that saves a new text takes the key, and this file has each of them', function () {
    $takes = collect(RouteFacade::getRoutes()->getRoutes())->filter(static fn (Route $route): bool => TextKey::isAmong($route->signatureParameters()));
    expect($takes->map(static fn (Route $route): string => class_basename($route->getActionName()))->sort()->values()->all())
        ->toBe(collect(array_keys(textKeyRoutes()))->sort()->values()->all());
});

test('the key of another person is a key of its own, and says nothing', function () {
    $path = textKeyPath(textKeySpace(KnowiiSpaceType::Chat), 'messages');
    $mine = textKeySend($path, ['body' => 'Mine'])->json('data.cuid');

    $this->actingAs($this->c['moderator']);
    $theirs = textKeySend($path, ['body' => 'Theirs'])->assertCreated()->json('data');

    expect($theirs['cuid'])->not->toBe($mine)->and($theirs['body'])->toBe('Theirs');
});

test('the same key in another place is another text, and the answer does not name the first place', function () {
    textKeySend(textKeyPath(textKeySpace(KnowiiSpaceType::Chat), 'messages'), ['body' => 'Hello'])->assertCreated();

    textKeySend(textKeyPath(textKeySpace(KnowiiSpaceType::Chat), 'messages'), ['body' => 'Hello'])
        ->assertConflict()->assertJsonPath('message', TextKey::GONE_MESSAGE)->assertJsonPath('metadata', null);
    expect(ChatMessage::query()->count())->toBe(1);
});

test('a try that failed leaves the key free', function (Closure $failure, int $status) {
    $space = textKeySpace(KnowiiSpaceType::Discussion);
    $repair = $failure($space);
    $path = textKeyPath($space, 'posts');
    textKeySend($path, ['title' => 'A post', 'body' => 'Hello'])->assertStatus($status);
    expect(DB::table('sent_texts')->count())->toBe(0)->and(Post::query()->count())->toBe(0);

    $repair();
    textKeySend($path, ['title' => 'A post', 'body' => 'Other words'])->assertCreated();
    expect(Post::query()->count())->toBe(1);
})->with([
    'no right' => [function (Space $space): Closure {
        $space->update(['posting_policy' => KnowiiSpacePostingPolicy::Moderators]);

        return fn () => $space->update(['posting_policy' => KnowiiSpacePostingPolicy::Members]);
    }, 403],
    'a failure of the server, after the line of the key' => [function (): Closure {
        $fails = true;
        Post::created(static function () use (&$fails): void {
            throw_if($fails, new RuntimeException('The disk is full'));
        });

        return function () use (&$fails): void {
            $fails = false;
        };
    }, 500],
]);

test('a second try asks for the right again, and no text comes back without it', function (Closure $change, int $status) {
    $space = textKeySpace(KnowiiSpaceType::Discussion);
    $path = textKeyPath($space, 'posts');
    $post = Post::query()->where('cuid', textKeySend($path, ['title' => 'A post', 'body' => 'Hello'])->json('data.cuid'))->firstOrFail();
    $change($space, $post);
    $count = Post::query()->count();
    // The rights of now, and not the ones of the last request
    $this->actingAs($this->c['member']->fresh());

    $answer = textKeySend($path, ['title' => 'A post', 'body' => 'Hello'])->assertStatus($status);

    expect($answer->json('data'))->toBeNull()->and($answer->getContent())->not->toContain($post->cuid)
        ->and(Post::query()->count())->toBe($count);
})->with([
    'the person left the community' => [fn (Space $space) => $space->community->users()->detach(test()->c['member']->id), 404],
    'the post was deleted' => [fn (Space $space, Post $post) => app(DeletesPosts::class)->delete(test()->c['member'], $post), 409],
    'the post is a marker' => [function (Space $space, Post $post): void {
        Comment::factory()->create(['post_id' => $post->id, 'community_id' => $space->community_id, 'author_id' => test()->c['owner']->id]);
        app(DeletesPosts::class)->delete(test()->c['member'], $post);
    }, 409],
    'the person has no access to the space any more' => [fn (Space $space) => $space->update(['visibility' => KnowiiSpaceVisibility::Groups]), 403],
    'the team deleted the post' => [fn (Space $space, Post $post) => app(DeletesPosts::class)->delete(test()->c['moderator'], $post, ['ground' => 'policy_spam']), 409],
    'the post is in another space now' => [fn (Space $space, Post $post) => $post->update(['space_id' => textKeySpace(KnowiiSpaceType::Discussion)->id]), 409],
]);

test('a comment that the team deleted does not come back, and the next one is saved', function (bool $hasReply) {
    $space = textKeySpace(KnowiiSpaceType::Discussion);
    $post = Post::factory()->create(['space_id' => $space->id, 'community_id' => $space->community_id]);
    $path = textKeyPath($space, "posts/{$post->cuid}/comments");
    $comment = Comment::query()->where('cuid', textKeySend($path, ['body' => 'Hello'])->json('data.cuid'))->firstOrFail();
    if ($hasReply) {
        Comment::factory()->create(['post_id' => $post->id, 'community_id' => $space->community_id, 'author_id' => $this->c['owner']->id, 'parent_id' => $comment->id]);
    }
    app(DeletesComments::class)->delete($this->c['moderator'], $comment, ['ground' => 'policy_spam']);

    foreach (['Hello', 'Other words'] as $body) {
        textKeySend($path, ['body' => $body])->assertConflict()->assertJsonPath('message', TextKey::GONE_MESSAGE)->assertJsonPath('metadata', null);
    }
    textKeySend($path, ['body' => 'Hello'], 'key-2')->assertCreated();
})->with(['alone' => false, 'with a reply' => true]);

test('a second try of a message is no line of the log, and no second message', function () {
    $lines = entCaptureLogs();
    $path = '/api/v1/communities/'.$this->c['community']->cuid.'/conversations';
    $text = ['participant_cuids' => [$this->c['moderator']->cuid], 'body' => 'Hello'];
    $conversation = textKeySend($path, $text)->assertCreated()->json('data.cuid');
    textKeySend($path, $text)->assertCreated();
    textKeySend("{$path}/{$conversation}/messages", ['body' => 'And you?'], 'key-2')->assertCreated();
    textKeySend("{$path}/{$conversation}/messages", ['body' => 'And you?'], 'key-2')->assertCreated();

    $said = static fn (string $words): int => count(array_filter($lines->getArrayCopy(), static fn (string $line): bool => str_starts_with($line, $words)));
    expect($said('Conversation started'))->toBe(1)->and($said('Direct message sent'))->toBe(1)
        ->and(ChatMessage::query()->count())->toBe(2);
});

test('a group that the person left gives nothing back', function () {
    $path = '/api/v1/communities/'.$this->c['community']->cuid.'/conversations';
    $text = ['participant_cuids' => [$this->c['moderator']->cuid, $this->c['owner']->cuid], 'body' => 'Hello'];
    $cuid = textKeySend($path, $text)->assertCreated()->json('data.cuid');
    Conversation::query()->where('cuid', $cuid)->firstOrFail()->participants()->detach($this->c['member']->id);

    textKeySend($path, $text)->assertConflict()->assertJsonPath('message', TextKey::GONE_MESSAGE);
    textKeySend($path, [...$text, 'body' => 'Other'])->assertConflict()->assertJsonPath('message', TextKey::GONE_MESSAGE)->assertJsonPath('metadata', null);
});

test('a key ends after a day, and its line goes', function () {
    $this->travelTo(now()->startOfSecond());
    $path = textKeyPath(textKeySpace(KnowiiSpaceType::Chat), 'messages');
    textKeySend($path, ['body' => 'Hello'])->assertCreated();

    $this->travel(TextKey::HOURS * 3600 - 1)->seconds();
    textKeySend($path, ['body' => 'Hello'])->assertCreated();
    expect(ChatMessage::query()->count())->toBe(1)->and(app(PrunesExpiredData::class)->prune()['sent_texts'])->toBe(0);

    $this->travel(1)->seconds();
    expect(app(PrunesExpiredData::class)->prune(dryRun: true)['sent_texts'])->toBe(1);
    textKeySend($path, ['body' => 'Other words'])->assertCreated();
    expect(ChatMessage::query()->count())->toBe(2)->and(app(PrunesExpiredData::class)->prune()['sent_texts'])->toBe(0);

    $this->travel(TextKey::HOURS)->hours();
    expect(app(PrunesExpiredData::class)->prune()['sent_texts'])->toBe(1)->and(DB::table('sent_texts')->count())->toBe(0);
});

test('a line holds no text and no key, and goes with the account', function () {
    $message = textKeySend(textKeyPath(textKeySpace(KnowiiSpaceType::Chat), 'messages'), ['body' => 'A secret'])->json('data.cuid');

    $line = (array) DB::table('sent_texts')->sole();
    expect(array_keys($line))->toBe(['user_id', 'key', 'text', 'item_cuid', 'created_at'])
        ->and($line['key'])->toMatch('/^[0-9a-f]{64}$/')->not->toBe(hash('sha256', 'key-1'))
        ->and($line['text'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($line['item_cuid'])->toBe($message);

    DB::table('users')->where('id', $this->c['member']->id)->delete();
    expect(DB::table('sent_texts')->count())->toBe(0);
});

test('a key that is not one gets a 400 that names the header', function (string $key) {
    textKeySend(textKeyPath(textKeySpace(KnowiiSpaceType::Chat), 'messages'), ['body' => 'Hello'], $key)
        ->assertBadRequest()->assertJsonStructure(['errors' => [TextKey::HEADER]]);
    expect(ChatMessage::query()->count())->toBe(0);
})->with(['empty' => '', 'a space' => 'a b', 'too long' => str_repeat('a', TextKey::MAX_LENGTH + 1), 'not ASCII' => 'é']);

test('the key costs one query', function () {
    $space = textKeySpace(KnowiiSpaceType::Chat);
    $path = textKeyPath($space, 'messages');
    textKeySend($path, ['body' => 'The first one'], null);
    $queries = static function (?string $key) use ($path): int {
        DB::flushQueryLog();
        textKeySend($path, ['body' => 'Hello'], $key)->assertCreated();

        return count(DB::getQueryLog());
    };
    DB::enableQueryLog();
    $without = $queries(null);

    expect($queries('key-1'))->toBe($without + 1);
});

test('two tries at the same moment give one text', function (string $kind, string $text) {
    withoutTestTransaction(function () use ($kind, $text): void {
        ['community' => $community, 'member' => $member] = communityWithMembers();
        $isPost = $kind === 'post';
        $space = Space::factory()->create(['community_id' => $community->id, 'type' => $isPost ? KnowiiSpaceType::Discussion : KnowiiSpaceType::Chat]);
        $send = static function (string $body) use ($member, $space, $isPost): string {
            // A model stays on its connection
            [$who, $in] = [User::query()->findOrFail($member->id), Space::query()->findOrFail($space->id)];
            try {
                return ($isPost
                    ? app(CreatesPosts::class)->create($who, $in, ['title' => 'A post', 'body' => $body], keyOfText())
                    : app(CreatesChatMessages::class)->create($who, $in, ['body' => $body], keyOfText()))->cuid;
            } catch (ConflictException $e) {
                return $e->getMessage();
            }
        };
        $first = null;
        $second = changesAtTheSameMoment(function () use ($send, &$first): void {
            $first = $send('Hello');
        }, static fn (): string => $send($text), '/^insert into sent_texts/');

        expect($second)->toBe($text === 'Hello' ? $first : TextKey::OTHER_TEXT_MESSAGE)
            ->and(($isPost ? Post::query() : ChatMessage::query())->pluck('cuid')->all())->toBe([$first]);
    });
})->with(['post', 'chat message'])->with(['the same text' => 'Hello', 'other words' => 'Hello all']);
