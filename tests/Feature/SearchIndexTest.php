<?php

use App\Contracts\Comments\CreatesComments;
use App\Contracts\Comments\DeletesComments;
use App\Contracts\Comments\HoldsComments;
use App\Contracts\Comments\UpdatesComments;
use App\Contracts\Communities\ExportsCommunities;
use App\Contracts\Content\RendersContentAgain;
use App\Contracts\Files\ChangesFileAddresses;
use App\Contracts\Pages\CreatesPages;
use App\Contracts\Pages\DeletesPages;
use App\Contracts\Pages\UpdatesPages;
use App\Contracts\Posts\CreatesPosts;
use App\Contracts\Posts\DeletesPosts;
use App\Contracts\Posts\UpdatesPosts;
use App\Contracts\Search\BuildsSearch;
use App\Contracts\Spaces\DeletesSpaces;
use App\Contracts\Users\DeletesMemberContent;
use App\Enums\KnowiiSearchKind;
use App\Enums\KnowiiSpaceType;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event as EventModel;
use App\Models\Page;
use App\Models\Post;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\Search\SearchIndex;
use App\Support\Search\SearchText;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Jetstream\Contracts\DeletesUsers;

/*
 * The index of the search (#123, ADR 0099): each write of a post, a lesson, a page or a comment writes its words in the same
 * transaction, and a deleted text leaves nothing. The rules of the words are in SearchTextTest, the build in SearchBuildTest, and the
 * list of the writers in tests/Unit/SearchIndexWritersTest.
 */

beforeEach(function () {
    Queue::fake();
    searchIndexSetUp();
});

/**
 * A community with a discussion, a course and a page space
 */
function searchIndexSetUp(): void
{
    $test = test();
    $test->c = communityWithMembers();
    $group = SpaceGroup::factory()->create(['community_id' => $test->c['community']->id]);
    $spaces = [];
    foreach (['discussion' => KnowiiSpaceType::Discussion, 'course' => KnowiiSpaceType::Course, 'pages' => KnowiiSpaceType::Pages, 'events' => KnowiiSpaceType::Events, 'resources' => KnowiiSpaceType::Resources] as $name => $type) {
        $spaces[$name] = Space::factory()->inGroup($group)->create(['type' => $type, 'name' => ucfirst($name), 'comments_enabled' => true]);
    }
    $test->spaces = $spaces;
}

/**
 * The texts that hold every word of a question, as "post 12", in the order of the kinds. It asks as the search does: the words of one
 * community and of one kind, in the entries only
 *
 * @param  'wide'|'title'  $list
 * @return list<string>
 */
function searchIndexFinds(string $question, string $list = 'wide', ?Community $in = null): array
{
    $community = ($in ?? test()->c['community'])->id;
    $asked = SearchText::question($question);
    $found = [];
    foreach (KnowiiSearchKind::cases() as $kind) {
        $rows = DB::select("select {$kind->column()} as id from search_entries where words @@ ?::tsquery order by 1", ["'={$community}.{$kind->value}'&({$asked['wide']})&({$asked[$list]})"]);
        foreach ($rows as $row) {
            $found[] = strtolower($kind->name).' '.$row->id;
        }
    }

    return $found;
}

function searchIndexName(Post|Page|Comment $item): string
{
    return strtolower(KnowiiSearchKind::of($item)->name).' '.$item->id;
}

/**
 * The entry of an item, or null
 *
 * @return array<string, mixed>|null
 */
function searchIndexEntry(Post|Page|Comment $item): ?array
{
    $kind = KnowiiSearchKind::of($item);
    $row = DB::table('search_entries')->where('kind', $kind->value)->where($kind->column(), $item->id)->selectRaw('*, xmin')->first();

    return $row === null ? null : (array) $row;
}

/**
 * The entries whose item is gone, or that name another community, space or lesson than their item does now
 *
 * @return list<int>
 */
function searchIndexStray(): array
{
    return array_column(DB::select(<<<'SQL'
        select s.id from search_entries s
        left join posts p on p.id = s.post_id left join pages g on g.id = s.page_id
        left join comments c on c.id = s.comment_id left join posts cp on cp.id = c.post_id left join pages cg on cg.id = c.page_id
        left join events e on e.id = c.event_id left join community_resources r on r.id = c.community_resource_id
        where coalesce(p.id, g.id, c.id) is null
        or s.community_id is distinct from coalesce(p.community_id, g.community_id, c.community_id)
        or s.space_id is distinct from coalesce(p.space_id, g.space_id, cp.space_id, cg.space_id, e.space_id, r.space_id)
        or s.lesson_id is distinct from c.page_id
        or not exists (select 1 from spaces where id = s.space_id and community_id = s.community_id)
        SQL), 'id');
}

function searchIndexPost(string $title, string $body, ?User $author = null, ?Space $space = null): Post
{
    return app(CreatesPosts::class)->create($author ?? test()->c['member'], $space ?? test()->spaces['discussion'], ['title' => $title, 'body' => $body]);
}

