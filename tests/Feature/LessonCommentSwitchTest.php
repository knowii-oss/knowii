<?php

use App\ApiRoutes;
use App\Contracts\Comments\CreatesComments;
use App\Enums\KnowiiSpaceType;
use App\Events\Spaces\SpaceContentChanged;
use App\Exceptions\BusinessException;
use App\Models\Comment;
use App\Models\Page;
use App\Models\Space;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * The two switches of the comments (#1440, ADR 0097): the one of a course or a pages space (`comments_enabled`), and the one of a
 * lesson or a page (`comments_closed`). The comments are on when both say so. Off: nobody adds one, and the ones that are there
 * stay readable.
 */

beforeEach(function () {
    Event::fake([SpaceContentChanged::class]);
    lessonCommentsSetUp($this);
});

function commentSwitchPath(Page $page): string
{
    return ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_PAGE_COMMENTS_CLOSED, [ApiRoutes::PARAM_COMMUNITY => $page->community->cuid, ApiRoutes::PARAM_SPACE => $page->space->cuid, ApiRoutes::PARAM_PAGE => $page->cuid]);
}

function commentSpacePath(?Space $space = null): string
{
    $community = [ApiRoutes::PARAM_COMMUNITY => test()->c['community']->cuid];

    return $space === null ? ApiRoutes::path(ApiRoutes::COMMUNITY_SPACES, $community) : ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE, [...$community, ApiRoutes::PARAM_SPACE => $space->cuid]);
}

test('the comments are on when the course and the lesson both say so', function (bool $course, bool $isClosed, ?string $offBy) {
    $comment = lessonComment($this->c['member'], $this->lesson, 'From before');
    $this->spaces['course']->update(['comments_enabled' => $course]);
    DB::table('pages')->where('id', $this->lesson->id)->update(['comments_closed' => $isClosed]);
    $isOn = $offBy === null;

    foreach (['member', 'owner'] as $reader) {
        $props = previewAsk($this->c[$reader], 'GET', previewUrl($this->lesson))->assertOk()->json('props');
        // The old comments stay readable
        expect($props['comments'])->toMatchArray(['state' => 'open', 'off_by' => $offBy, 'count' => 1])
            ->and($props['comments']['items'])->toHaveCount(1)
            ->and($props['permissions']['canComment'])->toBe($isOn);
    }
    previewAsk($this->c['member'], 'GET', lessonCommentsPath($this->lesson))->assertOk()->assertJsonPath('metadata.totalCount', 1);
    foreach (['member', 'owner'] as $writer) {
        $new = previewAsk($this->c[$writer], 'POST', lessonCommentsPath($this->lesson), ['body' => 'New']);
        $reply = previewAsk($this->c[$writer], 'POST', lessonCommentsPath($this->lesson), ['body' => 'New', 'parent_cuid' => $comment->cuid]);
        $reaction = previewAsk($this->c[$writer], 'POST', lessonCommentsPath($this->lesson, $comment, '/reactions'), ['emoji' => '👍']);
        expect([$new->status(), $reply->status(), $reaction->status()])->toBe($isOn ? [201, 201, 200] : [422, 422, 422]);
        if (! $isOn) {
            $new->assertJsonPath('message', 'Comments are off here.');
        }
    }
    // The author changes and deletes their comment in each case
    previewAsk($this->c['member'], 'PATCH', lessonCommentsPath($this->lesson, $comment), ['body' => 'Changed'])->assertOk();
    expect(previewAsk($this->c['member'], 'DELETE', lessonCommentsPath($this->lesson, $comment))->status())->toBe($isOn ? 200 : 204);
})->with([
    'both on' => [true, false, null],
    'the course off' => [false, false, 'space'],
    'the lesson off' => [true, true, 'lesson'],
    'both off' => [false, true, 'space'],
]);

test('comments that are off and empty are nothing for a member, and a line for the team', function () {
    $this->spaces['course']->update(['comments_enabled' => false]);

    expect(previewAsk($this->c['member'], 'GET', previewUrl($this->lesson))->json('props.comments'))->toBeNull()
        ->and(previewAsk($this->c['moderator'], 'GET', previewUrl($this->lesson))->json('props.comments'))->toMatchArray(['off_by' => 'space', 'count' => 0]);
});

test('a comment that arrives while the switch goes off is refused inside the write', function () {
    $user = User::query()->findOrFail($this->c['member']->id);
    $page = Page::query()->with('space.community')->findOrFail($this->lesson->id);
    // The page as it was read before the change
    DB::table('pages')->where('id', $page->id)->update(['comments_closed' => true]);

    expect(fn () => app(CreatesComments::class)->create($user, $page, ['body' => 'Late']))->toThrow(BusinessException::class, 'Comments are off here.')
        ->and(Comment::query()->count())->toBe(0);
});

