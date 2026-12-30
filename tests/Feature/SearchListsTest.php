<?php

use App\Contracts\Search\BuildsSearch;
use App\Enums\KnowiiSearchKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\Search\SearchIndex;
use App\Support\Search\SearchLists;
use App\Support\Search\SearchReach;
use App\Support\Search\SearchSizes;
use App\Support\Search\SearchText;
use App\Support\Search\SearchTime;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

/*
 * The order and the number of the results (#123, ADR 0099; design, 3.1 and 5): the title, then the exact words, then the newest, whatever
 * way the server takes to find them.
 */

beforeEach(function () {
    Queue::fake();
    Sleep::fake();
    $this->c = communityWithMembers();
    $group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    $this->open = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Discussion]);
    $this->closed = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Groups]);
});

/**
 * Many posts at once, with their words. The first one is the oldest
 *
 * @param  list<array{0: string, 1: string, 2?: Space}>  $texts  The title, the text and the space
 */
function searchListsPosts(array $texts, int $startMinute = 0): void
{
    $c = test()->c;
    $kind = KnowiiSearchKind::Post;
    foreach (array_chunk($texts, 500, true) as $chunk) {
        $posts = $entries = [];
        foreach ($chunk as $number => $text) {
            $minute = $startMinute + $number;
            $space = $text[2] ?? test()->open;
            $at = now()->startOfDay()->subYear()->addMinutes($minute)->toDateTimeString();
            $posts[] = ['cuid' => 'searchlists'.str_pad((string) $minute, 13, '0', STR_PAD_LEFT), 'community_id' => $c['community']->id, 'space_id' => $space->id, 'author_id' => $c['owner']->id, 'title' => $text[0], 'slug' => 'post-'.$minute, 'body' => $text[1], 'body_html' => '<p>'.$text[1].'</p>', 'created_at' => $at, 'updated_at' => $at];
            $entries[] = [$at, SearchIndex::place($c['community']->id, $kind).' '.SearchText::vector($text[0], $text[1])];
        }
        DB::table('posts')->insert($posts);
        $ids = DB::table('posts')->whereIn('cuid', array_column($posts, 'cuid'))->pluck('id', 'cuid');
        DB::table('search_entries')->insert(array_map(static fn (array $post, array $entry): array => ['community_id' => $post['community_id'], 'space_id' => $post['space_id'], 'kind' => $kind->value, 'post_id' => $ids[$post['cuid']], 'written_at' => $entry[0], 'version' => SearchText::VERSION, 'words' => $entry[1]], $posts, $entries));
    }
}

/**
 * The posts of a question, in their order, and whether there are more
 *
 * @return array{list<int>, bool}
 */
function searchListsFirst(User $reader, string $question, ?int $texts): array
{
    $community = test()->c['community'];
    $reader = User::query()->findOrFail($reader->id);
    ['entries' => $entries, 'isCapped' => $isCapped] = SearchTime::keep(static fn (SearchTime $time): array => SearchLists::first(KnowiiSearchKind::Post, $community->id, SearchReach::of($reader, $community, [KnowiiSearchKind::Post]), SearchText::question($question), $texts, $time));

    return [array_column($entries, 'item'), $isCapped];
}

/**
 * The same by a plain read of every text of these spaces
 *
 * @param  list<Space>  $spaces
 * @return array{list<int>, bool}
 */
function searchListsPlain(array $spaces, string $question): array
{
    $asked = SearchText::question($question);
    $ids = array_column(DB::select(
        'select post_id from (select *, words @@ ?::tsquery as t, words @@ ?::tsquery as e, words @@ ?::tsquery as m from search_entries offset 0) s where m and space_id = any(?::bigint[]) order by t desc, e desc, written_at desc, id desc',
        [$asked['title'], $asked['exact'], $asked['wide'], '{'.implode(',', array_column($spaces, 'id')).'}'],
    ), 'post_id');

    return [array_slice($ids, 0, SearchLists::MOST), count($ids) > SearchLists::MOST];
}

/**
 * How many statements of each way ran in the callback
 *
 * @return array{walk: int, index: int, sample: int}
 */