function searchIndexPage(string $title, string $body, string $space = 'course'): Page
{
    return app(CreatesPages::class)->create(test()->c['admin'], test()->spaces[$space], ['title' => $title, 'body' => $body]);
}

function searchIndexComment(HoldsComments $on, string $body, ?User $author = null, ?Comment $parent = null): Comment
{
    return app(CreatesComments::class)->create($author ?? test()->c['member'], $on, ['body' => $body, 'parent_cuid' => $parent?->cuid]);
}

/**
 * Another person at the same moment, on a real connection
 */
function searchIndexOther(): Connection
{
    config(['database.connections.second_change' => config('database.connections.'.config('database.default'))]);

    return DB::connection('second_change');
}

// ---------------------------------------------------------------------------------------------------------------------
// Each writer
// ---------------------------------------------------------------------------------------------------------------------

test('a post is found by its title and its text, and after an edit by the new words only (#123)', function () {
    $this->travelTo('2026-05-04 10:00:00');
    $post = searchIndexPost('Weekly kumquat', 'A walk in the garden');

    expect(searchIndexFinds('kumquat'))->toBe([searchIndexName($post)])
        ->and(searchIndexFinds('garden'))->toBe([searchIndexName($post)])
        ->and(searchIndexFinds('kumquat garden'))->toBe([searchIndexName($post)])
        // The words of the title are marked
        ->and(searchIndexFinds('kumquat', 'title'))->toBe([searchIndexName($post)])
        ->and(searchIndexFinds('garden', 'title'))->toBe([]);
    $entry = searchIndexEntry($post);
    expect($entry)->toMatchArray([
        'community_id' => $post->community_id, 'space_id' => $post->space_id, 'kind' => 1, 'post_id' => $post->id, 'page_id' => null, 'comment_id' => null,
        'written_at' => '2026-05-04 10:00:00', 'version' => SearchText::VERSION,
    ]);

    $this->travelTo('2026-05-05 10:00:00');
    $update = fn (array $input) => app(UpdatesPosts::class)->update($this->c['member'], $post->fresh(), $input);
    $update(['title' => 'Weekly sourdough']);
    expect(searchIndexFinds('kumquat'))->toBe([])
        ->and(searchIndexFinds('sourdough', 'title'))->toBe([searchIndexName($post)])
        ->and(searchIndexFinds('garden'))->toBe([searchIndexName($post)]);

    $update(['body' => 'A walk in the forest']);
    expect(searchIndexFinds('garden'))->toBe([])
        ->and(searchIndexFinds('forest sourdough'))->toBe([searchIndexName($post)])
        // An edit does not make an old post new, and it is the same entry
        ->and(searchIndexEntry($post))->toMatchArray(['id' => $entry['id'], 'written_at' => '2026-05-04 10:00:00']);
});

test('a lesson and a page are found, and a section is not (#123)', function () {
    $lesson = searchIndexPage('Write a kumquat', 'Start small');
    $page = searchIndexPage('House rules', 'Bring a kumquat', 'pages');
    $section = app(CreatesPages::class)->create($this->c['admin'], $this->spaces['course'], ['kind' => 'section', 'title' => 'Kumquat week']);

    expect(searchIndexFinds('kumquat'))->toBe([searchIndexName($lesson), searchIndexName($page)])
        ->and(searchIndexEntry($lesson))->toMatchArray(['kind' => 2, 'page_id' => $lesson->id, 'space_id' => $this->spaces['course']->id, 'post_id' => null, 'comment_id' => null])
        ->and(searchIndexEntry($section))->toBeNull();

    $update = fn (Page $of, array $input) => app(UpdatesPages::class)->update($this->c['admin'], $of->fresh(), $input);
    $update($section, ['title' => 'Kumquat month']);
    expect(searchIndexEntry($section))->toBeNull();

    $update($lesson, ['title' => 'Write a title']);
    expect(searchIndexFinds('kumquat'))->toBe([searchIndexName($page)])->and(searchIndexFinds('title start'))->toBe([searchIndexName($lesson)]);
    $update($page, ['body' => 'Bring a friend']);
    expect(searchIndexFinds('kumquat'))->toBe([])->and(searchIndexFinds('friend rules'))->toBe([searchIndexName($page)]);

    // The video changes no word
    $before = searchIndexEntry($lesson);
    $update($lesson, ['video_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ']);
    expect(searchIndexEntry($lesson))->toBe($before);
});

