<?php

use App\Actions\Search\SearchTexts;
use App\ApiRoutes;
use App\Constants;
use App\Contracts\Comments\CreatesComments;
use App\Contracts\Comments\DeletesComments;
use App\Contracts\Comments\UpdatesComments;
use App\Contracts\Posts\CreatesPosts;
use App\Contracts\Posts\DeletesPosts;
use App\Contracts\Posts\UpdatesPosts;
use App\Contracts\Search\BuildsSearch;
use App\Contracts\Search\SearchesTexts;
use App\Enums\KnowiiPageKind;
use App\Enums\KnowiiSearchKind;
use App\Enums\KnowiiSpaceType;
use App\Models\Comment;
use App\Models\CommunityResource;
use App\Models\Event as EventModel;
use App\Models\Page;
use App\Models\Post;
use App\Models\Space;
use App\Models\User;
use App\Support\Search\SearchBuilds;
use App\Support\Search\SearchTime;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;

/*
 * The routes of the search (#123, ADR 0099; design, section 7): the abilities, the refusals, the limits and the fields. Who finds what is in
 * SearchReadsWhatThePageShowsTest, the order in SearchListsTest.
 */

beforeEach(function () {
    Queue::fake();
    Sleep::fake();
    freePreviewSetUp($this);
    $this->talk = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Discussion, 'name' => 'Talk', 'emoji' => '💬']);
});

function searchApiPost(string $title, string $body, ?User $author = null, ?Space $space = null): Post
{
    return app(CreatesPosts::class)->create(User::query()->findOrFail(($author ?? test()->c['member'])->id), $space ?? test()->talk, ['title' => $title, 'body' => $body]);
}

test('a token needs each ability of the kind, one by one (#123)', function () {
    $all = ['posts:read', 'pages:read', 'events:read', 'resources:read'];
    $member = User::query()->findOrFail($this->c['member']->id);
    $ask = function (KnowiiSearchKind $kind, array $abilities) use ($member): int {
        newBrowser();
        Sanctum::actingAs($member, $abilities);
        $route = ['Post' => ApiRoutes::COMMUNITY_SEARCH_POSTS, 'Page' => ApiRoutes::COMMUNITY_SEARCH_PAGES, 'Comment' => ApiRoutes::COMMUNITY_SEARCH_COMMENTS][$kind->name];

        return $this->getJson(ApiRoutes::path($route, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]).'?query=note')->status();
    };

    $needs = ['Post' => ['posts:read'], 'Page' => ['pages:read'], 'Comment' => $all];
    foreach (KnowiiSearchKind::cases() as $kind) {
        expect($ask($kind, $needs[$kind->name]))->toBe(200);
        foreach ($needs[$kind->name] as $missing) {
            // Every other ability, and not this one
            expect($ask($kind, [...array_diff($all, [$missing]), 'communities:read', 'posts:write', 'pages:write', 'chat:read']))->toBe(403, "{$kind->name} without {$missing}");
        }
        expect($ask($kind, []))->toBe(403);
    }
});

test('a question without a word is refused with words for the person, and a value that is not a text is one (#123)', function (array $parameters) {
    foreach (KnowiiSearchKind::cases() as $kind) {
        searchAsk($this->c['member'], $kind, '', $parameters)->assertStatus(422)
            ->assertJsonPath('category', 'business')->assertJsonPath('message', SearchTexts::NO_WORD)->assertJsonPath('errors.query.0', SearchTexts::NO_WORD);
    }
})->with(['nothing' => [[]], 'spaces' => [['query' => '  ']], 'signs' => [['query' => '"" ... %']], 'a list' => [['query' => ['note']]]]);

test('an unknown community is not found (#123)', function () {
    previewAsk($this->c['member'], 'GET', ApiRoutes::path(ApiRoutes::COMMUNITY_SEARCH_POSTS, [ApiRoutes::PARAM_COMMUNITY => 'tz4a98xxat96iws9zmbrgj3a']).'?query=note')->assertNotFound();
});

