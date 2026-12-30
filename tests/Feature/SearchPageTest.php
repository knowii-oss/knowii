<?php

use App\Actions\Search\SearchTexts;
use App\ApiRoutes;
use App\Constants;
use App\Contracts\Search\BuildsSearch;
use App\Contracts\Search\SearchesCommunity;
use App\Enums\KnowiiSearchKind;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Exceptions\BusinessException;
use App\Models\Comment;
use App\Models\Page;
use App\Models\Post;
use App\Models\Space;
use App\Models\User;
use App\Support\Search\SearchBuilds;
use App\Support\Search\SearchLists;
use App\Support\Search\SearchTime;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;

/*
 * The search page of a community (#123, ADR 0099; design, section 6): its states, its address and its one search. Who finds what is in
 * SearchReadsWhatThePageShowsTest.
 */

beforeEach(function () {
    Queue::fake();
    Sleep::fake();
    freePreviewSetUp($this);
    $this->talk = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Discussion, 'name' => 'Talk', 'emoji' => '💬', 'position' => 9]);
});

/**
 * The page as the application asks for it
 *
 * @param  array<string, mixed>  $query
 * @param  list<string>  $only  The props of a reload
 */
function searchPageAsk(?User $reader, array $query = [], array $only = []): TestResponse
{
    return previewAsk($reader, 'GET', route('search.index', ['communitySlug' => test()->community->slug]).($query === [] ? '' : '?'.http_build_query($query)), headers: $only === [] ? [] : ['X-Inertia-Partial-Component' => 'Search/Index', 'X-Inertia-Partial-Data' => implode(',', $only)]);
}

/**
 * Posts with this word in their title, with a comment that has it too
 */
function searchPagePosts(int $count, string $word, ?Space $space = null): void
{
    foreach (range(1, $count) as $number) {
        $post = Post::factory()->inSpace($space ?? test()->talk)->create(['title' => "{$word} number {$number}", 'created_at' => now()->subMinutes($number)]);
        Comment::factory()->create(['community_id' => test()->community->id, 'post_id' => $post->id, 'body_html' => "<p>A {$word}</p>", 'created_at' => now()->subMinutes($number)]);
    }
    app(BuildsSearch::class)->build();
}

test('the page is for the members: a visitor signs in, and another person gets the page without access (#123)', function () {
    foreach ([[], ['query' => 'walnut']] as $query) {
        searchPageAsk(null, $query)->assertRedirect(route('login'));
        $refused = searchPageAsk($this->c['outsider'], $query)->assertForbidden();
        expect($refused->json('component'))->toBe('Communities/NoAccess')->and($refused->json('props.search'))->toBeNull();
    }
    foreach (['owner', 'admin', 'moderator', 'member'] as $who) {
        searchPageAsk($this->c[$who])->assertOk()->assertJsonPath('component', 'Search/Index');
    }
    previewAsk($this->c['member'], 'GET', route('search.index', ['communitySlug' => 'no-such-community']))->assertNotFound();
});

test('the search itself is for the members too, before it reads the question (#123)', function () {
    app(BuildsSearch::class)->build();
    foreach (['walnut', '%%'] as $question) {
        expect(fn () => app(SearchesCommunity::class)->search(User::query()->findOrFail($this->c['outsider']->id), $this->community, $question, null, 20))->toThrow(AuthorizationException::class);
    }
});

test('without a question the page makes no search, and counts none (#123)', function (array $query) {
    app(BuildsSearch::class)->build();
    $searched = false;
    DB::listen(static function (QueryExecuted $one) use (&$searched): void {
        $searched = $searched || str_contains($one->sql, 'search_entries');
    });
    // One more than the budget of a minute
    foreach (range(1, Constants::SEARCHES_PER_MINUTE + 1) as $_) {
        $page = searchPageAsk($this->c['member'], $query, ['search'])->assertOk();
    }
    expect($page->json('props.search'))->toBe(['query' => '', 'kind' => null, 'shown' => 20, 'wasCut' => false, 'results' => null, 'refusal' => null, 'askIn' => null, 'isComplete' => true])
        ->and($searched)->toBeFalse();
})->with(['nothing' => [[]], 'spaces' => [['query' => '  ']], 'a list' => [['query' => ['note']]]]);