test('a comment is found, whatever it is about, by its own words only (#123)', function () {
    $event = EventModel::factory()->inSpace($this->spaces['events'])->create(['host_id' => $this->c['admin']->id]);
    $resource = CommunityResource::factory()->create(['community_id' => $this->c['community']->id, 'space_id' => $this->spaces['resources']->id]);
    $subjects = [
        'discussion' => searchIndexPost('Zucchini', 'First'), 'course' => searchIndexPage('Lesson', 'Second'), 'pages' => searchIndexPage('Page', 'Third', 'pages'),
        'events' => $event, 'resources' => $resource,
    ];

    $names = [];
    foreach ($subjects as $space => $subject) {
        $comment = searchIndexComment($subject->fresh(), 'I like a kumquat');
        $names[] = searchIndexName($comment);
        expect(searchIndexEntry($comment))->toMatchArray([
            'kind' => 3, 'comment_id' => $comment->id, 'post_id' => null, 'community_id' => $this->c['community']->id, 'space_id' => $this->spaces[$space]->id,
            // The lesson, for the rule of its quiz
            'page_id' => null, 'lesson_id' => $subject instanceof Page ? $subject->id : null,
        ]);
    }
    expect(searchIndexFinds('kumquat'))->toBe($names)
        // The words of the post are not the ones of its comment
        ->and(searchIndexFinds('zucchini'))->toBe([searchIndexName($subjects['discussion'])]);

    app(UpdatesComments::class)->update($this->c['member'], $comment->fresh(), ['body' => 'I like a quince']);
    expect(searchIndexFinds('kumquat'))->toBe(array_slice($names, 0, -1))->and(searchIndexFinds('quince'))->toBe([searchIndexName($comment)]);
});

test('the words are the ones that a reader sees (#123)', function () {
    $member = $this->c['admin'];
    $post = searchIndexPost('Links', "See [the garden](https://example.com/kumquat) and @{$member->username}.\n\n`count_notes()`\n\n<script>alert('zucchini')</script>");

    expect(searchIndexFinds('garden'))->toBe([searchIndexName($post)])
        ->and(searchIndexFinds('count_notes'))->toBe([searchIndexName($post)])
        ->and(searchIndexFinds($member->username))->toBe([searchIndexName($post)])
        // The address of a link and the marks of the HTML
        ->and(searchIndexFinds('kumquat'))->toBe([])
        ->and(searchIndexFinds('href'))->toBe([])
        ->and(searchIndexFinds('mention'))->toBe([])
        ->and(searchIndexFinds((string) $member->cuid))->toBe([])
        // Raw HTML is shown as text, so its words are words
        ->and(searchIndexFinds('zucchini'))->toBe([searchIndexName($post)]);
});

test('a pin, a reaction and a new order write no entry (#123)', function () {
    $post = searchIndexPost('Weekly kumquat', 'A walk');
    $first = searchIndexPage('One', 'A');
    $before = [searchIndexEntry($post), searchIndexEntry($first)];

    $post->update(['is_pinned' => true, 'pinned_at' => now()]);
    $first->update(['position' => 7]);

    expect([searchIndexEntry($post), searchIndexEntry($first)])->toBe($before);
});

// ---------------------------------------------------------------------------------------------------------------------
// Each way out
// ---------------------------------------------------------------------------------------------------------------------

test('a deleted post or comment leaves no word, and an answer below a marker stays (#123)', function () {
    ['member' => $member, 'admin' => $admin] = $this->c;
    $alone = searchIndexPost('Alone kumquat', 'A');
    $answered = searchIndexPost('Answered kumquat', 'B');
    $question = searchIndexComment($answered, 'Which kumquat?', $member);
    $answer = searchIndexComment($answered, 'This kumquat', $admin, $question);
    expect(searchIndexFinds('kumquat'))->toHaveCount(4);

    app(DeletesPosts::class)->delete($member, $alone->fresh());
    app(DeletesComments::class)->delete($member, $question->fresh());
    app(DeletesPosts::class)->delete($member, $answered->fresh());

    expect($answered->fresh()->isDeleted())->toBeTrue()
        ->and($question->fresh()->isDeleted())->toBeTrue()
        ->and(DB::table('search_entries')->count())->toBe(1)
        ->and(searchIndexFinds('kumquat'))->toBe([searchIndexName($answer)]);

    app(DeletesComments::class)->delete($admin, $answer->fresh());
    expect(DB::table('search_entries')->count())->toBe(0);
});

test('the team takes a post away with its comments, and the words go with them (#123)', function () {
    $post = searchIndexPost('Weekly kumquat', 'A');
    searchIndexComment($post, 'This kumquat', $this->c['admin']);

    app(DeletesPosts::class)->delete($this->c['member'], $post->fresh());
    expect(searchIndexFinds('kumquat'))->toHaveCount(1);
    app(DeletesPosts::class)->delete($this->c['owner'], $post->fresh(), ['delete_comments' => true]);

    expect(DB::table('search_entries')->count())->toBe(0);
});

test('the content that goes with an account leaves no word, and the content that stays is found (#123)', function () {
    ['member' => $member, 'admin' => $admin] = $this->c;
    searchIndexPost('Alone kumquat', 'A', $member);
    $answered = searchIndexPost('Answered kumquat', 'B', $member);
    $answer = searchIndexComment($answered, 'This kumquat', $admin);
    searchIndexComment($answered, 'Thanks for the kumquat', $member);
    $other = searchIndexPost('Another kumquat', 'C', $admin);

    app(DeletesMemberContent::class)->delete($member);

    expect(searchIndexFinds('kumquat'))->toBe([searchIndexName($other), searchIndexName($answer)])->and(DB::table('search_entries')->count())->toBe(2)
        ->and(searchIndexStray())->toBe([]);
});