test('one budget for each account and all the kinds together (#123)', function () {
    foreach (range(1, Constants::SEARCHES_PER_MINUTE) as $number) {
        searchAsk($this->c['member'], KnowiiSearchKind::from($number % 3 + 1), 'note')->assertOk();
    }
    foreach (KnowiiSearchKind::cases() as $kind) {
        searchAsk($this->c['member'], $kind, 'note')->assertTooManyRequests()->assertHeader('Retry-After');
    }
    searchAsk($this->c['admin'], KnowiiSearchKind::Post, 'note')->assertOk();
    $this->travel(61)->seconds();
    searchAsk($this->c['member'], KnowiiSearchKind::Post, 'note')->assertOk();
});

test('the pages: 20 results, 50 at most, and nothing after the last one (#123)', function () {
    Post::factory()->count(60)->inSpace($this->talk)->create(['title' => 'A kumquat', 'author_id' => $this->c['owner']->id]);
    app(BuildsSearch::class)->build();
    $ask = fn (array $more) => searchAsk($this->c['member'], KnowiiSearchKind::Post, 'kumquat', $more)->assertOk();

    expect($ask([])->json('data'))->toHaveCount(20)
        ->and($ask(['limit' => 100])->json('data'))->toHaveCount(50)
        ->and($ask(['limit' => 100])->json('metadata'))->toMatchArray(['isCapped' => false])
        ->and($ask(['limit' => 50, 'offset' => 50])->json('metadata.pagination'))->toBe(['limit' => 50, 'offset' => 50, 'previousOffset' => 0, 'nextOffset' => null, 'currentPage' => 2, 'pageCount' => 2, 'totalCount' => 60])
        ->and($ask(['offset' => 60])->json('data'))->toBe([])
        ->and($ask(['offset' => 100_000])->json('metadata.pagination.offset'))->toBe(500);
    $seen = array_merge(...array_map(fn (int $offset): array => array_column($ask(['offset' => $offset])->json('data'), 'cuid'), [0, 20, 40]));
    expect(array_unique($seen))->toHaveCount(60);
});

test('"Load more" asks for the access again (#123)', function () {
    $course = $this->course;
    foreach (range(1, 30) as $number) {
        Page::factory()->inSpace($course)->create(['title' => 'A kumquat', 'author_id' => $this->c['owner']->id, 'free_preview' => $number <= 3]);
    }
    app(BuildsSearch::class)->build();
    $first = searchAsk($this->insider, KnowiiSearchKind::Page, 'kumquat')->assertOk();
    expect($first->json('metadata.pagination'))->toMatchArray(['totalCount' => 30, 'nextOffset' => 20]);

    $this->staff->members()->detach($this->insider);

    $next = searchAsk($this->insider, KnowiiSearchKind::Page, 'kumquat', ['offset' => 20])->assertOk();
    expect($next->json('data'))->toBe([])->and($next->json('metadata.pagination.totalCount'))->toBe(3)
        ->and(searchAsk($this->insider, KnowiiSearchKind::Page, 'kumquat')->json('data'))->toHaveCount(3);

    DB::table('community_members')->where('user_id', $this->insider->id)->delete();
    searchAsk($this->insider, KnowiiSearchKind::Page, 'kumquat', ['offset' => 20])->assertForbidden();
});

test('a post in the results: its fields, and never its text in full (#123)', function () {
    $post = searchApiPost('A weekly review', 'One **note** and more. '.str_repeat('Lorem ipsum ', 60).'the last words');

    $answer = searchAsk($this->c['admin'], KnowiiSearchKind::Post, 'note')->assertOk();

    expect(array_keys($answer->json('data.0')))->toBe(['cuid', 'type', 'slug', 'title', 'title_parts', 'extract', 'author', 'created_at', 'space', 'item'])
        ->and($answer->json('data.0'))->toMatchArray([
            'cuid' => $post->cuid, 'type' => 'post', 'slug' => $post->slug, 'title' => 'A weekly review', 'title_parts' => [['text' => 'A weekly review', 'match' => false]], 'item' => null,
            'space' => ['cuid' => $this->talk->cuid, 'name' => 'Talk', 'slug' => $this->talk->slug, 'emoji' => '💬', 'type' => 'discussion', 'locked' => false],
        ])
        ->and($answer->json('data.0.author'))->toMatchArray(['username' => $this->c['member']->username, 'can_open' => true])
        ->and(searchWords($answer->json('data.0.extract')))->toStartWith('One [note] and more. Lorem')->toEndWith('…')
        ->and($answer->getContent())->not->toContain('last words')->not->toContain('**')->not->toContain('<strong>');
});