test('the people who manage the lessons turn the comments of one lesson off and on, and a repeat changes nothing', function (string $who, bool $isAllowed) {
    DB::table('pages')->where('id', $this->lesson->id)->update(['updated_at' => now()->subYear()]);
    $before = $this->lesson->fresh()->only(['author_id', 'updated_at']);

    foreach ([['PUT', true], ['PUT', true], ['DELETE', false], ['DELETE', false]] as [$method, $isClosed]) {
        $answer = previewAsk($this->c[$who], $method, commentSwitchPath($this->lesson));
        expect($answer->status())->toBe($isAllowed ? 200 : 403)
            ->and((bool) $this->lesson->fresh()->comments_closed)->toBe($isAllowed && $isClosed);
        if ($isAllowed) {
            $answer->assertJsonPath('data.comments_closed', $isClosed)->assertJsonPath('data.comments.off_by', $isClosed ? 'lesson' : null);
        }
    }

    // One live update for each change, and the date of the lesson stays
    expect($this->lesson->fresh()->only(['author_id', 'updated_at']))->toEqual($before);
    Event::assertDispatchedTimes(SpaceContentChanged::class, $isAllowed ? 2 : 0);
})->with(['the owner' => ['owner', true], 'an admin' => ['admin', true], 'a moderator' => ['moderator', true], 'a member' => ['member', false]]);

test('a section has no switch, and a lesson of another space is not found', function () {
    previewAsk($this->c['owner'], 'PUT', commentSwitchPath($this->section))->assertStatus(422);
    previewAsk($this->c['owner'], 'PUT', str_replace($this->spaces['course']->cuid, $this->spaces['pages']->cuid, commentSwitchPath($this->lesson)))->assertNotFound();
    previewAsk(null, 'PUT', commentSwitchPath($this->lesson))->assertUnauthorized();
    previewAsk($this->c['outsider'], 'PUT', commentSwitchPath($this->lesson))->assertNotFound();
});

test('a new course starts with its comments on and a new pages space with them off, unless the request says it', function (string $type, ?bool $asked, bool $expected) {
    $answer = previewAsk($this->c['owner'], 'POST', commentSpacePath(), ['name' => 'New space', 'type' => $type, 'visibility' => 'members', 'posting_policy' => 'moderators', 'space_group_cuid' => $this->group->cuid, ...($asked === null ? [] : ['comments_enabled' => $asked])])->assertCreated();

    expect($answer->json('data.comments_enabled'))->toBe($expected)
        ->and(Space::query()->where('cuid', $answer->json('data.cuid'))->value('comments_enabled'))->toBe($expected);
})->with([['course', null, true], ['course', false, false], ['pages', null, false], ['pages', true, true]]);

test('the managers of the spaces change the switch of a course and of a pages space, and no other type has one', function () {
    previewAsk($this->c['owner'], 'PATCH', commentSpacePath($this->spaces['course']), ['comments_enabled' => false])->assertOk()->assertJsonPath('data.comments_enabled', false);
    // Another change leaves it as it is
    previewAsk($this->c['owner'], 'PATCH', commentSpacePath($this->spaces['course']), ['name' => 'Writing'])->assertOk()->assertJsonPath('data.comments_enabled', false);
    previewAsk($this->c['member'], 'PATCH', commentSpacePath($this->spaces['course']), ['comments_enabled' => true])->assertForbidden();
    expect($this->spaces['course']->fresh()->comments_enabled)->toBeFalse();

    foreach ([KnowiiSpaceType::Discussion, KnowiiSpaceType::Chat, KnowiiSpaceType::Events, KnowiiSpaceType::Resources] as $type) {
        $space = Space::factory()->inGroup($this->group)->create(['type' => $type]);
        previewAsk($this->c['owner'], 'PATCH', commentSpacePath($space), ['comments_enabled' => true])->assertStatus(400)->assertJsonPath('errors.comments_enabled.0', 'Only a course and a pages space have this choice');
        previewAsk($this->c['owner'], 'POST', commentSpacePath(), ['name' => 'New space', 'type' => $type->value, 'visibility' => 'members', 'posting_policy' => 'members', 'space_group_cuid' => $this->group->cuid, 'comments_enabled' => true])->assertStatus(400);
        expect($space->fresh()->comments_enabled)->toBeFalse()
            ->and(previewAsk($this->c['owner'], 'GET', commentSpacePath($space))->json('data'))->not->toHaveKey('comments_enabled');
    }
});

test('the switches are in the answers for the people who use them, and in no other', function () {
    DB::table('communities')->where('id', $this->c['community']->id)->update(['moderator_permissions' => json_encode(['manage_spaces' => false])]);
    $space = fn (string $who): array => previewAsk($this->c[$who], 'GET', previewUrl($this->lesson))->assertOk()->json('props');

    // A moderator who does not manage the spaces manages the lessons: the menu of a lesson needs both
    foreach (['owner', 'moderator'] as $who) {
        expect($space($who)['space'])->toHaveKey('comments_enabled', true)->and($space($who)['page'])->toHaveKey('comments_closed', false);
    }
    expect($space('member')['space'])->not->toHaveKey('comments_enabled')->and($space('member')['page'])->not->toHaveKey('comments_closed');
});