test('when an account goes, the texts that stay keep their words, and the ones that go leave none (#123)', function (bool $withContent) {
    ['member' => $member, 'admin' => $admin] = $this->c;
    $post = searchIndexPost('Alone kumquat', 'A', $member);
    $answered = searchIndexPost('Answered kumquat', 'B', $member);
    $answer = searchIndexComment($answered, 'This kumquat', $admin);
    $thanks = searchIndexComment($answered, 'Thanks for the kumquat', $member);

    app(DeletesUsers::class)->delete($member->fresh(), ['delete_content' => $withContent]);

    expect($member->fresh())->toBeNull()
        ->and(searchIndexFinds('kumquat'))->toBe(array_map(searchIndexName(...), $withContent ? [$answer] : [$post, $answered, $answer, $thanks]))
        ->and(DB::table('search_entries')->count())->toBe($withContent ? 1 : 4)
        ->and(searchIndexStray())->toBe([]);
})->with(['with its content' => [true], 'without its content' => [false]]);

test('the words go with the lesson, the event, the resource, the space and the community (#123)', function () {
    $lesson = searchIndexPage('Lesson kumquat', 'A');
    searchIndexComment($lesson, 'A kumquat', $this->c['member']);
    $event = EventModel::factory()->inSpace($this->spaces['events'])->create(['host_id' => $this->c['admin']->id]);
    searchIndexComment($event, 'A kumquat');
    $resource = CommunityResource::factory()->create(['community_id' => $this->c['community']->id, 'space_id' => $this->spaces['resources']->id]);
    searchIndexComment($resource, 'A kumquat');
    $post = searchIndexPost('Post kumquat', 'A');
    searchIndexComment($post, 'A kumquat');
    $page = searchIndexPage('Page kumquat', 'A', 'pages');
    // Another community keeps its words
    $elsewhere = communityWithMembers();
    $there = Post::factory()->inSpace(Space::factory()->create(['community_id' => $elsewhere['community']->id, 'type' => KnowiiSpaceType::Discussion]))->create(['title' => 'Kumquat']);
    SearchIndex::put($there);
    expect(searchIndexFinds('kumquat'))->toHaveCount(7)->and(searchIndexStray())->toBe([]);

    app(DeletesPages::class)->delete($this->c['admin'], $lesson->fresh());
    expect(searchIndexFinds('kumquat'))->toHaveCount(5);
    $event->delete();
    expect(searchIndexFinds('kumquat'))->toHaveCount(4);
    $resource->delete();
    expect(searchIndexFinds('kumquat'))->toHaveCount(3);
    app(DeletesSpaces::class)->delete($this->c['owner'], $this->spaces['discussion']->fresh());
    expect(searchIndexFinds('kumquat'))->toBe([searchIndexName($page)])->and(DB::table('search_entries')->count())->toBe(2);
    $this->c['community']->fresh()->purge();
    expect(DB::table('search_entries')->pluck('post_id')->all())->toBe([$there->id])->and(searchIndexStray())->toBe([]);
});

test('an item goes with each thing that holds it, so its entry goes too (#123)', function () {
    // The entries have no foreign key on these: they count on the keys of the items. `c`: the database deletes the row
    $keys = DB::select(<<<'SQL'
        select conrelid::regclass::text || '.' || attname as name, confdeltype::text as way, attnotnull as is_needed from pg_constraint
        join pg_attribute on attrelid = conrelid and attnum = conkey[1]
        where contype = 'f' and conrelid = any(array['posts', 'pages', 'comments', 'events', 'community_resources', 'spaces']::regclass[])
        and confrelid = any(array['communities', 'spaces', 'posts', 'pages', 'events', 'community_resources']::regclass[]) order by 1
        SQL);
    $ways = array_map(static fn (object $key): array => [$key->way, $key->is_needed], array_column($keys, null, 'name'));

    expect($ways)->toMatchArray([
        'posts.community_id' => ['c', true], 'posts.space_id' => ['c', true], 'pages.community_id' => ['c', true], 'pages.space_id' => ['c', true],
        'events.space_id' => ['c', true], 'community_resources.space_id' => ['c', true], 'spaces.community_id' => ['c', true], 'comments.community_id' => ['c', true],
        // A comment is about one of these four
        'comments.post_id' => ['c', false], 'comments.page_id' => ['c', false], 'comments.event_id' => ['c', false], 'comments.community_resource_id' => ['c', false],
    ]);
});