test('a free lesson of a closed space says of the space what its own page says (#123)', function () {
    app(BuildsSearch::class)->build();
    $lessons = searchAsk($this->c['member'], KnowiiSearchKind::Page, 'text')->assertOk();
    // "What a text is for" of the course, shown locked, and "How we edit a text" of the hidden pages space
    expect(array_column($lessons->json('data'), 'title'))->toEqualCanonicalizing(['What a text is for', 'How we edit a text'])
        ->and($lessons->getContent())->not->toContain(PREVIEW_SECRET)->not->toContain('description');
    foreach ($lessons->json('data') as $result) {
        $page = $result['type'] === 'lesson' ? $this->lesson : $this->page;
        expect($result['cuid'])->toBe($page->cuid)
            ->and($result['space'])->toBe(previewAsk($this->c['member'], 'GET', previewPath($page))->json('data.space'));
    }
    // The hidden space has no cuid here, and the reader of the space gets it
    expect(collect($lessons->json('data'))->firstWhere('type', 'page')['space'])->toBe(['name' => 'Editors desk', 'slug' => $this->desk->slug, 'type' => 'pages', 'locked' => false])
        ->and(collect(searchAsk($this->insider, KnowiiSearchKind::Page, 'text')->json('data'))->firstWhere('type', 'page')['space']['cuid'])->toBe($this->desk->cuid);
    // The secret word is nowhere
    expect(searchAsk($this->c['member'], KnowiiSearchKind::Page, PREVIEW_SECRET)->json('data'))->toBe([])
        ->and(searchAsk($this->insider, KnowiiSearchKind::Page, PREVIEW_SECRET)->json('data'))->not->toBe([]);
});

test('a comment in the results names what it is about (#123)', function () {
    $in = fn (KnowiiSpaceType $type): Space => Space::factory()->inGroup($this->group)->create(['type' => $type, 'comments_enabled' => true]);
    $owner = User::query()->findOrFail($this->c['owner']->id);
    $post = searchApiPost('My post', 'text');
    $lesson = Page::factory()->inSpace($in(KnowiiSpaceType::Course))->create(['title' => 'My lesson']);
    $page = Page::factory()->inSpace($in(KnowiiSpaceType::Pages))->create(['title' => 'My page', 'kind' => KnowiiPageKind::Page]);
    $event = EventModel::factory()->inSpace($in(KnowiiSpaceType::Events))->create(['title' => 'My event', 'host_id' => $owner->id]);
    $resource = CommunityResource::factory()->create(['community_id' => $this->community->id, 'space_id' => $in(KnowiiSpaceType::Resources)->id, 'name' => 'My resource']);
    foreach ([[$post, 'post_id'], [$lesson, 'page_id'], [$page, 'page_id'], [$event, 'event_id'], [$resource, 'community_resource_id']] as [$item, $column]) {
        Comment::factory()->create(['community_id' => $this->community->id, 'post_id' => null, $column => $item->id, 'author_id' => $owner->id, 'body_html' => '<p>A kumquat</p>']);
    }
    app(BuildsSearch::class)->build();

    $answer = searchAsk($this->c['member'], KnowiiSearchKind::Comment, 'kumquat')->assertOk();

    expect(collect($answer->json('data'))->pluck('item.title', 'item.type')->all())->toEqualCanonicalizing(['post' => 'My post', 'lesson' => 'My lesson', 'page' => 'My page', 'event' => 'My event', 'resource' => 'My resource']);
    foreach ($answer->json('data') as $result) {
        expect($result)->toMatchArray(['type' => 'comment', 'slug' => null, 'title' => null, 'title_parts' => null, 'extract' => [['text' => 'A ', 'match' => false], ['text' => 'kumquat', 'match' => true]]])
            ->and(array_keys($result['item']))->toBe(['type', 'cuid', 'slug', 'title', 'is_deleted'])
            ->and($result['item']['is_deleted'])->toBeFalse();
    }
});

