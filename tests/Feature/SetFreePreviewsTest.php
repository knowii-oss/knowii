<?php

use App\ApiRoutes;
use App\Constants;
use App\Contracts\Pages\SetsFreePreviews;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\Community;
use App\Models\Page;
use App\Models\Space;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * Several free previews in one request (#1881, design free-preview.md, 9.1 and 10): the steps of a program that a creator makes
 * free and closes with one press. All changes are stored, or none. In the course, `lesson` and `second` are free; in the pages
 * space, `page` is.
 */

beforeEach(function () {
    freePreviewSetUp($this);
    Event::fake([SpaceTreeChanged::class]);
});

/**
 * @param  array<string, bool>  $changes  By the cuid of the page
 */
function previewsChange(?User $user, array $changes, ?Community $community = null): TestResponse
{
    return previewsSend($user, ['pages' => array_map(static fn (string $cuid, bool $isFree): array => ['cuid' => $cuid, 'free_preview' => $isFree], array_keys($changes), $changes)], $community);
}

function previewsSend(?User $user, array $input, ?Community $community = null): TestResponse
{
    return previewAsk($user, 'PATCH', ApiRoutes::path(ApiRoutes::COMMUNITY_FREE_PREVIEWS, [ApiRoutes::PARAM_COMMUNITY => ($community ?? test()->community)->cuid]), $input);
}

/**
 * The titles of the free pages, in the order of the database
 *
 * @return list<string>
 */
function previewsNow(): array
{
    return DB::table('pages')->where('free_preview', true)->orderBy('id')->pluck('title')->all();
}

test('one request makes some pages free and closes others, also of several spaces, and answers in its own order', function () {
    $answer = previewsChange($this->c['owner'], [$this->closedPage->cuid => true, $this->lesson->cuid => false, $this->closed->cuid => true, $this->second->cuid => true])->assertOk();

    expect($answer->json('data'))->toBe([
        ['cuid' => $this->closedPage->cuid, 'page_access' => ['access' => 'free', 'space_name' => 'Editors desk', 'can_set_free_preview' => true]],
        ['cuid' => $this->lesson->cuid, 'page_access' => ['access' => 'locked', 'space_name' => 'Writing course', 'can_set_free_preview' => true]],
        ['cuid' => $this->closed->cuid, 'page_access' => ['access' => 'free', 'space_name' => 'Writing course', 'can_set_free_preview' => true]],
        ['cuid' => $this->second->cuid, 'page_access' => ['access' => 'free', 'space_name' => 'Writing course', 'can_set_free_preview' => true]],
    ])->and(previewsNow())->toEqualCanonicalizing([$this->closed->title, $this->second->title, $this->page->title, $this->closedPage->title]);
    Event::assertDispatchedTimes(SpaceTreeChanged::class, 1);

    // The same again changes nothing, and tells nobody
    previewsChange($this->c['owner'], [$this->closedPage->cuid => true, $this->lesson->cuid => false])->assertOk();
    Event::assertDispatchedTimes(SpaceTreeChanged::class, 1);
});

test('the people who manage the spaces send it; the others change nothing', function (string $who, int $status) {
    $user = $who === 'visitor' ? null : ($who === 'insider' ? $this->insider : $this->c[explode(' ', $who)[0]]);
    $this->community->update(['moderator_permissions' => [KnowiiModeratorPermission::ManageSpaces->value => ! str_contains($who, 'without')]]);
    $this->staff->members()->syncWithoutDetaching($this->c['moderator']);
    $before = previewsNow();

    previewsChange($user, [$this->closed->cuid => true])->assertStatus($status);
    expect(previewsNow())->toHaveCount(count($before) + ($status === 200 ? 1 : 0));
})->with([['owner', 200], ['admin', 200], ['moderator', 200], ['moderator without "manage spaces"', 403], ['insider', 403], ['member', 403], ['outsider', 404], ['visitor', 401]]);

test('the action asks for the right before it writes, also before its log line', function () {
    Log::spy();
    expect(fn () => app(SetsFreePreviews::class)->setMany($this->insider, $this->community, ['pages' => [['cuid' => $this->closed->cuid, 'free_preview' => true]]]))->toThrow(AuthorizationException::class);
    Log::shouldNotHaveReceived('info');
    expect(previewsNow())->toHaveCount(3);
});

test('a page that the person cannot open and one that does not exist give the same answer with its place, and nothing is stored', function (string $case) {
    // The moderator manages the spaces and reads the pages space only
    $this->community->update(['moderator_permissions' => [KnowiiModeratorPermission::ManageSpaces->value => true]]);
    $group = $this->desk->accessGroups()->create(['community_id' => $this->community->id, 'name' => 'Desk']);
    $group->members()->attach($this->c['moderator']);
    // They own the other community, and read everything there
    $elsewhere = Page::factory()->inSpace(Space::factory()->create(['community_id' => Community::factory()->create(['owner_id' => $this->c['moderator']->id])->id, 'type' => $this->desk->type]))->create();
    $cuid = match ($case) {
        'closed' => $this->closed->cuid, 'free, in a closed space' => $this->lesson->cuid, 'of another community' => $elsewhere->cuid,
    };

    $queries = [];
    $answers = array_map(function (string $asked) use (&$queries): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $answer = previewsChange($this->c['moderator'], [$this->closedPage->cuid => true, $asked => false]);
        $queries[] = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$answer->status(), $answer->json()];
    }, [$cuid, 'aaaaaaaaaaaaaaaaaaaaaaaa']);

    expect($answers[0])->toBe($answers[1])
        ->and($answers[0][0])->toBe(422)
        ->and($answers[0][1]['errors'])->toBe(['pages.1' => ['You cannot open this page any more.']])
        ->and($queries[0])->toBe($queries[1])
        ->and(previewsNow())->toHaveCount(3);
    Event::assertNotDispatched(SpaceTreeChanged::class);
})->with(['closed', 'free, in a closed space', 'of another community']);