test('an entry names the place of its item at the last write (#123)', function () {
    $post = searchIndexPost('Weekly kumquat', 'A walk');
    $comment = searchIndexComment($post, 'A kumquat');
    $elsewhere = Space::factory()->create(['type' => KnowiiSpaceType::Discussion]);
    // Nothing in the application moves a post today: SearchIndexWritersTest finds the code that would
    DB::table('posts')->where('id', $post->id)->update(['space_id' => $elsewhere->id, 'community_id' => $elsewhere->community_id]);
    DB::table('comments')->where('id', $comment->id)->update(['community_id' => $elsewhere->community_id]);
    expect(searchIndexStray())->toHaveCount(2);

    SearchIndex::put($post);
    SearchIndex::put($comment);

    expect(searchIndexStray())->toBe([])
        ->and(searchIndexFinds('kumquat'))->toBe([])
        ->and(searchIndexFinds('kumquat', in: $elsewhere->community))->toBe([searchIndexName($post), searchIndexName($comment)]);

    $answer = searchIndexComment(searchIndexPage('One', 'A walk'), 'A quince');
    $lesson = searchIndexPage('Two', 'A walk');
    DB::table('comments')->where('id', $answer->id)->update(['page_id' => $lesson->id]);
    SearchIndex::put($answer);
    expect(DB::table('search_entries')->where('comment_id', $answer->id)->value('lesson_id'))->toBe($lesson->id);
});

test('a delete finds the entries by an index, for each thing that can go (#123)', function (string $column) {
    // The statement of the foreign key, with the plan for any value. Without a usable index the plan reads the whole table all the same
    DB::unprepared("set local enable_seqscan = off; set local plan_cache_mode = force_generic_plan; prepare going (bigint) as delete from only search_entries where \$1 operator(pg_catalog.=) {$column}");
    $plan = implode("\n", array_map(static fn (object $row): string => (string) current((array) $row), DB::select('explain execute going (1)')));
    DB::unprepared('deallocate going');

    expect($plan)->toContain('Index Cond: ')->not->toContain('Seq Scan')->not->toContain('Filter: ');
})->with(['post_id', 'page_id', 'comment_id']);

test('the item is the only thing that takes an entry away (#123)', function () {
    // With a foreign key on the community, the space or the lesson, a delete of one of them would hold the entry before it holds the item: a
    // write at that moment would wait, or leave the words of before
    $keys = DB::select("select conname from pg_constraint where conrelid = 'search_entries'::regclass and contype = 'f' order by 1");

    expect(array_column($keys, 'conname'))->toBe(['search_entries_comment_id_foreign', 'search_entries_page_id_foreign', 'search_entries_post_id_foreign']);
});

// ---------------------------------------------------------------------------------------------------------------------
// The texts that change without a member
// ---------------------------------------------------------------------------------------------------------------------

test('the HTML that is rendered again gives its words again (#123)', function () {
    $post = searchIndexPost('Post', 'A kumquat');
    $page = searchIndexPage('Lesson', 'A kumquat');
    $comment = searchIndexComment($post, 'A kumquat');
    foreach ([$post, $page, $comment] as $item) {
        DB::table($item->getTable())->where('id', $item->id)->update(['body_html' => '<p>A quince</p>']);
    }
    DB::update("update search_entries set words = '''quince'':1'::tsvector");

    app(RendersContentAgain::class)->renderAgain(dryRun: true);
    expect(searchIndexFinds('kumquat'))->toBe([]);
    app(RendersContentAgain::class)->renderAgain();

    expect(searchIndexFinds('kumquat'))->toBe([searchIndexName($post), searchIndexName($page), searchIndexName($comment)])
        ->and(DB::table('search_entries')->whereRaw("words @@ 'quince'::tsquery")->count())->toBe(0);
});

test('an address in the words of a text changes, and the next build gives the new words (#123)', function () {
    $address = fn (string $start): string => "/{$start}/uploads/{$this->c['community']->cuid}/2026/12/photo.png";
    $post = searchIndexPost('Post', 'Before');
    $page = searchIndexPage('Lesson', 'Before');
    $comment = searchIndexComment($post, 'Before');
    $other = searchIndexPost('Other', 'Before');
    foreach ([$post, $page, $comment] as $item) {
        DB::table($item->getTable())->where('id', $item->id)->update(['body' => '`'.$address('storage').'`', 'body_html' => "<p><code>{$address('storage')}</code></p>"]);
        SearchIndex::put($item);
    }
    $names = [searchIndexName($post), searchIndexName($page), searchIndexName($comment)];
    $untouched = searchIndexEntry($other);
    expect(searchIndexFinds('storage'))->toBe($names);

    app(ChangesFileAddresses::class)->change();
    expect(DB::table('search_entries')->where('version', SearchIndex::OUTDATED)->count())->toBe(3);
    app(BuildsSearch::class)->build();

    expect(searchIndexFinds('storage'))->toBe([])
        ->and(searchIndexFinds('files'))->toBe($names)
        ->and(searchIndexEntry($other))->toBe($untouched);
});

