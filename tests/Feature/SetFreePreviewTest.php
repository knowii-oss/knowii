<?php

use App\Constants;
use App\Contracts\Pages\SetsFreePreviews;
use App\Contracts\Spaces\UpdatesSpaces;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Spaces\SpaceTreeChanged;
use App\Exceptions\BusinessException;
use App\Models\Page;
use App\Models\Space;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

/*
 * The mark "Free preview" of a lesson (#1881, ADR 0086, design 4 and 6): who sets it, its limits, and what it leaves as it is.
 */

beforeEach(function () {
    freePreviewSetUp($this);
    Event::fake([SpaceTreeChanged::class]);
});

function previewIsFree(Page $page): bool
{
    return DB::table('pages')->where('id', $page->id)->value('free_preview') === true;
}

test('the people who manage the spaces and read this one set the mark and take it away; the others change nothing', function (string $who, bool $isAllowed) {
    $user = match ($who) {
        'a moderator with "manage spaces" in the group', 'a moderator with "manage spaces" outside the group', 'a moderator without "manage spaces" in the group' => $this->c['moderator'],
        'a member of the group' => $this->insider,
        default => $this->c[$who] ?? null,
    };
    $this->community->update(['moderator_permissions' => [KnowiiModeratorPermission::ManageSpaces->value => ! str_contains($who, 'without')]]);
    if (str_contains($who, 'in the group')) {
        $this->staff->members()->attach($user);
    }

    foreach ([['PUT', $this->closed, true], ['DELETE', $this->lesson, false]] as [$method, $page, $after]) {
        $answer = previewAsk($user, $method, previewMarkPath($page));
        if ($isAllowed) {
            $answer->assertOk()->assertJsonPath('data.cuid', $page->cuid)->assertJsonPath('data.free_preview', $after);
        } else {
            $answer->assertStatus(match ($who) {
                'visitor' => 401, 'outsider' => 404, default => 403,
            });
        }
        expect(previewIsFree($page))->toBe($isAllowed ? $after : ! $after);
    }
})->with([
    ['owner', true], ['admin', true], ['a moderator with "manage spaces" in the group', true],
    ['a moderator with "manage spaces" outside the group', false], ['a moderator without "manage spaces" in the group', false],
    ['a member of the group', false], ['member', false], ['outsider', false], ['visitor', false],
]);

test('the action asks for the right before it writes, also before its log line', function () {
    Log::spy();
    expect(fn () => app(SetsFreePreviews::class)->set($this->insider, $this->closed, true))->toThrow(AuthorizationException::class)
        ->and(previewIsFree($this->closed))->toBeFalse();
    Log::shouldNotHaveReceived('info');

    // The right on the spaces is not enough: the person reads this one too
    $this->community->update(['moderator_permissions' => [KnowiiModeratorPermission::ManageSpaces->value => true]]);
    $moderator = $this->c['moderator']->fresh();
    expect(fn () => app(SetsFreePreviews::class)->set($moderator, $this->closed->fresh(), true))->toThrow(AuthorizationException::class)
        ->and(previewIsFree($this->closed))->toBeFalse();
    $this->staff->members()->attach($moderator);
    app(SetsFreePreviews::class)->set($moderator->fresh(), $this->closed->fresh(), true);
    expect(previewIsFree($this->closed))->toBeTrue();
});

test('the create and the update of a page ignore the mark', function () {
    $pages = "/api/v1/communities/{$this->community->cuid}/spaces/{$this->course->cuid}/pages";
    $made = previewAsk($this->c['owner'], 'POST', $pages, ['title' => 'A new lesson', 'body' => 'Text', 'free_preview' => true])->assertCreated()->assertJsonPath('data.free_preview', false)->json('data.cuid');
    previewAsk($this->c['owner'], 'PATCH', $pages.'/'.$this->closed->cuid, ['title' => 'The outline', 'free_preview' => true])->assertOk();
    previewAsk($this->c['owner'], 'PATCH', $pages.'/'.$this->lesson->cuid, ['title' => 'The first lesson', 'free_preview' => false])->assertOk();

    expect(previewIsFree(Page::query()->where('cuid', $made)->sole()))->toBeFalse()
        ->and(previewIsFree($this->closed))->toBeFalse()
        ->and(previewIsFree($this->lesson))->toBeTrue()
        ->and((new Page)->isFillable('free_preview'))->toBeFalse();
});

