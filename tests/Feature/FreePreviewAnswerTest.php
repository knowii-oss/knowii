<?php

use App\ApiRoutes;
use App\Enums\KnowiiCommunityVisibility;
use App\Models\Page;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
 * What a free lesson gives to a member who does not read its space (#1881, ADR 0086, design 5.1 and 5.2): the whole answer of
 * the page and of the API, and the answer of a page that is not free.
 */

beforeEach(function () {
    freePreviewSetUp($this);
    $this->withoutVite();
});

/**
 * The space of a free lesson, as a member without access gets it
 *
 * @return array<string, mixed>
 */
function previewSpaceOf(Space $space): array
{
    return $space->show_locked
        ? ['cuid' => $space->cuid, 'name' => $space->name, 'slug' => $space->slug, 'emoji' => $space->emoji, 'type' => $space->type->value, 'space_group_cuid' => $space->spaceGroup->cuid, 'locked' => true]
        : ['name' => $space->name, 'slug' => $space->slug, 'type' => $space->type->value, 'locked' => false];
}

/**
 * @return array{page: array<string, mixed>, materials: list<array<string, mixed>>}
 */
function previewLessonOf(Page $page): array
{
    $page->refresh();
    $owner = test()->c['owner']->fresh();
    $video = $page->video();

    return [
        'page' => [
            'cuid' => $page->cuid, 'slug' => $page->slug, 'title' => $page->title, 'type' => $page->space->type->value === 'course' ? 'lesson' : 'page',
            'body_html' => $page->body_html, 'video' => $video === null ? null : json_decode(json_encode($video), true),
            'author' => ['cuid' => $owner->cuid, 'name' => $owner->name, 'username' => $owner->username, 'avatar_url' => null],
            'created_at' => $page->created_at->toJSON(), 'updated_at' => $page->updated_at->toJSON(),
        ],
        'materials' => $page->is(test()->lesson) ? [
            ['cuid' => test()->file->cuid, 'kind' => 'file', 'title' => 'Three lines', 'url' => null, 'file_name' => 'three-lines.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 8, 'download_path' => '/'.previewPath($page, '/materials/'.test()->file->cuid.'/download')],
            ['cuid' => test()->link->cuid, 'kind' => 'link', 'title' => 'A letter', 'url' => 'https://example.com/letter', 'file_name' => null, 'mime_type' => null, 'size_bytes' => null, 'download_path' => null],
        ] : [],
    ];
}

/**
 * What no answer about a free lesson holds: a word of another lesson, section, file or description
 *
 * @return list<string>
 */
function previewSecrets(): array
{
    return [PREVIEW_SECRET, test()->closed->cuid, test()->closed->slug, test()->section->cuid, test()->last->cuid, test()->closedPage->cuid, test()->closed->quiz->cuid, ...array_map(static fn ($file): string => $file->cuid, array_values(test()->otherFiles))];
}

test('the API gives a free lesson with the fields of the design, and no other', function (string $which, bool $isLocked) {
    $page = $this->{$which};
    $page->space->update(['show_locked' => $isLocked]);
    $answer = previewAsk($this->c['member'], 'GET', previewPath($page))->assertOk();
    $lesson = previewLessonOf($page);

    expect($answer->json('data'))->toEqual([
        ...$lesson['page'], 'materials' => $lesson['materials'], 'has_quiz' => false, 'done' => false, 'space' => previewSpaceOf($page->space->refresh()),
    ]);
    foreach (previewSecrets() as $secret) {
        expect($answer->getContent())->not->toContain($secret);
    }
})->with([['lesson', true], ['lesson', false], ['page', true], ['page', false]]);

test('the page gives a free lesson with the props of the design, and no other', function (string $which, bool $isLocked) {
    $page = $this->{$which};
    $page->space->update(['show_locked' => $isLocked]);
    $answer = previewAsk($this->c['member'], 'GET', previewUrl($page))->assertOk();
    $shared = array_keys(previewAsk($this->c['member'], 'GET', route('dashboard'))->json('props') ?? []);
    $lesson = previewLessonOf($page);
    $props = $answer->json('props');

    expect($answer->json('component'))->toBe('SpacePages/Preview')
        ->and(array_values(array_diff(array_keys($props), $shared)))->toEqualCanonicalizing(['community', 'spaceGroups', 'page', 'materials', 'hasQuiz', 'done', 'space', 'program', 'inProgram'])
        ->and($props['page'])->toEqual($lesson['page'])
        ->and($props['materials'])->toEqual($lesson['materials'])
        ->and([$props['hasQuiz'], $props['done'], $props['program'], $props['inProgram']])->toBe([false, false, null, null])
        ->and($props['space'])->toEqual(previewSpaceOf($page->space->refresh()))
        ->and($answer->headers->get('X-Robots-Tag'))->toContain('noindex')
        ->and($answer->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
    foreach (previewSecrets() as $secret) {
        expect($answer->getContent())->not->toContain($secret);
    }
})->with([['lesson', true], ['lesson', false], ['page', true], ['page', false]]);

test('a person who reads the space gets the page of today for a free lesson', function (string $who) {
    $user = $who === 'insider' ? $this->insider : $this->c[$who];
    $answer = previewAsk($user, 'GET', previewUrl($this->lesson))->assertOk();
    expect($answer->json('component'))->toBe('SpacePages/Show')->and($answer->json('props.position'))->toBe(['current' => 1, 'total' => 4]);
    // The routes of a free lesson are for them too
    previewAsk($user, 'GET', previewPath($this->lesson))->assertOk()->assertJsonPath('data.title', $this->lesson->title);
})->with(['owner', 'admin', 'insider']);

test('a page that is not free answers as one that does not exist', function (string $place, bool $isLocked) {
    $space = $place === 'desk' ? $this->desk : $this->course;
    $space->update(['show_locked' => $isLocked]);
    $closed = ['course' => $this->closed, 'desk' => $this->closedPage, 'section' => $this->section][$place];
    $elsewhere = Page::factory()->inSpace(Space::factory()->create(['type' => $space->type]))->create();

    $ask = function (string $url): array {
        cache()->store()->flush();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $answer = previewAsk($this->c['member'], 'GET', $url);
        DB::disableQueryLog();
        $body = json_decode((string) $answer->getContent(), true);
        unset($body['url'], $body['props']['ziggy']);

        return [$answer->getStatusCode(), $body, count(DB::getQueryLog())];
    };
    $with = static fn (string $url, string $old, string $new): string => str_replace($old, $new, $url);

    // The first request of a member writes that they were here
    $ask(previewUrl($closed));
    $page = $ask(previewUrl($closed));
    expect($page)->toBe($ask($with(previewUrl($closed), $closed->slug, 'no-such-page')))->and($page[0])->toBe(403);

    foreach (['', '/materials/'.$this->file->cuid.'/download'] as $rest) {
        $api = $ask(previewPath($closed, $rest));
        expect($api)->toBe($ask($with(previewPath($closed, $rest), $closed->cuid, 'nosuchpage')))
            ->and($api)->toBe($ask($with(previewPath($closed, $rest), $closed->cuid, $elsewhere->cuid)))
            ->and($api[0])->toBe(404);
    }
})->with([['course', true], ['course', false], ['desk', true], ['desk', false], ['section', true]]);

test('a lesson is closed at the next request when the mark goes, and the member keeps what they marked', function () {
    previewAsk($this->c['member'], 'PUT', previewPath($this->lesson, '/done'))->assertOk()->assertJsonPath('data', ['done' => true]);
    previewAsk($this->c['member'], 'GET', previewPath($this->lesson))->assertOk()->assertJsonPath('data.done', true);
    previewAsk($this->c['owner'], 'DELETE', previewMarkPath($this->lesson))->assertOk();

    previewAsk($this->c['member'], 'GET', previewUrl($this->lesson))->assertForbidden();
    previewAsk($this->c['member'], 'GET', previewPath($this->lesson))->assertNotFound();
    previewAsk($this->c['member'], 'PUT', previewPath($this->lesson, '/done'))->assertNotFound();
    previewAsk($this->c['member'], 'GET', previewPath($this->lesson, '/materials/'.$this->file->cuid.'/download'))->assertNotFound();

    // With the access, what was done counts
    $this->staff->members()->attach($this->c['member']);
    expect(previewAsk($this->c['member'], 'GET', previewUrl($this->lesson))->assertOk()->json('props.progress.done'))->toBeTrue();
});

test('"done" is the own mark of the reader on this lesson', function () {
    $done = fn (Page $page): array => [
        previewAsk($this->c['member'], 'GET', previewPath($page))->assertOk()->json('data.done'),
        previewAsk($this->c['member'], 'GET', previewUrl($page))->assertOk()->json('props.done'),
    ];
    previewAsk($this->insider, 'PUT', previewPath($this->lesson, '/done'))->assertOk();
    previewAsk($this->c['member'], 'PUT', previewPath($this->second, '/done'))->assertOk();

    expect($done($this->lesson))->toBe([false, false])->and($done($this->second))->toBe([true, true]);
});

test('only a lesson has a mark of its own', function () {
    previewAsk($this->c['member'], 'PUT', previewPath($this->page, '/done'))->assertUnprocessable();
    expect(DB::table('lesson_progress')->count())->toBe(0);
});

test('the list gives the free lessons of the community, by page, and of one space', function () {
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_FREE_PREVIEWS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]);
    $item = static fn (Page $page): array => ['cuid' => $page->cuid, 'slug' => $page->slug, 'title' => $page->title, 'type' => $page->space->type->value === 'course' ? 'lesson' : 'page', 'space' => previewSpaceOf($page->space)];

    $all = previewAsk($this->c['member'], 'GET', $path)->assertOk();
    expect($all->json('data'))->toEqual([$item($this->lesson), $item($this->second), $item($this->page)])
        ->and($all->json('metadata.pagination.totalCount'))->toBe(3);
    foreach (previewSecrets() as $secret) {
        expect($all->getContent())->not->toContain($secret);
    }
    expect(previewAsk($this->c['member'], 'GET', $path.'?limit=1&offset=1')->json('data.*.cuid'))->toBe([$this->second->cuid])
        ->and(previewAsk($this->c['member'], 'GET', $path.'?space='.$this->course->cuid)->json('data.*.cuid'))->toBe([$this->lesson->cuid, $this->second->cuid]);

    // A closed space without a free lesson, one of another community and an unknown one: the same empty list
    Page::query()->toBase()->where('space_id', $this->desk->id)->update(['free_preview' => false]);
    $elsewhere = Space::factory()->create();
    $answers = array_map(fn (string $cuid): string => (string) previewAsk($this->c['member'], 'GET', $path.'?space='.$cuid)->assertOk()->getContent(), [$this->desk->cuid, $elsewhere->cuid, 'unknown', '%FF', 'a%00b']);
    expect(array_unique($answers))->toHaveCount(1)->and($answers[0])->toContain('"data":[]');
});

test('a free lesson has one address: the one of its own community and of its own space', function () {
    $elsewhere = communityWithMembers()['community'];
    $elsewhere->users()->attach($this->c['member'], ['role' => 'member']);
    $group = SpaceGroup::factory()->create(['community_id' => $elsewhere->id]);
    $far = Page::factory()->inSpace(Space::factory()->inGroup($group)->create(['type' => 'course', 'visibility' => 'groups']))->create(['title' => 'A far lesson', 'free_preview' => true]);
    $list = ApiRoutes::path(ApiRoutes::COMMUNITY_FREE_PREVIEWS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]);

    previewAsk($this->c['member'], 'GET', previewPath($far))->assertOk();
    previewAsk($this->c['member'], 'GET', str_replace($elsewhere->cuid, $this->community->cuid, previewPath($far)))->assertNotFound();
    expect(previewAsk($this->c['member'], 'GET', $list)->assertOk()->json('data.*.cuid'))->toBe([$this->lesson->cuid, $this->second->cuid, $this->page->cuid]);

    foreach ([$this->page, $far] as $page) {
        previewAsk($this->c['member'], 'GET', previewUrl($page))->assertOk();
        $here = route('pages.show', ['communitySlug' => $this->community->slug, 'spaceSlug' => $this->course->slug, 'pageSlug' => $page->slug]);
        expect(previewAsk($this->c['member'], 'GET', $here)->assertForbidden()->getContent())->not->toContain($page->title);
    }
});

test('no cache keeps an answer of the API about a free lesson', function () {
    $list = ApiRoutes::path(ApiRoutes::COMMUNITY_FREE_PREVIEWS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]);
    foreach ([$list, previewPath($this->lesson)] as $path) {
        expect(previewAsk($this->c['member'], 'GET', $path)->assertOk()->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
    }
});

test('the queries of the list do not grow with the free lessons', function () {
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_FREE_PREVIEWS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]).'?limit=100';
    $count = function () use ($path): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        previewAsk($this->c['member'], 'GET', $path)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $few = $count();
    foreach ([true, false] as $isLocked) {
        $space = Space::factory()->inGroup($this->group)->create(['type' => 'course', 'visibility' => 'groups', 'show_locked' => $isLocked]);
        Page::factory()->inSpace($space)->count(8)->create(['free_preview' => true]);
    }

    expect($count())->toBe($few);
});

test('a personal community has no free preview', function () {
    $this->community->update(['visibility' => KnowiiCommunityVisibility::Personal]);
    previewAsk($this->c['member'], 'GET', previewPath($this->lesson))->assertNotFound();
    expect(User::query()->findOrFail($this->c['member']->id)->belongsToCommunity($this->community))->toBeTrue();
});