// ---------------------------------------------------------------------------------------------------------------------
// A write never fails and never waits because of the index
// ---------------------------------------------------------------------------------------------------------------------

test('an odd text is stored, and its other words are found (#123)', function (string $body) {
    $post = searchIndexPost('Kumquat', "garden {$body}");
    $comment = searchIndexComment($post, 'garden '.mb_substr($body, 0, 9900));

    expect($post->fresh())->not->toBeNull()
        ->and(searchIndexFinds('kumquat'))->toBe([searchIndexName($post)])
        ->and(searchIndexFinds('garden'))->toBe([searchIndexName($post), searchIndexName($comment)])
        ->and((string) searchIndexEntry($post)['words'])->toContain("'^kumquat'");
})->with([
    'the longest text of different pairs' => fn () => implode('', array_map(static fn (int $sign): string => mb_chr(0x20000 + $sign), range(0, 39999))),
    'one word of 50,000 letters' => fn () => str_repeat('a', 49900),
    'one emoji of 20,000 parts' => fn () => '👩'.str_repeat("\u{200D}👩", 19999),
    'one letter with many accents' => fn () => 'e'.str_repeat("\u{0301}", 20000).'t',
    'signs of a query, quotes and backslashes' => fn () => str_repeat("' \\ :* & | ! <-> ''::tsvector ^ = \\' ", 300),
    'signs without a place in Unicode' => fn () => "a\u{FFFF}b\u{E000}c\u{202E}d\u{FEFF}e\u{0085}f\u{FFFD}g",
    'signs that become many' => fn () => str_repeat("\u{FDFA}\u{3300}", 5000),
]);

test('the end of a text that is too long for the index is cut, and its start and its title are found (#123)', function () {
    $pair = static fn (int $number): string => mb_chr(0x20000 + $number).mb_chr(0x30000 + $number % 4000);
    $post = Post::factory()->inSpace($this->spaces['discussion'])->create(['title' => 'Kumquat', 'body' => 'x']);
    DB::table('posts')->where('id', $post->id)->update(['body_html' => '<p>&lt;quince&gt; &amp;lt; '.implode(' ', array_map($pair, range(0, 41999))).str_repeat(' a-b-c-d'.' e', 30000).implode(' ', array_map(static fn (int $n): string => "word{$n}", range(1, 40000))).'</p>']);

    SearchIndex::put($post);

    expect(searchIndexFinds('kumquat', 'title'))->toBe([searchIndexName($post)])
        ->and(searchIndexFinds($pair(0)))->toBe([searchIndexName($post)])
        // A sign of the text is no mark of the HTML
        ->and(searchIndexFinds('quince'))->toBe([searchIndexName($post)])
        ->and(searchIndexFinds('word40000'))->toBe([]);
});

test('when the database refuses the words, the text is stored, the words of before are gone, and the log does not hold the text (#123)', function () {
    $post = searchIndexPost('Weekly kumquat', 'A walk');
    $other = searchIndexPost('Quince', 'Fine');
    DB::unprepared(<<<'SQL'
        create function pg_temp.refuse() returns trigger language plpgsql as $$ begin
            if new.words @@ 'poison'::tsquery then raise exception 'too long' using errcode = 'program_limit_exceeded'; end if;
            return new;
        end $$;
        create trigger refuse before insert or update on search_entries for each row execute function pg_temp.refuse();
        SQL);
    $logged = entCaptureLogs();

    app(UpdatesPosts::class)->update($this->c['member'], $post->fresh(), ['body' => 'A secret poison']);
    $comment = searchIndexComment($post, 'More poison');

    expect($post->fresh()->body)->toBe('A secret poison')
        ->and($comment->fresh()->body)->toBe('More poison')
        ->and(searchIndexFinds('kumquat'))->toBe([])
        ->and(searchIndexEntry($post))->toMatchArray(['words' => '', 'version' => SearchText::VERSION]);
    $errors = array_values(array_filter($logged->getArrayCopy(), static fn ($entry): bool => str_contains(json_encode($entry), 'refused the words')));
    expect($errors)->toHaveCount(2)->and(json_encode($errors))->toContain('54000')->not->toContain('poison')->not->toContain('secret');

    // A part of the build writes the other texts all the same
    DB::table('search_entries')->delete();
    expect(app(BuildsSearch::class)->build())->toMatchArray(['texts' => 3, 'isComplete' => true])
        ->and(searchIndexFinds('quince'))->toBe([searchIndexName($other)]);
});

test('an error that is not about the words ends the write, as any other error does (#123)', function () {
    // The database stops one statement: the words of it are right, so nothing says that the text has none
    $isStopped = false;
    DB::beforeExecuting(static function (string $query, array $bindings) use (&$isStopped): void {
        if (! $isStopped && str_starts_with($query, 'insert into search_entries')) {
            $isStopped = true;
            throw new QueryException('pgsql', $query, $bindings, new PDOException('canceling statement', 57014));
        }
    });

    expect(fn () => searchIndexPost('Weekly kumquat', 'A walk'))->toThrow(QueryException::class, 'canceling statement')
        ->and(Post::query()->count())->toBe(0);
    searchIndexPost('Weekly kumquat', 'A walk');
    expect(searchIndexFinds('kumquat'))->toHaveCount(1);
});