test('a change sends one event, and a repeat changes nothing and sends none', function () {
    foreach ([['PUT', 1], ['PUT', 1], ['DELETE', 2], ['DELETE', 2]] as [$method, $events]) {
        previewAsk($this->c['owner'], $method, previewMarkPath($this->closed))->assertOk()->assertJsonPath('data.free_preview', $method === 'PUT');
        Event::assertDispatchedTimes(SpaceTreeChanged::class, $events);
    }
    // The stored mark decides, not the one that the caller read before
    $before = Page::query()->findOrFail($this->closed->id);
    app(SetsFreePreviews::class)->set($this->c['owner'], $before, true);
    app(SetsFreePreviews::class)->set($this->c['owner'], $before, true);
    Event::assertDispatchedTimes(SpaceTreeChanged::class, 3);
    Event::assertDispatched(SpaceTreeChanged::class, fn (SpaceTreeChanged $event): bool => $event->broadcastWith() === ['community_cuid' => $this->community->cuid]);
});

test('the mark is for a page of a space for access groups, in a shared community', function (string $case, string $message) {
    $page = $this->closed;
    match ($case) {
        'a lesson for the members' => $this->course->update(['visibility' => KnowiiSpaceVisibility::Members, 'show_locked' => false]),
        'a public lesson' => $this->course->update(['visibility' => KnowiiSpaceVisibility::Public, 'show_locked' => false]),
        'a page for the members' => (function () use (&$page) {
            $page = $this->closedPage;
            $this->desk->update(['visibility' => KnowiiSpaceVisibility::Members]);
        })(),
        'a personal community' => $this->community->update(['visibility' => KnowiiCommunityVisibility::Personal]),
        'a section' => $page = $this->section,
    };

    previewAsk($this->c['owner'], 'PUT', previewMarkPath($page))->assertUnprocessable()->assertJsonPath('message', $message);
    expect(previewIsFree($page))->toBeFalse();
    Event::assertNotDispatched(SpaceTreeChanged::class);
})->with([
    ['a lesson for the members', 'Every member can open this lesson already.'],
    ['a public lesson', 'Every member can open this lesson already.'],
    ['a page for the members', 'Every member can open this page already.'],
    ['a personal community', 'Every member can open this lesson already.'],
    ['a section', 'A section cannot be a free preview'],
]);

test('an unknown page and a page of another space give 404', function () {
    $elsewhere = str_replace($this->closed->cuid, $this->closedPage->cuid, previewMarkPath($this->closed));
    previewAsk($this->c['owner'], 'PUT', $elsewhere)->assertNotFound();
    previewAsk($this->c['owner'], 'PUT', str_replace($this->closed->cuid, 'unknown', previewMarkPath($this->closed)))->assertNotFound();
    expect(previewIsFree($this->closedPage))->toBeFalse();
});

test('a space has 20 free previews at most, and the ones of another space do not count', function () {
    Page::factory()->inSpace($this->course)->count(Constants::MAX_FREE_PREVIEWS_PER_SPACE - 3)->create(['free_preview' => true]);
    previewAsk($this->c['owner'], 'PUT', previewMarkPath($this->closed))->assertOk();
    previewAsk($this->c['owner'], 'PUT', previewMarkPath($this->last))->assertUnprocessable()->assertJsonPath('message', 'A space has at most 20 free previews. Take one away first.');
    // One that is free already stays free
    previewAsk($this->c['owner'], 'PUT', previewMarkPath($this->closed))->assertOk();
    previewAsk($this->c['owner'], 'PUT', previewMarkPath($this->closedPage))->assertOk();
    previewAsk($this->c['owner'], 'DELETE', previewMarkPath($this->lesson))->assertOk();
    previewAsk($this->c['owner'], 'PUT', previewMarkPath($this->last))->assertOk();
});