function searchListsWays(Closure $callback): array
{
    $ways = ['walk' => 0, 'index' => 0, 'sample' => 0];
    DB::listen(static function (QueryExecuted $query) use (&$ways): void {
        $way = match (true) {
            ! str_contains($query->sql, 'from search_entries') => null,
            str_contains($query->sql, 'count(*) filter') => 'sample',
            str_contains($query->sql, 'offset 0') => str_contains($query->sql, 'as t,') ? null : 'index',
            default => 'walk',
        };
        if ($way !== null) {
            $ways[$way]++;
        }
    });
    $callback();

    return $ways;
}

test('the exact word comes first, also when it is older than 600 longer ones (#123)', function () {
    searchListsPosts([['Old', 'my cat sleeps'], ...array_fill(0, 600, ['New', 'a category of notes'])]);
    app(BuildsSearch::class)->build();

    foreach ([null, 601, 5000] as $texts) {
        [$ids, $isCapped] = searchListsFirst($this->c['member'], 'cat', $texts);
        expect($ids[0])->toBe(DB::table('posts')->where('title', 'Old')->value('id'))
            ->and($ids)->toHaveCount(500)
            ->and($isCapped)->toBeTrue();
    }
    $answer = searchAsk($this->c['member'], KnowiiSearchKind::Post, 'cat', ['limit' => 2])->assertOk();
    expect($answer->json('data.0.title'))->toBe('Old')
        ->and($answer->json('data.0.extract.1'))->toBe(['text' => 'cat', 'match' => true])
        ->and($answer->json('metadata.pagination.totalCount'))->toBe(500)
        ->and($answer->json('metadata.isCapped'))->toBeTrue();
});

test('the order: every word in the title, then the exact words, then the newest (#123)', function () {
    searchListsPosts([
        ['Notes of the week', 'nothing'],
        ['One', 'a note'],
        ['Note', 'nothing'],
        ['Two', 'a notebook'],
        ['Three', 'a note'],
        ['Four', 'a notebook'],
        ['A notebook', 'nothing'],
        ['Nothing', 'nothing'],
    ]);

    [$ids, $isCapped] = searchListsFirst($this->c['member'], 'note', null);
    expect(DB::table('posts')->pluck('title', 'id')->only($ids)->count())->toBe(7)
        ->and(array_map(fn (int $id): string => DB::table('posts')->where('id', $id)->value('title'), $ids))->toBe(['Note', 'A notebook', 'Notes of the week', 'Three', 'One', 'Four', 'Two'])
        ->and($isCapped)->toBeFalse();
});

test('a phrase that is not in the text is no result, also when its words are in the title (#123)', function () {
    // The newest one has the two words in its title, and not side by side
    searchListsPosts([['The weekly review', 'nothing'], ...array_fill(0, 600, ['Other', 'a weekly review']), ['Review: my weekly notes', 'nothing']]);

    [$ids] = searchListsFirst($this->c['member'], '"weekly review"', null);
    expect($ids)->not->toContain(DB::table('posts')->where('title', 'Review: my weekly notes')->value('id'))->toHaveCount(500)
        ->and($ids[0])->toBe(DB::table('posts')->where('title', 'The weekly review')->value('id'));
    // Without the quotes it is one, before the older title
    [$ids] = searchListsFirst($this->c['member'], 'review weekly', null);
    expect(DB::table('posts')->where('id', $ids[0])->value('title'))->toBe('Review: my weekly notes');
});

test('each way gives the first results of a plain read of what the reader can open (#123)', function () {
    // 2,400 texts: words of many shares, one word of the newest texts only, and every third text is closed to the member
    mt_srand(123);
    $texts = [];
    foreach (range(1, 2400) as $number) {
        $words = ['text'.$number];
        foreach (['the' => 90, 'note' => 45, 'notebook' => 40, 'template' => 12, 'cat' => 2, 'category' => 30, 'rare' => 1] as $word => $percent) {
            if (mt_rand(1, 100) <= $percent) {
                $words[] = $word;
            }
        }
        if ($number > 2250 && $number % 2 === 0) {
            $words[] = 'summit';
        }
        shuffle($words);
        $texts[] = [implode(' ', array_slice($words, 0, mt_rand(1, 2))), implode(' ', $words), $number % 3 === 0 ? $this->closed : $this->open];
    }
    searchListsPosts($texts);

    $wrong = [];
    foreach (['the', 'note', 'notes', 'cat', 'template', 'rare', 'summit', 'the note', '"the note"', 'note cat', 'text17', 'nothing'] as $question) {
        foreach (['member' => [$this->open], 'owner' => [$this->open, $this->closed]] as $who => $spaces) {
            $plain = searchListsPlain($spaces, $question);
            foreach ([null, 2400, 400_000] as $size) {
                if (searchListsFirst($this->c[$who], $question, $size) !== $plain) {
                    $wrong[] = "{$question}, {$who}, ".($size ?? 'no number');
                }
            }
        }
    }
    expect($wrong)->toBe([]);
});

