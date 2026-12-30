<?php

use App\Contracts\Search\SearchesTexts;
use App\Enums\KnowiiSearchKind;
use App\Exceptions\BusinessException;
use App\Models\Post;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\Search\SearchTime;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

/*
 * The time of a search is a part of its answer (#123, ADR 0099): it leaves at the next step of 100 ms, and stops after 2 seconds.
 */

beforeEach(function () {
    Queue::fake();
});

/**
 * The time of a real search, in ms, with its answer or its exception
 *
 * @return array{float, mixed}
 */
function searchTimeOf(Closure $search): array
{
    $start = hrtime(true);
    try {
        $answer = SearchTime::keep($search);
    } catch (Throwable $e) {
        $answer = $e;
    }

    return [(hrtime(true) - $start) / 1_000_000, $answer];
}

test('an answer leaves at the next step of 100 ms, and so does an error (#123)', function () {
    foreach ([[0, 100], [30, 100], [130, 200]] as [$work, $step]) {
        [$ms, $answer] = searchTimeOf(function () use ($work): string {
            usleep($work * 1000);

            return 'done';
        });
        expect($answer)->toBe('done')
            // Never before the step. After it, a busy machine can take a moment
            ->and($ms)->toBeGreaterThanOrEqual($step)->toBeLessThan($step + 1000);
    }
    [$ms, $error] = searchTimeOf(fn () => throw new RuntimeException('no'));
    expect($error)->toBeInstanceOf(RuntimeException::class)->and($ms)->toBeGreaterThanOrEqual(100);

    // Only to the next step, never a whole one more
    Sleep::fake();
    $waits = [];
    Sleep::whenFakingSleep(function ($duration) use (&$waits): void {
        $waits[] = $duration->totalMilliseconds;
    });
    foreach ([0, 30, 60, 130] as $work) {
        SearchTime::keep(fn () => usleep($work * 1000));
    }
    expect($waits)->toHaveCount(4)->and(max($waits))->toBeLessThanOrEqual(100)->and(min($waits))->toBeGreaterThanOrEqual(0);
});

test('it waits after its transaction, once for all the kinds (#123)', function () {
    $c = communityWithMembers();
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $c['community']->id]))->create();
    Post::factory()->inSpace($space)->create();
    $before = DB::transactionLevel();
    $levels = [];
    Sleep::fake();
    Sleep::whenFakingSleep(function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    });

    $pages = app(SearchesTexts::class)->search(User::query()->findOrFail($c['member']->id), $c['community'], 'note', KnowiiSearchKind::cases(), 3);

    expect(array_keys($pages))->toBe([1, 2, 3])->and($levels)->toBe([$before]);
});

test('the server stops a search that takes too long, with the same words for each reader (#123)', function () {
    Sleep::fake();
    [$ms, $error] = searchTimeOf(function (SearchTime $time): void {
        DB::select('select pg_sleep(1.9)');
        $time->limitTheNext();
        // Two seconds for the whole search, not for each statement
        DB::select('select pg_sleep(1.9)');
    });
    expect($error)->toBeInstanceOf(BusinessException::class)
        ->and($error->getMessage())->toBe('This search takes too long. Add a word.')
        ->and($ms)->toBeGreaterThan(1950)->toBeLessThan(3000);

    // The limit ends with the search
    expect(DB::scalar("select current_setting('statement_timeout')"))->toBe('0')
        // Inside a search it is the time that is left, in ms
        ->and(searchTimeOf(fn () => DB::scalar("select setting::int from pg_settings where name = 'statement_timeout'"))[1])->toBeGreaterThan(0)->toBeLessThanOrEqual(2000)
        ->and(DB::scalar("select current_setting('statement_timeout')"))->toBe('0');
});

test('a search that is stopped leaves no word of its question in the log (#123)', function () {
    Sleep::fake();
    [, $error] = searchTimeOf(function (): void {
        DB::statement('set local statement_timeout = 20');
        DB::select('select pg_sleep(1), ?::text', ['kumquat']);
    });

    expect($error)->toBeInstanceOf(BusinessException::class)->and($error->getMessage())->toBe(SearchTime::TOO_SLOW);
    for ($one = $error; $one !== null; $one = $one->getPrevious()) {
        expect($one->getMessage())->not->toContain('kumquat')->not->toContain('select');
    }
});

test('another error of the database stays what it is (#123)', function () {
    Sleep::fake();
    [, $error] = searchTimeOf(fn () => DB::select('select 1/0'));
    expect($error)->toBeInstanceOf(QueryException::class);
});