test('a text without a date has an entry too (#123)', function () {
    $post = searchIndexPost('Weekly kumquat', 'A walk');
    DB::table('search_entries')->delete();
    DB::table('posts')->where('id', $post->id)->update(['created_at' => null]);

    SearchIndex::put($post);

    expect(searchIndexFinds('kumquat'))->toBe([searchIndexName($post)]);
});

test('the title of one change and the text of another one at the same moment both count (#123)', function () {
    withoutTestTransaction(function () {
        searchIndexSetUp();
        $post = searchIndexPost('Title of before', 'Text of before');
        $member = test()->c['member'];
        // Each request has read the post before the other one ends
        $first = Post::query()->with('author', 'space.community')->findOrFail($post->id);
        $second = Post::query()->with('author', 'space.community')->findOrFail($post->id);

        changesAtTheSameMoment(
            static fn () => app(UpdatesPosts::class)->update($member, $first, ['title' => 'Weekly kumquat']),
            static function () use ($second, $member) {
                $again = clone $second;

                return app(UpdatesPosts::class)->update($member, $again->setConnection(DB::getDefaultConnection()), ['body' => 'A quince']);
            },
            '/^update "posts" set/',
        );

        expect(searchIndexFinds('kumquat quince'))->toBe([searchIndexName($post)])->and(searchIndexFinds('before'))->toBe([]);
    });
});

test('a page that is saved without a change keeps the words of another change at the same moment (#123)', function () {
    withoutTestTransaction(function () {
        searchIndexSetUp();
        $page = searchIndexPage('Title of before', 'A walk', 'pages');
        $admin = test()->c['admin'];
        $second = Page::query()->with('space.community')->findOrFail($page->id);

        changesAtTheSameMoment(
            static fn () => app(UpdatesPages::class)->update($admin, $page->fresh(), ['title' => 'Weekly kumquat']),
            static function () use ($second, $admin) {
                $again = clone $second;

                // The same title and text: the database has nothing to write, so this save does not hold the page by itself
                return app(UpdatesPages::class)->update($admin, $again->setConnection(DB::getDefaultConnection()), ['title' => 'Title of before', 'body' => 'A walk']);
            },
            '/ for no key update|^insert into search_entries/',
        );

        expect($page->fresh()->title)->toBe('Weekly kumquat')
            ->and(searchIndexFinds('kumquat'))->toBe([searchIndexName($page)])->and(searchIndexFinds('before'))->toBe([]);
    });
});

test('a write does not wait for a person who holds its community, its space or its lesson (#123)', function (string $table) {
    withoutTestTransaction(function () use ($table) {
        $built = DB::table('search_builds')->get()->map(static fn (object $row): array => (array) $row)->all();
        try {
            searchIndexSetUp();
            $lesson = searchIndexPage('Lesson', 'Text');
            $known = searchIndexComment($lesson, 'A kumquat');
            $new = Comment::factory()->onPage($lesson)->create(['body' => 'A quince', 'author_id' => $known->author_id]);
            $other = searchIndexOther();
            $other->beginTransaction();
            $other->select("select id from {$table} where id = ? for update", [['communities' => $lesson->community_id, 'spaces' => $lesson->space_id, 'pages' => $lesson->id][$table]]);
            DB::statement("SET lock_timeout = '300ms'");

            DB::transaction(static function () use ($known, $new): void {
                DB::table('comments')->where('id', $known->id)->update(['body_html' => '<p>A sourdough</p>']);
                SearchIndex::put($known);
                SearchIndex::put($new);
            });
            expect(searchIndexFinds('sourdough'))->toBe([searchIndexName($known)])
                ->and(searchIndexFinds('kumquat'))->toBe([])
                ->and(searchIndexFinds('quince'))->toBe([searchIndexName($new)]);
        } finally {
            DB::statement('RESET lock_timeout');
            DB::purge('second_change');
            DB::table('search_builds')->delete();
            DB::table('search_builds')->insert($built);
        }
    });
})->with(['the community' => ['communities'], 'the space' => ['spaces'], 'the lesson' => ['pages']]);

test('an item that another person deleted at the same moment gets no entry (#123)', function () {
    $post = searchIndexPost('Weekly kumquat', 'A walk');
    DB::table('posts')->where('id', $post->id)->delete();

    SearchIndex::put($post);

    expect(DB::table('search_entries')->count())->toBe(0);
});

test('a text that became a marker loses its words at the next write (#123)', function () {
    $post = searchIndexPost('Weekly kumquat', 'A walk');
    DB::table('posts')->where('id', $post->id)->update(['deleted_at' => now(), 'title' => '', 'body' => '', 'body_html' => '']);

    SearchIndex::put($post);

    expect(searchIndexEntry($post))->toBeNull();
});