test('the mark changes neither the author nor the date of the lesson', function () {
    $row = fn (Page $page): array => (array) DB::table('pages')->where('id', $page->id)->first(['author_id', 'updated_at', 'created_at', 'title', 'position']);
    $before = [$row($this->closed), $row($this->lesson)];
    $this->travel(2)->hours();

    previewAsk($this->c['admin'], 'PUT', previewMarkPath($this->closed))->assertOk();
    expect($row($this->closed))->toBe($before[0]);
    previewAsk($this->c['admin'], 'DELETE', previewMarkPath($this->closed))->assertOk();
    expect($row($this->closed))->toBe($before[0]);
    app(UpdatesSpaces::class)->update($this->c['admin'], $this->course->fresh(), ['visibility' => 'members']);
    expect(previewIsFree($this->lesson))->toBeFalse()->and($row($this->lesson))->toBe($before[1]);
});

test('a space that leaves the access groups has no free preview, and none comes back', function (string $visibility) {
    $space = fn (): Space => Space::query()->findOrFail($this->course->id);
    app(UpdatesSpaces::class)->update($this->c['owner'], $space(), ['name' => 'Writing', 'visibility' => 'groups', 'access_groups' => [$this->staff->cuid]]);
    expect(previewIsFree($this->lesson))->toBeTrue();

    app(UpdatesSpaces::class)->update($this->c['owner'], $space(), ['visibility' => $visibility]);
    app(UpdatesSpaces::class)->update($this->c['owner'], $space(), ['visibility' => 'groups', 'access_groups' => [$this->staff->cuid]]);

    expect([previewIsFree($this->lesson), previewIsFree($this->second)])->toBe([false, false])
        // Another space keeps its own
        ->and(previewIsFree($this->page))->toBeTrue();
    previewAsk($this->c['member'], 'GET', previewPath($this->lesson))->assertNotFound();
})->with(['members', 'public']);

test('the marks go in the transaction of the visibility', function () {
    $outside = DB::transactionLevel();
    $level = null;
    DB::listen(function ($query) use (&$level) {
        if (str_starts_with($query->sql, 'update "pages" set "free_preview"')) {
            $level = DB::transactionLevel();
        }
    });
    app(UpdatesSpaces::class)->update($this->c['owner'], $this->course->fresh(), ['visibility' => 'members']);

    expect($level)->toBe($outside + 1);
});

test('a token sets the mark with communities:write, and not with pages:write', function (string $method) {
    foreach ([['communities:write'], ['pages:read', 'pages:write', 'communities:read']] as $index => $abilities) {
        newBrowser();
        Sanctum::actingAs($this->c['owner']->fresh(), $abilities);
        expect($this->json($method, previewMarkPath($this->closed))->status())->toBe($index === 0 ? 200 : 403);
    }
})->with(['PUT', 'DELETE']);

/**
 * Two people act at the same moment, each on a real connection to the database. The first one holds its transaction open; the
 * second one starts, and waits at a lock: it stops there after 300 ms when it is asked to, and else the first
 * one ends exactly then. So the second one read everything that comes before the lock as it was
 *
 * @param  Closure(): mixed  $first
 * @param  Closure(): mixed  $second
 * @return array{isStopped: bool, result: string|null}
 */