test('a question gives the first three results of each kind, with their numbers (#123)', function () {
    searchPagePosts(5, 'walnut');
    Page::factory()->inSpace(Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Course]))->create(['title' => 'The walnut lesson']);
    User::query()->findOrFail($this->c['moderator']->id)->update(['name' => 'Walnut Grower']);
    app(BuildsSearch::class)->build();

    $search = searchPageAsk($this->c['member'], ['query' => ' walnut '])->assertOk()->json('props.search');

    expect($search)->toMatchArray(['query' => 'walnut', 'kind' => null, 'wasCut' => false, 'refusal' => null, 'askIn' => null])
        ->and(array_keys($search['results']))->toBe(['posts', 'comments', 'pages', 'members'])
        ->and(array_column($search['results'], 'total'))->toBe([5, 5, 1, 1])
        ->and(array_map(static fn (array $kind): int => count($kind['items']), array_values($search['results'])))->toBe([3, 3, 1, 1])
        ->and(array_unique(array_column($search['results'], 'isCapped')))->toBe([false])
        ->and(array_column($search['results']['posts']['items'], 'title'))->toBe(['walnut number 1', 'walnut number 2', 'walnut number 3'])
        ->and($search['results']['members']['items'][0])->toMatchArray(['username' => $this->c['moderator']->username, 'role' => 'moderator']);
});

test('the address holds the kind and how many results show, so a step back gives the same ones (#123)', function () {
    searchPagePosts(45, 'walnut');
    $of = fn (array $query): array => searchPageAsk($this->c['member'], ['query' => 'walnut', ...$query])->assertOk()->json('props.search');

    $first = $of(['kind' => 'posts']);
    expect($first['kind'])->toBe('posts')->and($first['shown'])->toBe(20)->and($first['results']['posts']['items'])->toHaveCount(20)
        // The other kinds give their number for their tab, and nothing else
        ->and($first['results']['comments'])->toBe(['items' => [], 'total' => 45, 'isCapped' => false]);
    $more = $of(['kind' => 'posts', 'shown' => 40]);
    // The page after "Load more" of the API, in the same order
    $next = searchAsk($this->c['member'], KnowiiSearchKind::Post, 'walnut', ['offset' => 20, 'limit' => 20])->json('data');
    expect(array_column($more['results']['posts']['items'], 'cuid'))->toBe([...array_column($first['results']['posts']['items'], 'cuid'), ...array_column($next, 'cuid')])
        ->and($more['results']['posts']['items'][25])->toEqual($next[5]);

    foreach ([[['kind' => 'nothing'], null, 20], [['kind' => ['posts']], null, 20], [['kind' => 'posts', 'shown' => '-4'], 'posts', 20], [['kind' => 'posts', 'shown' => 'many'], 'posts', 20], [['kind' => 'posts', 'shown' => ['40']], 'posts', 20], [['kind' => 'posts', 'shown' => '99999999999999999999'], 'posts', 500]] as [$query, $kind, $shown]) {
        expect($of($query))->toMatchArray(['kind' => $kind, 'shown' => $shown]);
    }
});

test('the members of the page are the ones of the member list, for each reader (#123)', function () {
    foreach (range(1, 4) as $number) {
        $this->community->users()->attach(User::factory()->withUserProfile()->create(['name' => "Walnut {$number}", 'show_in_member_list' => $number > 1]), ['role' => 'member']);
    }
    User::factory()->withUserProfile()->create(['name' => 'Walnut of another place']);
    app(BuildsSearch::class)->build();

    foreach (['owner' => 4, 'member' => 3] as $who => $count) {
        $list = previewAsk($this->c[$who], 'GET', ApiRoutes::path(ApiRoutes::COMMUNITY_MEMBERS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]).'?query=walnut')->assertOk()->json('data');
        $members = searchPageAsk($this->c[$who], ['query' => 'walnut', 'kind' => 'members'])->json('props.search.results.members');
        expect($members)->toBe(['items' => $list, 'total' => $count, 'isCapped' => false])->and($list)->toHaveCount($count);
    }
});