test('the words and the text are one transaction (#123)', function () {
    $post = searchIndexPost('Weekly kumquat', 'A walk');

    expect(function () use ($post) {
        DB::transaction(function () use ($post) {
            app(UpdatesPosts::class)->update($this->c['member'], $post->fresh(), ['title' => 'Weekly sourdough']);
            throw new RuntimeException('stopped');
        });
    })->toThrow(RuntimeException::class, 'stopped');
    expect(searchIndexFinds('kumquat'))->toBe([searchIndexName($post)])->and(searchIndexFinds('sourdough'))->toBe([]);

    withoutTestTransaction(function () {
        expect(fn () => SearchIndex::put(new Post))->toThrow(LogicException::class)
            ->and(fn () => SearchIndex::forget(KnowiiSearchKind::Post, [1]))->toThrow(LogicException::class)
            ->and(fn () => SearchIndex::outdate(KnowiiSearchKind::Post, [1]))->toThrow(LogicException::class);
    });
});

test('HTML that is rendered again is the one of the text of that moment (#1207, #123)', function (Closure $change, string $html, array $found) {
    withoutTestTransaction(function () use ($change, $html, $found) {
        searchIndexSetUp();
        $post = searchIndexPost('Post', 'A kumquat');
        searchIndexComment($post, 'An answer', test()->c['admin']);
        DB::table('posts')->where('id', $post->id)->update(['body_html' => '<p>Old</p>']);
        $second = app(RendersContentAgain::class);

        // The post is read, and it changes before its new HTML is written
        $counts = changesAtTheSameMoment(static fn () => $change($post->fresh()), static fn () => $second->renderAgain(), '/ for no key update|^update "posts" set "body_html"/');

        expect($post->fresh()->body_html)->toBe($html)
            ->and($counts['posts'])->toBe(['checked' => 1, 'changed' => 0])
            ->and(searchIndexFinds('kumquat'))->toBe([])
            ->and(searchIndexFinds('quince'))->toHaveCount(count($found));
    });
})->with([
    'an edit' => [fn (Post $post) => app(UpdatesPosts::class)->update(test()->c['member'], $post, ['body' => 'A quince']), '<p>A quince</p>', ['post']],
    'a marker' => [fn (Post $post) => app(DeletesPosts::class)->delete(test()->c['member'], $post), '', []],
]);

test('each writer brings its own transaction (#123)', function () {
    // The other tests run inside the transaction of the test, so they do not see a writer without one
    withoutTestTransaction(function () {
        searchIndexSetUp();
        ['member' => $member, 'admin' => $admin] = test()->c;
        $post = searchIndexPost('Post', 'A kumquat');
        $lesson = searchIndexPage('Lesson', 'A kumquat');
        $question = searchIndexComment($post, 'A kumquat', $member);
        searchIndexComment($post, 'An answer', $admin, $question);
        DB::table('posts')->where('id', $post->id)->update(['body_html' => '<p>Old</p>']);

        app(RendersContentAgain::class)->renderAgain();
        app(UpdatesPages::class)->update($admin, $lesson->fresh(), ['body' => 'A quince']);
        app(UpdatesComments::class)->update($member, $question->fresh(), ['body' => 'A quince']);
        expect(searchIndexFinds('kumquat'))->toBe([searchIndexName($post)])
            ->and(searchIndexFinds('quince'))->toBe([searchIndexName($lesson), searchIndexName($question)]);

        DB::table('pages')->where('id', $lesson->id)->update(['body_html' => '<p>/storage/uploads/'.test()->c['community']->cuid.'/2026/12/photo.png</p>']);
        app(ChangesFileAddresses::class)->change();
        expect(searchIndexEntry($lesson)['version'])->toBe(SearchIndex::OUTDATED);

        app(DeletesComments::class)->delete($member, $question->fresh());
        app(DeletesMemberContent::class)->delete($member);
        expect(searchIndexEntry($question))->toBeNull()->and(searchIndexEntry($post))->toBeNull();
    });
});

test('an entry names one item of its kind (#123)', function () {
    $post = searchIndexPost('Weekly kumquat', 'A walk');

    expect(fn () => DB::transaction(static fn () => DB::table('search_entries')->where('post_id', $post->id)->update(['kind' => 3])))->toThrow(Exception::class, 'search_entries_kind_check');
});

test('the index is in no export (#123)', function () {
    searchIndexPost('Weekly kumquat', 'A walk');
    $path = app(ExportsCommunities::class)->export($this->c['community']->fresh());
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $files = '';
    for ($number = 0; $number < $zip->numFiles; $number++) {
        $files .= $zip->getNameIndex($number).$zip->getFromIndex($number);
    }
    $zip->close();
    unlink($path);

    expect($files)->toContain('Weekly kumquat')->not->toContain('search_entries')->not->toContain("'^kumquat'");
});
