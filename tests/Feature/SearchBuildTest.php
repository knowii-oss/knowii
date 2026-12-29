<?php

use App\Actions\Search\BuildSearch;
use App\Contracts\Search\BuildsSearch;
use App\Enums\KnowiiPageKind;
use App\Enums\KnowiiSearchKind;
use App\Enums\KnowiiSpaceType;
use App\Models\Comment;
use App\Models\Page;
use App\Models\Post;
use App\Models\Space;
use App\Models\User;
use App\Support\Search\SearchBuilds;
use App\Support\Search\SearchIndex;
use App\Support\Search\SearchText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
 * `search:build` for the texts (#123, ADR 0099): it writes the entries that are missing or old, takes away the ones that must not be
 * there, stops at any moment and goes on. The accounts are in MemberSearchTest. A factory writes a text without its entry, as the
 * instances of before the search did.
 */

beforeEach(function () {
    Queue::fake();
    searchBuildSetUp();
});

function searchBuildSetUp(): void
{
    $test = test();
    $test->author = User::factory()->create();
    $test->space = Space::factory()->create(['type' => KnowiiSpaceType::Discussion]);
    $test->course = Space::factory()->create(['type' => KnowiiSpaceType::Course, 'community_id' => $test->space->community_id]);
}

/**
 * Posts without an entry
 *
 * @return list<Post>
 */
function searchBuildPosts(int $count, string $title = 'Weekly kumquat'): array
{
    return array_values(Post::factory()->inSpace(test()->space)->count($count)->create(['title' => $title, 'body' => 'x', 'author_id' => test()->author->id])->all());
}

/**
 * The entries as "post 12", with the version of their words
 *
 * @return array<string, int>
 */
function searchBuildEntries(): array
{
    $entries = [];
    foreach (DB::table('search_entries')->orderBy('kind')->orderBy('comment_id')->orderBy('post_id')->orderBy('page_id')->get() as $row) {
        $kind = KnowiiSearchKind::from($row->kind);
        $entries[strtolower($kind->name).' '.$row->{$kind->column()}] = $row->version;
    }

    return $entries;
}

/**
 * Runs the callback without the transaction of the test, and puts the rows of `search_builds` back
 */
function searchBuildForReal(Closure $callback): void
{
    withoutTestTransaction(static function () use ($callback): void {
        $built = DB::table('search_builds')->get()->map(static fn (object $row): array => (array) $row)->all();
        try {
            searchBuildSetUp();
            config(['database.connections.second_change' => config('database.connections.'.config('database.default'))]);
            $callback(DB::connection('second_change'));
        } finally {
            DB::statement('RESET lock_timeout');
            DB::purge('second_change');
            DB::table('search_builds')->delete();
            DB::table('search_builds')->insert($built);
        }
    });
}

test('it writes what is missing or old, takes away what is too much, and touches nothing else (#123)', function () {
    [$missing, $old, $right, $marker] = searchBuildPosts(4);
    $lesson = Page::factory()->inSpace($this->course)->create(['title' => 'Lesson kumquat']);
    $section = Page::factory()->inSpace($this->course)->create(['title' => 'Section kumquat', 'kind' => KnowiiPageKind::Section, 'body' => '', 'body_html' => '']);
    $comment = Comment::factory()->onPage($lesson)->create();
    $gone = Comment::factory()->onPost($missing)->create();
    foreach ([$old, $right, $marker, $gone] as $item) {
        SearchIndex::put($item);
    }
    DB::table('search_entries')->where('post_id', $old->id)->update(['version' => SearchText::VERSION - 1, 'words' => DB::raw("'''wrong'':1'::tsvector")]);
    // Markers whose entry stayed
    DB::table('posts')->where('id', $marker->id)->update(['deleted_at' => now(), 'title' => '', 'body' => '', 'body_html' => '']);
    DB::table('comments')->where('id', $gone->id)->update(['deleted_at' => now(), 'body' => '', 'body_html' => '']);
    $before = (array) DB::table('search_entries')->where('post_id', $right->id)->selectRaw('*, xmin')->sole();

    expect(app(BuildsSearch::class)->build())->toMatchArray(['texts' => 4, 'removed' => 2, 'isComplete' => true])
        ->and(searchBuildEntries())->toBe([
            "post {$missing->id}" => SearchText::VERSION, "post {$old->id}" => SearchText::VERSION, "post {$right->id}" => SearchText::VERSION,
            "page {$lesson->id}" => SearchText::VERSION, "comment {$comment->id}" => SearchText::VERSION,
        ])
        ->and($section->fresh())->not->toBeNull()
        ->and((array) DB::table('search_entries')->where('post_id', $right->id)->selectRaw('*, xmin')->sole())->toBe($before)
        ->and(DB::table('search_entries')->whereRaw("words @@ 'wrong'::tsquery")->count())->toBe(0);

    // The build gives the entry that the write of a member gives
    $made = (array) DB::table('search_entries')->where('comment_id', $comment->id)->first(['community_id', 'space_id', 'kind', 'post_id', 'page_id', 'lesson_id', 'written_at', 'version', 'words']);
    DB::table('search_entries')->where('comment_id', $comment->id)->delete();
    SearchIndex::put($comment);
    expect((array) DB::table('search_entries')->where('comment_id', $comment->id)->first(array_keys($made)))->toBe($made)
        ->and($made)->toMatchArray(['page_id' => null, 'lesson_id' => $lesson->id, 'space_id' => $this->course->id]);

    // Nothing to do: no write, and no lock of a text
    DB::enableQueryLog();
    expect(app(BuildsSearch::class)->build())->toBe(['accounts' => 0, 'texts' => 0, 'removed' => 0, 'isComplete' => true]);
    expect(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => ! str_starts_with($sql, 'select') || preg_match('/ for (key )?share/', $sql) === 1))->toBe([]);
});

