<?php

use App\ApiRoutes;
use App\Models\Community;
use App\Models\LessonProgress;
use App\Models\Page;
use App\Models\ProgramMark;
use App\Models\Space;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
 * A person always takes their own mark back (#1881, ADR 0086, design 8 and 12, rule 18).
 */

beforeEach(function () {
    freePreviewSetUp($this);
});

function ownMarkPath(Community $community, string $cuid): string
{
    return ApiRoutes::path(ApiRoutes::COMMUNITY_OWN_MARK, [ApiRoutes::PARAM_COMMUNITY => $community->cuid, ApiRoutes::PARAM_PAGE => $cuid]);
}

function ownMark(User $user, Page $page): void
{
    LessonProgress::query()->create(['user_id' => $user->id, 'community_id' => $page->community_id, 'space_id' => $page->space_id, 'page_id' => $page->id, 'completed_at' => now()]);
}

test('a member takes their mark back, on a free lesson and on one that is closed again', function (bool $isClosed) {
    previewAsk($this->c['member'], 'PUT', previewPath($this->lesson, '/done'))->assertOk();
    previewAsk($this->c['member'], 'PUT', previewPath($this->lesson, '/done'))->assertOk();
    ownMark($this->insider, $this->lesson);
    if ($isClosed) {
        previewAsk($this->c['owner'], 'DELETE', previewMarkPath($this->lesson))->assertOk();
    }

    previewAsk($this->c['member'], 'DELETE', ownMarkPath($this->community, $this->lesson->cuid))->assertNoContent();
    expect(LessonProgress::query()->pluck('user_id')->all())->toBe([$this->insider->id]);
})->with([false, true]);

test('the mark on a page of a program goes the same way', function () {
    ProgramMark::query()->create(['user_id' => $this->c['member']->id, 'community_id' => $this->community->id, 'page_id' => $this->closedPage->id, 'marked_at' => now()]);
    previewAsk($this->c['member'], 'DELETE', ownMarkPath($this->community, $this->closedPage->cuid))->assertNoContent();
    expect(ProgramMark::query()->count())->toBe(0);
});

test('the answer is the same with a mark, without one, for a closed lesson, an unknown cuid and one of another community', function () {
    $elsewhere = Page::factory()->inSpace(Space::factory()->create(['type' => 'course']))->create();
    $elsewhere->community->users()->attach($this->c['member'], ['role' => 'member']);
    ownMark($this->c['member'], $elsewhere);
    $pageElsewhere = Page::factory()->inSpace(Space::factory()->create(['type' => 'pages', 'community_id' => $elsewhere->community_id]))->create();
    ProgramMark::query()->create(['user_id' => $this->c['member']->id, 'community_id' => $elsewhere->community_id, 'page_id' => $pageElsewhere->id, 'marked_at' => now()]);
    ProgramMark::query()->create(['user_id' => $this->insider->id, 'community_id' => $this->community->id, 'page_id' => $this->closedPage->id, 'marked_at' => now()]);
    ownMark($this->c['member'], $this->lesson);
    ownMark($this->insider, $this->closed);

    $answers = [];
    foreach ([$this->lesson->cuid, $this->lesson->cuid, $this->second->cuid, $this->closed->cuid, $elsewhere->cuid, $pageElsewhere->cuid, $this->closedPage->cuid, 'unknown', 'a%00b', '%2527'] as $cuid) {
        $answer = previewAsk($this->c['member'], 'DELETE', str_replace('CUID', $cuid, ownMarkPath($this->community, 'CUID')));
        $answers[] = [$answer->getStatusCode(), $answer->getContent()];
    }

    expect(array_unique($answers, SORT_REGULAR))->toBe([[204, '']])
        ->and(LessonProgress::query()->orderBy('page_id')->pluck('page_id')->all())->toEqualCanonicalizing([$this->closed->id, $elsewhere->id])
        ->and(ProgramMark::query()->pluck('page_id')->all())->toEqualCanonicalizing([$pageElsewhere->id, $this->closedPage->id])
        ->and(DB::table('lesson_progress')->where('user_id', $this->insider->id)->count())->toBe(1);
});
