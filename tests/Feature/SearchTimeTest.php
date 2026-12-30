<?php

use App\Contracts\Search\SearchesCommunity;
use App\Contracts\Search\SearchesTexts;
use App\Enums\KnowiiSearchKind;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\Post;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\Search\SearchTime;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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

test('each list of the members in a search gets the time that is left (#123)', function () {
    $owner = User::factory()->withUserProfile()->create();
    $community = Community::factory()->create(['owner_id' => $owner->id]);
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    app(SearchesCommunity::class)->search($owner, $community, $owner->name, null, 0);

    // The one small statement that is not a list says which index the search reads
    $lists = array_values(array_filter($statements, static fn (string $sql): bool => ! str_contains($sql, 'search_builds')));
    $ofMembers = array_keys(array_filter($lists, static fn (string $sql): bool => str_contains($sql, 'community_role')));
    // The count, and the names
    expect($ofMembers)->toHaveCount(2);
    foreach ($ofMembers as $at) {
        expect($lists[$at - 1])->toContain("set_config('statement_timeout'");
    }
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

test('another error of the database keeps its code, and no word of the question (#123)', function () {
    Sleep::fake();
    [, $error] = searchTimeOf(fn () => DB::select("select ('kumquat' || ?::text)::int", ['walnut']));
    expect($error)->toBeInstanceOf(QueryException::class)->and($error->getCode())->toBe('22P02')->and($error->errorInfo)->toBe(['22P02'])->and($error->getBindings())->toBe([]);

    $lines = [];
    Log::listen(static function (MessageLogged $line) use (&$lines): void {
        $lines[] = $line->message.' '.json_encode(array_keys($line->context)).' '.($line->context['exception'] ?? '');
    });
    // The line does not say who asked
    $this->actingAs(User::factory()->create());
    report($error);
    expect($lines)->toHaveCount(1)->and($lines[0])->toContain(' ["exception"] ');
    for ($one = $error; $one !== null; $one = $one->getPrevious()) {
        $lines[] = $one->getMessage();
    }
    foreach ($lines as $line) {
        expect($line)->not->toContain('kumquat')->not->toContain('walnut')->toContain('22P02');
    }
});