test('a run that stops keeps its parts from the newest text back, and the next one goes on (#123)', function () {
    $posts = searchBuildPosts(BuildSearch::PART_TEXTS * 2 + 5);
    DB::table('search_builds')->delete();

    $parts = 0;
    $stops = true;
    DB::beforeExecuting(static function (string $query) use (&$parts, &$stops): void {
        if ($stops && str_starts_with($query, 'insert into search_entries') && ++$parts === 2) {
            throw new RuntimeException('stopped');
        }
    });
    expect(fn () => app(BuildsSearch::class)->build())->toThrow(RuntimeException::class, 'stopped');
    $stops = false;

    $newest = array_slice(array_column($posts, 'id'), -BuildSearch::PART_TEXTS);
    expect(DB::table('search_entries')->orderBy('post_id')->pluck('post_id')->all())->toBe($newest)
        ->and(SearchBuilds::isComplete(SearchBuilds::MEMBERS))->toBeTrue()
        ->and(SearchBuilds::isComplete(SearchBuilds::TEXTS))->toBeFalse()
        ->and(app(BuildsSearch::class)->build())->toMatchArray(['texts' => BuildSearch::PART_TEXTS + 5, 'isComplete' => true])
        ->and(SearchBuilds::isComplete(SearchBuilds::TEXTS))->toBeTrue()
        ->and(DB::table('search_entries')->count())->toBe(count($posts));
});

test('after a change of the rules the texts are not complete until each one has its words again (#123)', function () {
    searchBuildPosts(2);
    app(BuildsSearch::class)->build();
    DB::table('search_builds')->update(['version' => SearchText::VERSION - 1]);
    DB::table('search_entries')->update(['version' => SearchText::VERSION - 1]);
    expect(SearchBuilds::isComplete(SearchBuilds::TEXTS))->toBeFalse();

    DB::enableQueryLog();
    expect(app(BuildsSearch::class)->build())->toMatchArray(['texts' => 2, 'isComplete' => true]);
    $steps = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => preg_match('/^(insert into search_entries|analyze \(skip_locked\) search_entries|insert into "search_builds")/', $sql) === 1));

    // The database counts the words before a search reads them. The first row of `search_builds` is the one of the accounts
    expect($steps)->toHaveCount(4)
        ->and($steps[1])->toStartWith('insert into search_entries')
        ->and($steps[2])->toBe('analyze (skip_locked) search_entries')
        ->and($steps[3])->toStartWith('insert into "search_builds"')
        ->and(SearchBuilds::isComplete(SearchBuilds::TEXTS))->toBeTrue();
});

test('a text that a person is changing is left out without a wait, and the next run takes it (#123)', function () {
    searchBuildForReal(function ($other) {
        [$inUse, $free] = searchBuildPosts(2);
        DB::table('search_builds')->delete();
        $other->beginTransaction();
        $other->table('posts')->where('id', $inUse->id)->update(['title' => 'Weekly sourdough']);
        DB::statement("SET lock_timeout = '300ms'");

        expect(app(BuildsSearch::class)->build())->toMatchArray(['texts' => 1, 'isComplete' => false])
            ->and(searchBuildEntries())->toBe(["post {$free->id}" => SearchText::VERSION])
            ->and(SearchBuilds::isComplete(SearchBuilds::TEXTS))->toBeFalse();
        $this->artisan('search:build')->expectsOutput('Some accounts or texts are in use now. The next run writes their words.')->assertSuccessful();

        $other->commit();
        expect(app(BuildsSearch::class)->build())->toMatchArray(['texts' => 1, 'isComplete' => true])
            ->and(DB::table('search_entries')->whereRaw("words @@ '''sourdough'''::tsquery")->count())->toBe(1);
    });
});