function previewAtTheSameMoment(Closure $first, Closure $second, string $waitsAt): array
{
    $default = (string) config('database.default');
    config(['database.connections.preview_second' => config('database.connections.'.$default)]);
    $other = DB::connection('preview_second');
    expect($other->selectOne('SELECT pg_backend_pid() AS pid')->pid)->not->toBe(DB::selectOne('SELECT pg_backend_pid() AS pid')->pid);

    $as = static function (string $connection, Closure $act): mixed {
        DB::setDefaultConnection($connection);
        try {
            return $act();
        } finally {
            DB::setDefaultConnection((string) config('database.default') === $connection ? $connection : 'pgsql');
        }
    };

    $isStopped = false;
    $result = null;
    DB::connection($default)->beginTransaction();
    try {
        $as($default, $first);

        // It waits for the first one
        $other->statement("SET lock_timeout = '300ms'");
        try {
            $as('preview_second', $second);
        } catch (QueryException $e) {
            $isStopped = $e->getCode() === '55P03';
        } finally {
            DB::setDefaultConnection($default);
        }
        // Never without an end: a wait at another lock is an error here
        $other->statement("SET lock_timeout = '10s'");

        // The same again, and the first one ends when the second one asks for that lock
        $isOver = false;
        $other->beforeExecuting(static function (string $query) use ($default, $waitsAt, &$isOver): void {
            if (! $isOver && preg_match($waitsAt, $query) === 1) {
                $isOver = true;
                DB::connection($default)->commit();
            }
        });
        try {
            $as('preview_second', $second);
        } catch (BusinessException $e) {
            $result = $e->getMessage();
        }
        expect($isOver)->toBeTrue('the second one asked for the lock');
    } finally {
        DB::setDefaultConnection($default);
        while (DB::connection($default)->transactionLevel() > 0) {
            DB::connection($default)->rollBack();
        }
        DB::purge('preview_second');
    }

    return ['isStopped' => $isStopped, 'result' => $result];
}

/**
 * Sets the mark, or changes who reads the course, with models that this connection reads
 */
function previewMarkNow(int $userId, int $pageId): void
{
    app(SetsFreePreviews::class)->set(User::query()->findOrFail($userId), Page::query()->findOrFail($pageId), true);
}

function previewOpenSpaceNow(int $userId, int $spaceId): void
{
    app(UpdatesSpaces::class)->update(User::query()->findOrFail($userId), Space::query()->findOrFail($spaceId), ['visibility' => 'members']);
}

test('two people act at the same moment: the second one waits, then sees what the first one did', function (string $case) {
    Queue::fake();
    withoutTestTransaction(function () use ($case): void {
        freePreviewSetUp($this);
        [$owner, $admin, $course] = [$this->c['owner']->id, $this->c['admin']->id, $this->course->id];
        if ($case === 'two marks, one place left') {
            Page::factory()->inSpace($this->course)->count(Constants::MAX_FREE_PREVIEWS_PER_SPACE - 3)->create(['free_preview' => true]);
        }
        $first = $case === 'the space opens, then a mark'
            ? fn () => previewOpenSpaceNow($owner, $course)
            : fn () => previewMarkNow($owner, $this->closed->id);
        $second = $case === 'a mark, then the space opens'
            ? fn () => previewOpenSpaceNow($admin, $course)
            : fn () => previewMarkNow($admin, $this->last->id);

        // Who reads a space is a right, so a mark and that change wait for each other at the community. Two marks wait at the space
        $outcome = previewAtTheSameMoment($first, $second, match ($case) {
            'the space opens, then a mark' => '/from "communities" .* for share$/',
            'a mark, then the space opens' => '/from "communities" .* for no key update$/',
            'two marks, one place left' => '/from "spaces" .* for update$/',
        });

        expect($outcome)->toBe(['isStopped' => true, 'result' => match ($case) {
            'the space opens, then a mark' => 'Every member can open this lesson already.',
            'a mark, then the space opens' => null,
            'two marks, one place left' => 'A space has at most 20 free previews. Take one away first.',
        }])->and(DB::table('pages')->where('space_id', $course)->where('free_preview', true)->count())->toBe($case === 'two marks, one place left' ? Constants::MAX_FREE_PREVIEWS_PER_SPACE : 0);
    });
})->with(['the space opens, then a mark', 'a mark, then the space opens', 'two marks, one place left']);