test('a number stops at 500, and says that there are more (#123)', function () {
    $rows = array_map(static fn (int $number): array => ['cuid' => 'cwalnutmember'.$number, 'name' => 'Walnut', 'username' => 'walnut'.$number, 'email' => "walnut{$number}@example.com", 'password' => 'x', 'name_words' => "'walnut':1", 'created_at' => now(), 'updated_at' => now()], range(1, SearchLists::MOST + 1));
    DB::table('users')->insert($rows);
    DB::statement("insert into community_members (cuid, community_id, user_id, role, created_at, updated_at) select 'cwalnut' || id, ?, id, 'member', now(), now() from users where username like 'walnut%'", [$this->community->id]);
    app(BuildsSearch::class)->build();

    $members = searchPageAsk($this->c['member'], ['query' => 'walnut'])->assertOk()->json('props.search.results.members');
    expect([$members['total'], $members['isCapped'], count($members['items'])])->toBe([500, true, 3]);
    DB::table('community_members')->whereIn('user_id', User::query()->where('username', 'walnut1')->select('id'))->delete();
    expect(searchPageAsk($this->c['member'], ['query' => 'walnut'])->json('props.search.results.members'))->toMatchArray(['total' => 500, 'isCapped' => false]);
});

test('a question that finds nothing offers the first discussion where the person can write (#123)', function () {
    $of = fn (string $who, array $query = []): array => searchPageAsk($this->c[$who], ['query' => 'neverwritten', ...$query])->assertOk()->json('props.search');
    expect($of('member'))->toMatchArray(['askIn' => ['name' => 'Talk', 'slug' => $this->talk->slug]])
        ->and(array_column($of('member')['results'], 'total'))->toBe([0, 0, 0, 0]);

    // Before it, a space where only the team writes, and one that the member does not read
    Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Discussion, 'name' => 'News', 'position' => 7, 'posting_policy' => KnowiiSpacePostingPolicy::Moderators]);
    Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Discussion, 'name' => 'Closed', 'position' => 8, 'visibility' => 'groups', 'show_locked' => true]);
    expect($of('member')['askIn']['name'])->toBe('Talk')->and($of('admin')['askIn']['name'])->toBe('News');

    // With a result of another kind there is nothing to ask
    searchPagePosts(1, 'walnut');
    expect(searchPageAsk($this->c['member'], ['query' => 'walnut', 'kind' => 'pages'])->json('props.search.askIn'))->toBeNull();

    $this->talk->delete();
    expect($of('member')['askIn'])->toBeNull();
});

test('a question without a word, and a search that takes too long, are states of the page (#123)', function () {
    $refused = searchPageAsk($this->c['member'], ['query' => '%%'])->assertStatus(422);
    expect($refused->json('component'))->toBe('Search/Index')
        ->and($refused->json('props.search'))->toMatchArray(['query' => '%%', 'results' => null, 'refusal' => ['reason' => 'not-read', 'message' => SearchTexts::NO_WORD]])
        // The page stays whole
        ->and($refused->json('props.community.name'))->toBe($this->community->name)->and($refused->json('props.spaceGroups'))->not->toBe([]);

    app()->instance(SearchesCommunity::class, Mockery::mock(SearchesCommunity::class)->shouldReceive('search')->andThrow(new BusinessException(SearchTime::TOO_SLOW))->getMock());
    expect(searchPageAsk($this->c['member'], ['query' => 'walnut'])->assertStatus(422)->json('props.search'))->toMatchArray(['query' => 'walnut', 'refusal' => ['reason' => 'not-read', 'message' => SearchTime::TOO_SLOW]]);
});