test('a new comment and a reaction do not wait for a part of the build, and an edit does (#123)', function () {
    searchBuildForReal(function ($other) {
        [$post] = searchBuildPosts(1);
        $other->statement("SET lock_timeout = '300ms'");
        $edit = null;
        $isAsked = false;
        // The part is at work: it holds its rows
        DB::beforeExecuting(static function (string $query) use ($other, $post, &$edit, &$isAsked): void {
            if (! $isAsked && str_starts_with($query, 'insert into search_entries')) {
                $isAsked = true;
                // What a new row that names the post takes
                $other->select('select id from posts where id = ? for key share', [$post->id]);
                try {
                    $other->update('update posts set title = ? where id = ?', ['Weekly sourdough', $post->id]);
                } catch (Throwable $e) {
                    $edit = $e->getCode();
                }
            }
        });

        app(BuildsSearch::class)->build();
        expect($isAsked)->toBeTrue()->and($edit)->toBe('55P03');
    });
});

test('a part takes the locks of its texts only, and waits for nobody (#123)', function () {
    $lesson = Page::factory()->inSpace($this->course)->create();
    SearchIndex::put($lesson);
    Comment::factory()->onPage($lesson)->create();

    DB::enableQueryLog();
    app(BuildsSearch::class)->build();
    $locks = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => preg_match('/ for (key share|share)/', $sql) === 1));

    expect(array_map(static fn (string $sql): string => (string) preg_replace('/^.* from (\w+)(?: t)? where .*? (order by \S+) (for [a-z ]+).*$/s', '$1 $2 $3', $sql), $locks))->toBe([
        'comments order by t.id for share of t skip locked',
    ]);
});

test('a part ends by its number of texts, and by the size of its texts (#123)', function () {
    $limit = (new ReflectionClassConstant(SearchIndex::class, 'PART_BYTES'))->getValue();
    $posts = array_reverse(array_column(searchBuildPosts(9), 'id'));
    $sizes = [10, 20, $limit - 30, 1, $limit + 1, $limit * 5, 5, 5, 5];
    foreach ($sizes as $number => $size) {
        DB::table('posts')->where('id', $posts[$number])->update(['body_html' => str_repeat('a', $size)]);
    }

    $parts = SearchIndex::toFill(KnowiiSearchKind::Post, PHP_INT_MAX, 3)['parts'];
    expect($parts)->toBe([
        [$posts[0], $posts[1], $posts[2]],
        [$posts[3]],
        // A text that is longer than a part is a part of its own
        [$posts[4]], [$posts[5]],
        [$posts[6], $posts[7], $posts[8]],
    ]);
    // The size counts in bytes, and one more byte ends a part
    DB::table('posts')->where('id', $posts[2])->update(['body_html' => str_repeat('a', $limit - 31).'é']);
    expect(SearchIndex::toFill(KnowiiSearchKind::Post, PHP_INT_MAX, 3)['parts'][0])->toBe([$posts[0], $posts[1]]);

    searchBuildPosts(BuildSearch::PART_TEXTS * 2);
    DB::enableQueryLog();
    expect(app(BuildsSearch::class)->build())->toMatchArray(['texts' => 9 + BuildSearch::PART_TEXTS * 2, 'isComplete' => true]);
    // Two full parts, then the ones of the nine: 0 and 1, 2 with 3, 4, 5, and the last three
    expect(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => str_starts_with($sql, 'insert into search_entries')))->toHaveCount(7);
});

test('a text that got long after its part was made is left out, and the next run takes it (#123)', function () {
    $limit = (new ReflectionClassConstant(SearchIndex::class, 'PART_BYTES'))->getValue();
    $ids = array_column(searchBuildPosts(3), 'id');
    [$part] = SearchIndex::toFill(KnowiiSearchKind::Post, PHP_INT_MAX, BuildSearch::PART_TEXTS)['parts'];
    DB::table('posts')->whereIn('id', [$ids[1], $ids[2]])->update(['body_html' => str_repeat('a', $limit - 100)]);

    expect($part)->toHaveCount(3)
        ->and(SearchIndex::fill(KnowiiSearchKind::Post, $part))->toBe(['written' => 2, 'removed' => 0, 'left' => 1])
        ->and(searchBuildEntries())->toBe(["post {$ids[0]}" => SearchText::VERSION, "post {$ids[1]}" => SearchText::VERSION])
        ->and(app(BuildsSearch::class)->build())->toMatchArray(['texts' => 1, 'isComplete' => true]);
});