test('an edit and a delete count at the next question; an answer below a deleted post stays, without the title of the post (#123)', function () {
    $post = searchApiPost('A walnut', 'first text');
    $comment = app(CreatesComments::class)->create(User::query()->findOrFail($this->c['admin']->id), $post, ['body' => 'a kumquat']);
    $find = fn (KnowiiSearchKind $kind, string $question): array => searchAsk($this->c['owner'], $kind, $question)->assertOk()->json('data');
    expect($find(KnowiiSearchKind::Post, 'walnut'))->toHaveCount(1);

    app(UpdatesPosts::class)->update(User::query()->findOrFail($this->c['member']->id), $post->fresh(), ['title' => 'A hazelnut', 'body' => 'second text']);
    expect($find(KnowiiSearchKind::Post, 'walnut'))->toBe([])->and($find(KnowiiSearchKind::Post, 'first'))->toBe([])->and($find(KnowiiSearchKind::Post, 'hazelnut second'))->toHaveCount(1);

    app(DeletesPosts::class)->delete(User::query()->findOrFail($this->c['member']->id), $post->fresh());
    expect($post->fresh()->isDeleted())->toBeTrue()
        ->and($find(KnowiiSearchKind::Post, 'hazelnut'))->toBe([])
        ->and($find(KnowiiSearchKind::Comment, 'kumquat')[0]['item'])->toBe(['type' => 'post', 'cuid' => $post->cuid, 'slug' => $post->fresh()->slug, 'title' => '', 'is_deleted' => true]);

    app(UpdatesComments::class)->update(User::query()->findOrFail($this->c['admin']->id), $comment->fresh(), ['body' => 'a lemon']);
    expect($find(KnowiiSearchKind::Comment, 'kumquat'))->toBe([])->and($find(KnowiiSearchKind::Comment, 'lemon'))->toHaveCount(1);
    app(DeletesComments::class)->delete(User::query()->findOrFail($this->c['admin']->id), $comment->fresh());
    expect($find(KnowiiSearchKind::Comment, 'lemon'))->toBe([]);
});

test('an item that goes between the search and its read is left out (#123)', function () {
    $post = searchApiPost('A walnut', 'text');
    $kept = searchApiPost('A walnut that stays', 'text');
    $comment = app(CreatesComments::class)->create(User::query()->findOrFail($this->c['admin']->id), $kept, ['body' => 'a walnut']);
    // The marker, and the entry of a moment before
    DB::table('posts')->where('id', $post->id)->update(['deleted_at' => now(), 'title' => 'A walnut']);
    DB::table('comments')->where('id', $comment->id)->update(['deleted_at' => now()]);

    expect(array_column(searchAsk($this->c['owner'], KnowiiSearchKind::Post, 'walnut')->assertOk()->json('data'), 'cuid'))->toBe([$kept->cuid])
        ->and(searchAsk($this->c['owner'], KnowiiSearchKind::Comment, 'walnut')->assertOk()->json('data'))->toBe([]);
});

test('an author without an account has no name, and the texts of a deleted account that stay are found (#123)', function () {
    $post = searchApiPost('A walnut', 'text');
    DB::table('posts')->where('id', $post->id)->update(['author_id' => null]);

    expect(searchAsk($this->c['owner'], KnowiiSearchKind::Post, 'walnut')->json('data.0.author'))->toBeNull();
});