test('the write takes the locks in the order of the other changes of a space: the community, the space, the page', function () {
    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        if (preg_match('/from "(\w+)".* for (share|key share|no key update|update)$/', $query->sql, $match) === 1) {
            $locks[] = $match[1].' '.$match[2];
        }
    });
    app(SetsFreePreviews::class)->set($this->c['owner'], $this->closed, true);

    expect($locks)->toBe(['communities share', 'spaces update', 'pages update']);
});

test('the numbers of the free previews are for the people who manage the spaces', function () {
    $path = "/api/v1/communities/{$this->community->cuid}/spaces/{$this->course->cuid}";
    $open = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Discussion]);

    previewAsk($this->c['owner'], 'GET', $path)->assertOk()->assertJsonPath('data.free_previews_count', 2);
    previewAsk($this->insider, 'GET', $path)->assertOk()->assertJsonMissingPath('data.free_previews_count');
    $tree = previewAsk($this->c['admin'], 'GET', "/api/v1/communities/{$this->community->cuid}/space-groups")->assertOk()->json('data.*.spaces.*');
    expect(array_column($tree, 'free_previews_count', 'cuid'))->toEqual([$this->course->cuid => 2, $this->desk->cuid => 1, $open->cuid => 0]);

    // The answer of a new order has them too, with one query for all the spaces
    $reorder = "/api/v1/communities/{$this->community->cuid}/space-groups/{$this->group->cuid}/spaces/reorder";
    $spaces = previewAsk($this->c['owner'], 'POST', $reorder, ['space_cuids' => [$open->cuid, $this->desk->cuid, $this->course->cuid]])->assertOk()->json('data');
    expect(array_column($spaces, 'free_previews_count', 'cuid'))->toEqual([$open->cuid => 0, $this->desk->cuid => 1, $this->course->cuid => 2]);
});

test('the numbers of the free previews of the navigation cost one query, whatever the number of spaces', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        previewAsk($this->c['owner'], 'GET', "/api/v1/communities/{$this->community->cuid}/space-groups")->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $few = $count();
    Space::factory()->inGroup($this->group)->count(6)->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Groups]);

    expect($count())->toBe($few);
});

test('the mark is in the answers for the people who manage the pages, and in no other', function () {
    $pages = "/api/v1/communities/{$this->community->cuid}/spaces/{$this->course->cuid}/pages";

    expect(previewAsk($this->c['owner'], 'GET', $pages)->assertOk()->json('data.*.free_preview'))->toBe([false, true, false, true, false])
        ->and(previewAsk($this->insider, 'GET', $pages)->assertOk()->json('data.4'))->toHaveKey('title')->not->toHaveKey('free_preview')
        ->and(previewAsk($this->insider, 'GET', $pages.'/'.$this->lesson->cuid)->assertOk()->json('data'))->not->toHaveKey('free_preview');
});

test('the page of a lesson says who makes it a free preview: the people who can write the mark', function () {
    $can = fn (User $user): mixed => previewAsk($user, 'GET', previewUrl($this->lesson))->assertOk()->json('props.permissions');
    $moderator = $this->c['moderator'];
    $this->staff->members()->attach($moderator);

    expect($can($this->c['owner']))->toBe(['canManagePages' => true, 'canComment' => true, 'canModerateComments' => true, 'canManageFreePreview' => true])
        ->and($can($this->insider))->toBe(['canManagePages' => false, 'canComment' => true, 'canModerateComments' => false, 'canManageFreePreview' => false]);
    foreach ([true, false] as $managesSpaces) {
        $this->community->update(['moderator_permissions' => [KnowiiModeratorPermission::ManageSpaces->value => $managesSpaces]]);
        expect($can($moderator))->toHaveKey('canManageFreePreview', $managesSpaces);
    }
});