test('a part of the build beside the delete of a space: both end, and no entry stays (#123)', function () {
    searchBuildForReal(function ($other) {
        [$post] = searchBuildPosts(1);
        Comment::factory()->onPost($post)->create(['author_id' => test()->author->id]);
        // The delete holds the space and did not reach the post yet: the build does not wait for it
        $other->beginTransaction();
        $other->select('select id from spaces where id = ? for update', [$post->space_id]);
        DB::statement("SET lock_timeout = '300ms'");

        expect(app(BuildsSearch::class)->build())->toMatchArray(['texts' => 2]);
        $other->delete('delete from spaces where id = ?', [$post->space_id]);
        $other->commit();

        expect(DB::table('search_entries')->count())->toBe(0);
    });
});

test('the build reads the texts in steps, and no step is left out (#123)', function () {
    $posts = array_column(searchBuildPosts(7), 'id');
    $step = (new ReflectionClassConstant(SearchIndex::class, 'STEP'))->getValue();
    // Far more texts than one step: the ones between are gone
    $first = $posts[0];
    DB::update('update posts set id = id - ? where id = ?', [$step * 3, $first]);
    $posts[0] = $first - $step * 3;

    $found = [];
    $below = PHP_INT_MAX;
    while (($next = SearchIndex::toFill(KnowiiSearchKind::Post, $below, 2)) !== null) {
        expect($next['below'])->toBeLessThan($below);
        $found = [...$found, ...array_merge(...$next['parts'])];
        $below = $next['below'];
    }

    expect($found)->toBe(array_reverse($posts));
});

test('a run reads every step before it says that each text has its words (#123)', function () {
    [$oldest] = searchBuildPosts(1);
    // One step of newer texts that have their words, and the oldest text has none
    $step = (new ReflectionClassConstant(SearchIndex::class, 'STEP'))->getValue();
    DB::insert(
        "insert into posts (cuid, community_id, space_id, author_id, title, slug, body, body_html, is_pinned, created_at, updated_at) select 'step' || number, community_id, space_id, author_id, title, 'step-' || number, body, body_html, false, created_at, updated_at from posts, generate_series(1, ?) number where id = ?",
        [$step, $oldest->id],
    );
    DB::insert(
        "insert into search_entries (community_id, space_id, kind, post_id, written_at, version, words) select community_id, space_id, 1, id, created_at, ?, '' from posts where id > ?",
        [SearchText::VERSION, $oldest->id],
    );

    expect(app(BuildsSearch::class)->build())->toMatchArray(['texts' => 1, 'isComplete' => true])
        ->and(DB::table('search_entries')->where('post_id', $oldest->id)->exists())->toBeTrue();
});

test('the migration of an instance with texts leaves the entries to the build, and it can go back (#123)', function () {
    $migration = require database_path('migrations/2027_01_09_100000_create_search_entries_table.php');
    [$post] = searchBuildPosts(1);

    $migration->down();
    expect(DB::table('search_builds')->pluck('part')->all())->toBe([SearchBuilds::MEMBERS]);
    $migration->up();
    expect(SearchBuilds::isComplete(SearchBuilds::TEXTS))->toBeFalse();
    app(BuildsSearch::class)->build();
    expect(searchBuildEntries())->toBe(["post {$post->id}" => SearchText::VERSION])->and(SearchBuilds::isComplete(SearchBuilds::TEXTS))->toBeTrue();

    $definition = DB::scalar("select pg_get_indexdef('search_entries_words_index'::regclass)");
    expect($definition)->toContain('gin (words)')->toMatch('/fastupdate\\W+(off|false)/')
        ->and(DB::scalar("select attstattarget from pg_attribute where attrelid = 'search_entries'::regclass and attname = 'words'"))->toBe(1000);
});

test('a new instance has every text from the start (#123)', function () {
    // The migrations of the tests ran on an empty database, and no build ran
    expect(SearchBuilds::isComplete(SearchBuilds::TEXTS))->toBeTrue();
});

test('the command says what it wrote (#123)', function () {
    [, $marker] = searchBuildPosts(3);
    SearchIndex::put($marker);
    DB::table('posts')->where('id', $marker->id)->update(['deleted_at' => now()]);

    $this->artisan('search:build')
        ->expectsTable(['Words written for', 'Count'], [['Accounts', 0], ['Texts', 2]])
        ->expectsOutput('Words of texts that are gone, taken away: 1')
        ->expectsOutput('Every account and every text has its words.')
        ->assertSuccessful();
});