test('a page that somebody deletes between the read and the locks is refused with its place, and nothing is stored', function () {
    $isGone = false;
    DB::listen(function ($query) use (&$isGone): void {
        if (! $isGone && str_ends_with($query->sql, 'for share')) {
            $isGone = true;
            DB::table('pages')->where('id', $this->closedPage->id)->delete();
        }
    });

    previewsChange($this->c['owner'], [$this->closed->cuid => true, $this->closedPage->cuid => true])
        ->assertUnprocessable()->assertJsonPath('errors', ['pages.1' => ['You cannot open this page any more.']]);
    expect($isGone)->toBeTrue()->and(previewsNow())->toHaveCount(3);
});

// WARNING: aligned with free-previews.spec.tsx, where the window of the editor reads the same answer
test('the full answer about a lesson that is deleted is the one that the client reads', function () {
    $answers = json_decode((string) file_get_contents(base_path('tests/Fixtures/free-preview-answers.json')), true, flags: JSON_THROW_ON_ERROR);
    $deleted = $this->closedPage->cuid;
    $this->closedPage->delete();

    $answer = previewsChange($this->c['owner'], [$this->closed->cuid => true, $deleted => true]);

    expect($answer->assertUnprocessable()->getContent())->toBe(json_encode($answers['a lesson that is deleted']));
});

test('a page that cannot be free refuses the whole request, with its place', function (string $case, string $message) {
    if ($case !== 'a section') {
        $this->desk->update(['visibility' => KnowiiSpaceVisibility::from($case)]);
    }
    $page = $case === 'a section' ? $this->section : $this->closedPage;

    previewsChange($this->c['owner'], [$this->closed->cuid => true, $page->cuid => true, $this->lesson->cuid => false])
        ->assertUnprocessable()->assertJsonPath('message', $message)->assertJsonPath('errors', ['pages.1' => [$message]]);
    expect(previewsNow())->toBe([$this->lesson->title, $this->second->title, $this->page->title]);
    Event::assertNotDispatched(SpaceTreeChanged::class);
})->with([['members', 'Every member can open this page already.'], ['public', 'Every member can open this page already.'], ['a section', 'A section cannot be a free preview']]);

test('the limit of a space counts what the whole request leaves, and names the space', function () {
    $free = Page::factory()->inSpace($this->course)->count(Constants::MAX_FREE_PREVIEWS_PER_SPACE - 3)->create(['free_preview' => true]);
    // 19 are free: two more do not fit
    $message = 'Writing course can have 20 free previews, and this makes 21. Choose 1 fewer.';
    previewsChange($this->c['owner'], [$this->closedPage->cuid => true, $this->closed->cuid => true, $this->last->cuid => true])
        ->assertUnprocessable()->assertJsonPath('message', $message)->assertJsonPath('errors', ['pages' => [$message]]);
    expect(previewsNow())->toHaveCount(20);

    // They fit when another one goes in the same request, whatever the order
    previewsChange($this->c['owner'], [$this->closed->cuid => true, $this->last->cuid => true, $free[0]->cuid => false])->assertOk();
    expect(DB::table('pages')->where('space_id', $this->course->id)->where('free_preview', true)->count())->toBe(20);

    // The course is full. One page alone gets the words of the switch, and a page that is free already counts one time
    previewsChange($this->c['owner'], [$free[0]->cuid => true])->assertUnprocessable()->assertJsonPath('message', 'A space has at most 20 free previews. Take one away first.');
    previewsChange($this->c['owner'], [$this->closed->cuid => true, $free[1]->cuid => true, $this->closedPage->cuid => true])->assertOk();
});