test('the number of queries does not grow with the results, the spaces and the lessons (#123)', function () {
    $add = function (int $count): void {
        foreach (range(1, $count) as $_) {
            $space = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Course, 'comments_enabled' => true]);
            $closed = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Course, 'visibility' => 'groups']);
            $lesson = Page::factory()->inSpace($space)->create(['title' => 'A kumquat', 'author_id' => User::factory()->withUserProfile()->create()->id]);
            Page::factory()->inSpace($closed)->create(['title' => 'A kumquat', 'free_preview' => true, 'author_id' => User::factory()->withUserProfile()->create()->id]);
            lessonQuiz(Page::factory()->inSpace($space)->create());
            $post = Post::factory()->inSpace(Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Discussion]))->create(['title' => 'A kumquat', 'author_id' => User::factory()->withUserProfile()->create()->id]);
            Comment::factory()->create(['community_id' => $this->community->id, 'post_id' => null, 'page_id' => $lesson->id, 'author_id' => User::factory()->withUserProfile()->create()->id, 'body_html' => '<p>kumquat</p>']);
            Comment::factory()->create(['community_id' => $this->community->id, 'post_id' => $post->id, 'author_id' => User::factory()->withUserProfile()->create()->id, 'body_html' => '<p>kumquat</p>']);
        }
        app(BuildsSearch::class)->build();
    };
    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries++;
    });
    $count = function () use (&$queries): array {
        $numbers = [];
        foreach (KnowiiSearchKind::cases() as $kind) {
            $queries = 0;
            $found = searchAsk($this->c['member'], $kind, 'kumquat')->assertOk()->json('metadata.pagination.totalCount');
            $numbers[$kind->name] = $queries;
            expect($found)->toBeGreaterThan(0);
        }

        return $numbers;
    };

    $add(1);
    $one = $count();
    $add(5);
    expect($count())->toBe($one);
});

test('the search also stops while it makes the extracts (#123)', function () {
    searchApiPost('A walnut', 'text');
    // The items come, and no time is left for their extracts
    DB::listen(static function (QueryExecuted $query): void {
        if (str_contains($query->sql, 'from "posts" where "deleted_at" is null')) {
            usleep(2_050_000);
        }
    });

    searchAsk($this->c['member'], KnowiiSearchKind::Post, 'walnut')->assertStatus(422)->assertJsonPath('message', SearchTime::TOO_SLOW);
});

test('when little time is left, a result has a simple extract and the search no refusal (#123)', function () {
    $body = str_repeat('Lorem ipsum ', 60).'the walnut tree';
    searchApiPost('A walnut', $body);
    $extract = fn (): string => searchWords(searchAsk($this->c['member'], KnowiiSearchKind::Post, 'walnut')->assertOk()->json('data.0.extract'));
    expect($extract())->toEndWith('the [walnut] tree');

    DB::listen(static function (QueryExecuted $query): void {
        if (str_contains($query->sql, 'from "posts" where "deleted_at" is null')) {
            usleep(1_550_000);
        }
    });
    expect($extract())->toBe(rtrim(str_repeat('Lorem ipsum ', 20)).'…');
});

test('an answer says when the instance still reads its older texts (#123)', function () {
    app(BuildsSearch::class)->build();
    foreach (KnowiiSearchKind::cases() as $kind) {
        expect(searchAsk($this->c['member'], $kind, 'walnut')->json('metadata.isComplete'))->toBeTrue();
    }
    DB::table('search_builds')->where('part', SearchBuilds::TEXTS)->delete();
    foreach (KnowiiSearchKind::cases() as $kind) {
        expect(searchAsk($this->c['member'], $kind, 'walnut')->json('metadata.isComplete'))->toBeFalse();
    }
});

test('the number of the lessons of a community is no limit of a query (#123)', function () {
    $space = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Course, 'comments_enabled' => true]);
    foreach (range(1, 40) as $_) {
        lessonQuizAnswered(tap(Page::factory()->inSpace($space)->create(), lessonQuiz(...)), User::query()->findOrFail($this->c['member']->id));
    }
    // PostgreSQL takes 65,535 values in one query
    $most = 0;
    DB::listen(static function (QueryExecuted $query) use (&$most): void {
        $most = max($most, count($query->bindings));
    });

    searchAsk($this->c['member'], KnowiiSearchKind::Comment, 'walnut')->assertOk();
    expect($most)->toBeGreaterThan(0)->toBeLessThan(40);
});

test('several kinds of one question are one search (#123)', function () {
    searchApiPost('A walnut', 'text');
    $pages = app(SearchesTexts::class)->search(User::query()->findOrFail($this->c['member']->id), $this->community, 'walnut', KnowiiSearchKind::cases(), 3);

    expect(array_map(static fn ($page): int => $page->total, $pages))->toBe([1 => 1, 2 => 0, 3 => 0]);
});