test('a frequent word is read from the newest text back, and a rare one through the index; a small kind always takes the index (#123)', function () {
    searchListsPosts([...array_fill(0, 1100, ['One', 'the note']), ['Two', 'kumquat'], ...array_fill(0, 60, ['Three', 'the summit'])]);
    $ways = fn (string $question, ?int $texts): array => searchListsWays(fn () => searchListsFirst($this->c['member'], $question, $texts));

    // The newest that match and the exact ones by the walk; no title has the word, so its two lists take the index
    expect($ways('the', 1161))->toBe(['walk' => 2, 'index' => 2, 'sample' => 1])
        ->and($ways('kumquat', 1161))->toBe(['walk' => 0, 'index' => 1, 'sample' => 1])
        // Frequent this week, and rare before: the walk ends, and the index gives the rest
        ->and($ways('summit', 400_000))->toBe(['walk' => 1, 'index' => 1, 'sample' => 1])
        ->and($ways('the', null))->toBe(['walk' => 0, 'index' => 4, 'sample' => 0])
        ->and($ways('the', 1000))->toBe(['walk' => 0, 'index' => 4, 'sample' => 0]);
});

test('the way to search does not depend on texts that the reader cannot open (#123)', function () {
    // The newest 1,000 texts hold the word, and they are closed to the member
    searchListsPosts([['Open', 'the walnut'], ...array_fill(0, 1100, ['Closed', 'the walnut', $this->closed])]);
    $ways = fn (string $who): array => searchListsWays(fn () => searchListsFirst($this->c[$who], 'walnut', 1101));

    expect($ways('member'))->toBe(['walk' => 0, 'index' => 1, 'sample' => 1])
        ->and($ways('owner')['walk'])->toBeGreaterThan(0);
});

test('each list gets the time that is left, and not the whole time again (#123)', function () {
    searchListsPosts(array_fill(0, 510, ['A walnut', 'the walnut']));
    $limits = [];
    DB::listen(static function (QueryExecuted $query) use (&$limits): void {
        if (str_contains($query->sql, 'from search_entries') && str_contains($query->sql, 'as in_title')) {
            $limits[] = (int) DB::scalar("select setting from pg_settings where name = 'statement_timeout'");
            usleep(300_000);
        }
    });

    searchListsFirst($this->c['member'], 'waln', null);

    expect(count($limits))->toBeGreaterThan(1);
    foreach (array_slice($limits, 1) as $number => $limit) {
        expect($limit)->toBeLessThanOrEqual($limits[$number] - 300);
    }
});

test('the build counts the texts of the large kinds once a day (#123)', function () {
    $community = $this->c['community']->id;
    searchListsPosts(array_fill(0, 1001, ['One', 'the note']));
    app(BuildsSearch::class)->build();
    expect(SearchSizes::of($community, KnowiiSearchKind::Post))->toBe(1001)
        ->and(SearchSizes::of($community, KnowiiSearchKind::Comment))->toBeNull();

    searchListsPosts([['Two', 'the note']], 2000);
    app(BuildsSearch::class)->build();
    expect(SearchSizes::of($community, KnowiiSearchKind::Post))->toBe(1001);
    $this->travel(1)->days();
    app(BuildsSearch::class)->build();
    expect(SearchSizes::of($community, KnowiiSearchKind::Post))->toBe(1002);

    // Without a number, the answer is the same
    $before = searchAsk($this->c['member'], KnowiiSearchKind::Post, 'note')->getContent();
    Cache::flush();
    expect(searchAsk($this->c['member'], KnowiiSearchKind::Post, 'note')->getContent())->toBe($before);
});