test('the marks change neither the author nor the dates of the pages', function () {
    $rows = fn (): array => DB::table('pages')->orderBy('id')->get(['id', 'author_id', 'updated_at', 'created_at', 'title', 'position'])->all();
    $before = $rows();
    $this->travel(2)->hours();
    previewsChange($this->c['admin'], [$this->closed->cuid => true, $this->lesson->cuid => false])->assertOk();

    expect($rows())->toEqual($before);
});

test('a body of another shape is refused with its place', function (array $pages, string $place) {
    $answer = previewsSend($this->c['owner'], ['pages' => $pages])->assertStatus(400);
    expect(array_keys($answer->json('errors')))->toContain($place)
        ->and(previewsNow())->toHaveCount(3);
})->with([
    'no page' => [[], 'pages'],
    'a cuid without a mark' => [[['cuid' => 'aaaaaaaaaaaaaaaaaaaaaaaa']], 'pages.0.free_preview'],
    'a mark that is not true or false' => [[['cuid' => 'aaaaaaaaaaaaaaaaaaaaaaaa', 'free_preview' => 'yes']], 'pages.0.free_preview'],
    'a mark that is a number' => [[['cuid' => 'aaaaaaaaaaaaaaaaaaaaaaaa', 'free_preview' => 1]], 'pages.0.free_preview'],
    'a mark without a cuid' => [[['free_preview' => true]], 'pages.0.cuid'],
    'another field' => [[['cuid' => 'aaaaaaaaaaaaaaaaaaaaaaaa', 'free_preview' => true, 'title' => 'New']], 'pages.0'],
    'the same page two times' => [[['cuid' => 'aaaaaaaaaaaaaaaaaaaaaaaa', 'free_preview' => true], ['cuid' => 'aaaaaaaaaaaaaaaaaaaaaaaa', 'free_preview' => false]], 'pages.1.cuid'],
    'more than the steps of a program' => [array_map(static fn (int $number): array => ['cuid' => str_pad('a'.$number, 24, 'a'), 'free_preview' => true], range(1, Constants::MAX_STEPS_PER_PROGRAM + 1)), 'pages'],
]);

test('one request takes as many pages as a program has steps', function () {
    $pages = Page::factory()->inSpace($this->course)->count(Constants::MAX_STEPS_PER_PROGRAM)->create();
    previewsChange($this->c['owner'], $pages->mapWithKeys(static fn (Page $page): array => [$page->cuid => false])->all())
        ->assertOk()->assertJsonCount(Constants::MAX_STEPS_PER_PROGRAM, 'data');
});

test('the locks are in the order of every other change of a space, whatever the order of the request', function () {
    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        if (preg_match('/from "(\w+)".* for (share|key share|no key update|update)$/', $query->sql, $match) === 1) {
            $locks[] = $match[1].' '.$match[2].(str_contains($query->sql, 'order by "id" asc') ? ' by id' : '');
        }
    });
    previewsChange($this->c['owner'], [$this->closedPage->cuid => true, $this->closed->cuid => true])->assertOk();

    expect($locks)->toBe(['communities share', 'spaces update by id', 'pages update by id']);
});

test('the number of queries does not grow with the pages', function () {
    $count = function (array $changes): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        previewsChange($this->c['owner'], $changes)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $more = Page::factory()->inSpace($this->course)->count(10)->create();

    expect($count([...$more->mapWithKeys(static fn (Page $page): array => [$page->cuid => true])->all(), $this->lesson->cuid => false]))
        ->toBe($count([$this->closed->cuid => true, $this->second->cuid => false]));
});

test('a token sends it with communities:write, and not with pages:write', function () {
    foreach ([['communities:write'], ['pages:read', 'pages:write', 'communities:read']] as $index => $abilities) {
        newBrowser();
        Sanctum::actingAs($this->c['owner']->fresh(), $abilities);
        $path = ApiRoutes::path(ApiRoutes::COMMUNITY_FREE_PREVIEWS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]);
        expect($this->patchJson($path, ['pages' => [['cuid' => $this->closed->cuid, 'free_preview' => true]]])->status())->toBe($index === 0 ? 200 : 403);
    }
});