test('the page and the API have one budget, and a page over it keeps the question (#123)', function () {
    app(BuildsSearch::class)->build();
    foreach (range(1, Constants::SEARCHES_PER_MINUTE - 2) as $_) {
        searchAsk($this->c['member'], KnowiiSearchKind::Post, 'walnut')->assertOk();
    }
    // A page with its four kinds is one search
    searchPageAsk($this->c['member'], ['query' => 'walnut'])->assertOk();
    searchPageAsk($this->c['member'], ['query' => 'walnut', 'kind' => 'posts'])->assertOk();

    $refused = searchPageAsk($this->c['member'], ['query' => 'walnut', 'kind' => 'posts'])->assertStatus(429);
    expect($refused->json('props.search'))->toMatchArray(['query' => 'walnut', 'kind' => 'posts', 'results' => null, 'refusal' => ['reason' => 'too-many', 'message' => null]])
        ->and((int) $refused->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60)
        ->and($refused->headers->get('X-Inertia'))->toBe('true');
    searchAsk($this->c['member'], KnowiiSearchKind::Post, 'walnut')->assertTooManyRequests();
    // The page itself, a reload for another prop, and the other members have no limit of this one
    searchPageAsk($this->c['member'])->assertOk();
    expect(searchPageAsk($this->c['member'], ['query' => 'walnut'], ['community'])->assertOk()->json('props'))->toHaveKey('community')->not->toHaveKey('search');
    searchPageAsk($this->c['admin'], ['query' => 'walnut'])->assertOk();
});

test('the page waits once, for the four kinds together (#123)', function () {
    searchPagePosts(1, 'walnut');
    $waits = 0;
    Sleep::whenFakingSleep(static function () use (&$waits): void {
        $waits++;
    });
    searchPageAsk($this->c['member'], ['query' => 'walnut'])->assertOk();
    expect($waits)->toBe(1);
});

test('the number of queries does not grow with the results (#123)', function () {
    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries++;
    });
    $count = function (string $word) use (&$queries): int {
        $queries = 0;
        expect(searchPageAsk($this->c['member'], ['query' => $word, 'kind' => 'posts'])->json('props.search.results.posts.items'))->not->toBe([]);

        return $queries;
    };
    searchPagePosts(1, 'walnut');
    searchPagePosts(12, 'hazelnut');
    // The first search also reads how large the lists are
    $count('walnut');
    expect($count('hazelnut'))->toBe($count('walnut'));
});

test('a long question counts with its first words, and shows as it was written (#123)', function () {
    searchPagePosts(1, 'walnut');
    $question = 'walnut '.str_repeat('number ', 30).'end';
    expect(searchPageAsk($this->c['member'], ['query' => $question])->assertOk()->json('props.search'))->toMatchArray(['query' => $question, 'wasCut' => true, 'refusal' => null]);
    // Broken bytes are no error
    searchPageAsk($this->c['member'], ['query' => "walnut \xC3\x28"])->assertOk();
});

test('the page says when the instance still reads its older texts (#123)', function () {
    app(BuildsSearch::class)->build();
    expect(searchPageAsk($this->c['member'], ['query' => 'walnut'])->json('props.search.isComplete'))->toBeTrue();
    DB::table('search_builds')->where('part', SearchBuilds::TEXTS)->delete();
    expect(searchPageAsk($this->c['member'], ['query' => 'walnut'])->json('props.search.isComplete'))->toBeFalse();
});

test('the question goes to no other place: not to the statistics, and not into the head of the page (#123)', function () {
    config(['services.plausible.domain' => 'community.example.com', 'services.plausible.proxy_url' => 'https://stats.example.com']);
    app(BuildsSearch::class)->build();
    newBrowser();
    $this->actingAs(User::query()->findOrFail($this->c['member']->id));
    $address = route('search.index', ['communitySlug' => $this->community->slug]);
    $page = $this->withoutVite()->get($address.'?query=kumquat&kind=posts')->assertOk()->assertInertia(fn ($page) => $page->where('statistics.url', $address));

    $html = (string) $page->getContent();
    $head = substr($html, 0, (int) strpos($html, '</head>'));
    expect($head)->toContain('<title')->not->toContain('kumquat');
});
