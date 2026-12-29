<?php

use App\ApiRoutes;
use App\Contracts\Comments\DeletesComments;
use App\Contracts\Pages\SetsCommentsClosed;
use App\Contracts\Users\DeletesAccounts;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Spaces\SpaceContentChanged;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\AccessGroup;
use App\Models\Comment;
use App\Models\Page;
use App\Models\Space;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/*
 * The comments of the lessons and of the pages that wait for an answer (#1440, ADR 0097, LessonQuestions): the rule, line by
 * line, the two groups and their order, "All", "No answer needed", the number of the navigation, and who gets what: the people
 * who manage the pages of a space (SpacePolicy::managePages), the threads of these spaces only.
 */

beforeEach(function () {
    Event::fake([SpaceTreeChanged::class, SpaceContentChanged::class]);
    // Whole seconds, as the database keeps them. Each comment takes a minute
    $this->travelTo(now()->startOfSecond()->subDay());
    lessonCommentsSetUp($this);
    $this->ada = User::factory()->withUserProfile()->create(['name' => 'Ada']);
    $this->c['community']->users()->attach($this->ada, ['role' => KnowiiCommunityMemberRole::Member]);
});

/**
 * A comment, a minute after the one before
 */
function lclWrite(User $author, Page $page, string $body, ?Comment $thread = null): Comment
{
    test()->travel(1)->minutes();

    return lessonComment($author, $page, $body, $thread);
}

function lclPath(?Comment $settled = null): string
{
    return ApiRoutes::path($settled === null ? ApiRoutes::COMMUNITY_LESSON_COMMENTS : ApiRoutes::COMMUNITY_LESSON_COMMENT_SETTLED, array_filter([
        ApiRoutes::PARAM_COMMUNITY => test()->c['community']->cuid,
        ApiRoutes::PARAM_COMMENT => $settled?->cuid,
    ]));
}

/**
 * The page of the application, or another page of the community
 *
 * @param  array<string, string>  $query
 */
function lclPage(User $reader, array $query = [], string $route = 'lesson-comments.index'): TestResponse
{
    return previewAsk($reader, 'GET', route($route, ['communitySlug' => test()->c['community']->slug, ...$query]));
}

/**
 * The first comments of a list, on the API and on the page, which must agree
 *
 * @param  array<string, string>  $query
 * @return list<string>
 */
function lclList(User $reader, array $query = []): array
{
    $api = previewAsk($reader, 'GET', lclPath().'?'.http_build_query(['limit' => 100, ...$query]))->assertOk()->json('data.*.comment.body');
    // The page never sends the Markdown of somebody else
    $page = array_map(static fn (string $html): string => trim(strip_tags($html)), lclPage($reader, $query)->assertOk()->json('props.questions.*.comment.body_html'));
    expect($page)->toBe(array_slice($api, 0, 20));

    return $api;
}

/**
 * The number of the navigation, on another page of the community. Null: no entry
 */
function lclCount(User $reader): ?int
{
    $community = lclPage($reader, [], 'members.index')->assertOk()->json('props.community');
    expect(array_key_exists('lesson_comments_waiting', $community))->toBe(isset($community['lesson_comments_waiting']));

    return $community['lesson_comments_waiting'] ?? null;
}

function lclSettle(User $reader, Comment $thread, array $input = []): TestResponse
{
    return previewAsk($reader, 'PUT', lclPath($thread), $input);
}

/**
 * A course for one access group, which the moderator and the members are not in
 */
function lclGroupCourse(): Page
{
    $space = Space::factory()->inGroup(test()->group)->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Groups, 'name' => 'Gold course']);
    test()->gold = AccessGroup::query()->create(['community_id' => test()->c['community']->id, 'name' => 'Gold']);
    $space->accessGroups()->attach(test()->gold);

    return Page::factory()->inSpace($space)->create(['author_id' => test()->c['admin']->id]);
}

// The rule
// ---------------------------------------------------------------------------------------------------------------------

test('a thread waits while the person who started it has the last word', function () {
    $moderator = $this->c['moderator'];
    $question = lclWrite($this->c['member'], $this->lesson, 'Is it long enough?');
    expect(lclList($moderator))->toBe(['Is it long enough?']);

    // More words of the same person, before any answer
    lclWrite($this->c['member'], $this->lesson, 'I mean the title', $question);
    expect(lclList($moderator))->toBe(['Is it long enough?']);

    $answer = lclWrite($this->c['admin'], $this->lesson, 'It is', $question);
    expect(lclList($moderator))->toBe([]);

    $more = lclWrite($this->c['member'], $this->lesson, 'And this one?', $question);
    expect(lclList($moderator))->toBe(['Is it long enough?']);

    // A deleted comment counts for nothing
    app(DeletesComments::class)->delete($this->c['member'], $more);
    expect(lclList($moderator))->toBe([]);
    app(DeletesComments::class)->delete($this->c['admin'], $answer);
    expect(lclList($moderator))->toBe(['Is it long enough?']);
});

test('the answer of another member takes a thread out of the list, and "All" says who answered', function () {
    $byMember = lclWrite($this->c['member'], $this->lesson, 'Answered by Ada');
    lclWrite($this->ada, $this->lesson, 'I do it so', $byMember);
    $byTeam = lclWrite($this->c['member'], $this->lesson, 'Answered by the team');
    lclWrite($this->c['moderator'], $this->lesson, 'We do it so', $byTeam);

    expect(lclList($this->c['admin']))->toBe([]);
    $all = previewAsk($this->c['admin'], 'GET', lclPath().'?view=all')->assertOk();
    expect($all->json('data.*.comment.body'))->toBe(['Answered by the team', 'Answered by Ada'])
        ->and($all->json('data.*.answered_by_team'))->toBe([true, false])
        ->and($all->json('data.*.replies_count'))->toBe([1, 1])
        ->and($all->json('data.*.waiting'))->toBe([false, false]);
});

test('a comment of the team is no question', function (string $who) {
    lclWrite($this->c[$who], $this->lesson, 'Write here what you found');

    expect(lclList($this->c['admin']))->toBe([])->and(lclList($this->c['admin'], ['view' => 'all']))->toBe([])->and(lclCount($this->c['admin']))->toBe(0);
})->with(['owner', 'admin', 'moderator']);

test('a deleted comment and a deleted account do not wait', function () {
    $deleted = lclWrite($this->c['member'], $this->lesson, 'Deleted');
    lclWrite($this->ada, $this->lesson, 'A reply keeps its marker', $deleted);
    app(DeletesComments::class)->delete($this->c['member'], $deleted);
    lclWrite($this->ada, $this->lesson, 'Without an account');
    app(DeletesAccounts::class)->delete(User::query()->findOrFail($this->ada->id), ['delete_content' => false]);

    expect(lclList($this->c['admin']))->toBe([])
        ->and(lclList($this->c['admin'], ['view' => 'all']))->toBe(['Without an account'])
        ->and(previewAsk($this->c['admin'], 'GET', lclPath().'?view=all')->json('data.0.comment.author'))->toBeNull();
});

test('nothing waits while the comments of the page or of its space are off, and "All" keeps it', function () {
    lclWrite($this->c['member'], $this->lesson, 'In the course');
    lclWrite($this->c['member'], $this->page, 'In the handbook');
    app(SetsCommentsClosed::class)->set($this->c['admin'], $this->lesson, true);

    expect(lclList($this->c['admin']))->toBe(['In the handbook'])->and(lclCount($this->c['admin']))->toBe(1);

    $this->spaces['pages']->update(['comments_enabled' => false]);
    expect(lclList($this->c['admin']))->toBe([])
        ->and(lclCount($this->c['admin']))->toBe(0)
        ->and(lclList($this->c['admin'], ['view' => 'all']))->toBe(['In the handbook', 'In the course'])
        ->and(previewAsk($this->c['admin'], 'GET', lclPath().'?view=all')->json('data.*.can_reply'))->toBe([false, false]);
});

// The order
// ---------------------------------------------------------------------------------------------------------------------

test('the threads without an answer of the team come first, then the ones whose author wrote again, the longest waiting first', function () {
    $thanked = lclWrite($this->c['member'], $this->lesson, 'Thanked');
    $asked = lclWrite($this->ada, $this->lesson, 'Asked again');
    $old = lclWrite($this->ada, $this->lesson, 'Old question');
    lclWrite($this->c['admin'], $this->lesson, 'So', $thanked);
    lclWrite($this->c['admin'], $this->lesson, 'So', $asked);
    lclWrite($this->ada, $this->lesson, 'But why?', $asked);
    lclWrite($this->c['member'], $this->page, 'New question');
    lclWrite($this->c['member'], $this->lesson, 'Thank you', $thanked);
    // Another member answered, and nobody of the team
    lclWrite($this->c['member'], $this->lesson, 'Try it', $old);
    lclWrite($this->ada, $this->lesson, 'It does not work', $old);

    expect(lclList($this->c['moderator']))->toBe(['Old question', 'New question', 'Asked again', 'Thanked'])
        ->and(lclList($this->c['moderator'], ['view' => 'all']))->toBe(['Old question', 'Thanked', 'New question', 'Asked again'])
        // The number holds both groups
        ->and(lclCount($this->c['moderator']))->toBe(4);

    $lines = previewAsk($this->c['moderator'], 'GET', lclPath())->assertOk();
    expect($lines->json('data.*.answered_by_team'))->toBe([false, false, true, true])
        ->and($lines->json('data.*.last_words.body'))->toBe(['It does not work', null, 'But why?', 'Thank you'])
        ->and($lines->json('metadata.pagination.totalCount'))->toBe(4);
});

test('a line holds the comment, its page and its space, and no other data of them', function () {
    $question = lclWrite($this->c['member'], $this->lesson, 'Is **this** enough?');

    $line = previewAsk($this->c['moderator'], 'GET', lclPath())->assertOk()->json('data.0');

    expect(array_keys($line))->toBe(['comment', 'page', 'space', 'replies_count', 'last_words', 'answered_by_team', 'settled', 'waiting', 'can_reply'])
        ->and($line['comment']['cuid'])->toBe($question->cuid)
        ->and($line['comment']['author']['name'])->toBe($this->c['member']->name)
        ->and($line['comment'])->not->toHaveKey('settled_at')
        ->and($line['page'])->toBe(['cuid' => $this->lesson->cuid, 'slug' => $this->lesson->slug, 'title' => 'Write a title'])
        ->and($line['space'])->toBe(['cuid' => $this->spaces['course']->cuid, 'slug' => $this->spaces['course']->slug, 'name' => 'Writing course', 'emoji' => $this->spaces['course']->emoji ?? ''])
        ->and([$line['waiting'], $line['settled'], $line['can_reply']])->toBe([true, false, true]);
    // The page gives the HTML only
    $onPage = lclPage($this->c['moderator'])->assertOk()->json('props.questions.0.comment');
    expect($onPage['body'])->toBeNull()->and($onPage['body_html'])->toContain('<strong>this</strong>');
});

test('the list comes 20 threads at a time, and one course at a time', function () {
    foreach (range(1, 21) as $number) {
        lclWrite($this->c['member'], $this->lesson, 'Question '.$number);
    }
    lclWrite($this->c['member'], $this->page, 'In the handbook');

    $first = lclPage($this->c['admin'])->assertOk();
    expect($first->json('component'))->toBe('LessonComments/Index')
        ->and($first->json('props.questions'))->toHaveCount(20)
        ->and($first->json('props.nextOffset'))->toBe(20)
        ->and($first->json('props.view'))->toBe('waiting')
        ->and($first->json('props.space'))->toBeNull()
        ->and($first->json('props.spaces.*.name'))->toBe(['Writing course', 'Handbook', 'Open course'])
        ->and($first->json('props.community.lesson_comments_waiting'))->toBe(22)
        ->and(previewAsk($this->c['admin'], 'GET', lclPath().'?limit=20&offset=20')->json('data.*.comment.body'))->toBe(['Question 21', 'In the handbook']);

    $handbook = ['space' => $this->spaces['pages']->cuid];
    expect(lclList($this->c['admin'], $handbook))->toBe(['In the handbook'])
        ->and(lclPage($this->c['admin'], $handbook)->json('props.space'))->toBe($this->spaces['pages']->cuid)
        // The number of the navigation does not follow the filter
        ->and(lclPage($this->c['admin'], $handbook)->json('props.community.lesson_comments_waiting'))->toBe(22);
    previewAsk($this->c['admin'], 'GET', lclPath().'?view=other')->assertStatus(400);
});

test('one more comment of its author does not send a thread to the end of "They wrote again"', function () {
    $first = lclWrite($this->ada, $this->lesson, 'First');
    $second = lclWrite($this->c['member'], $this->lesson, 'Second');
    foreach ([$first, $second] as $thread) {
        lclWrite($this->c['admin'], $this->lesson, 'So', $thread);
    }
    lclWrite($this->ada, $this->lesson, 'But why?', $first);
    lclWrite($this->c['member'], $this->lesson, 'And how?', $second);
    lclWrite($this->ada, $this->lesson, 'Does somebody know?', $first);

    expect(lclList($this->c['admin']))->toBe(['First', 'Second']);
});

test('the filter names the spaces where the comments are on or where some are', function () {
    $this->spaces['pages']->update(['comments_enabled' => false]);
    expect(lclPage($this->c['admin'])->json('props.spaces.*.name'))->toBe(['Writing course', 'Open course']);
});

// Who gets what
// ---------------------------------------------------------------------------------------------------------------------

test('the list is for the people who manage the pages of a space', function (string $who, int $status) {
    $question = lclWrite($this->ada, $this->lesson, 'A question');

    expect(lclPage($this->c[$who])->status())->toBe($status)
        ->and(previewAsk($this->c[$who], 'GET', lclPath())->status())->toBe($status)
        ->and(previewAsk($this->c[$who], 'DELETE', lclPath($question))->status())->toBe($status)
        ->and(lclSettle($this->c[$who], $question)->status())->toBe($status)
        ->and($question->fresh()?->settled_at !== null)->toBe($status === 200);
})->with([
    'the owner' => ['owner', 200],
    'an admin' => ['admin', 200],
    'a moderator' => ['moderator', 200],
    'a member' => ['member', 403],
    'a person who is not a member' => ['outsider', 404],
]);

test('a visitor gets nothing', function () {
    previewAsk(null, 'GET', lclPath())->assertUnauthorized();
    newBrowser();
    $this->get(route('lesson-comments.index', ['communitySlug' => $this->c['community']->slug]))->assertRedirect(route('login'));
});

test('a moderator who may not delete content answers the lessons all the same', function () {
    DB::table('communities')->where('id', $this->c['community']->id)->update(['moderator_permissions' => json_encode(['delete_content' => false, 'manage_spaces' => false])]);
    $question = lclWrite($this->c['member'], $this->lesson, 'A question');

    expect(lclList($this->c['moderator']))->toBe(['A question'])->and(lclCount($this->c['moderator']))->toBe(1);
    lclSettle($this->c['moderator'], $question)->assertOk();
});

test('a person who manages no course and no pages space gets no list', function () {
    // The right to delete content does not open it
    Space::query()->whereKey(array_map(static fn (Space $space) => $space->id, $this->spaces))->delete();

    expect(lclPage($this->c['moderator'])->status())->toBe(403)->and(lclCount($this->c['moderator']))->toBeNull()->and(lclCount($this->c['admin']))->toBeNull();
});

test('nothing of a space that a moderator does not read is on the page, on the API or in the number', function () {
    $lesson = lclGroupCourse();
    inGroup($this->gold, $this->ada);
    $hidden = lclWrite($this->ada, $lesson, 'In the gold course');
    lclWrite($this->ada, $this->lesson, 'In the writing course');
    $moderator = $this->c['moderator'];

    expect(lclList($moderator))->toBe(['In the writing course'])
        ->and(lclList($moderator, ['view' => 'all']))->toBe(['In the writing course'])
        ->and(lclCount($moderator))->toBe(1)
        ->and(lclPage($moderator)->json('props.spaces.*.name'))->not->toContain('Gold course')
        // As a course that does not exist: the page shows them all
        ->and(lclPage($moderator, ['space' => $lesson->space->cuid])->json('props.space'))->toBeNull()
        ->and(lclPage($moderator, ['space' => $lesson->space->cuid])->json('props.questions'))->toHaveCount(1);
    previewAsk($moderator, 'GET', lclPath().'?space='.$lesson->space->cuid)->assertNotFound();
    lclSettle($moderator, $hidden)->assertNotFound();
    previewAsk($moderator, 'DELETE', lclPath($hidden))->assertNotFound();
    expect($hidden->fresh()?->settled_at)->toBeNull()
        ->and(lclList($this->c['admin']))->toBe(['In the gold course', 'In the writing course'])
        ->and(lclCount($this->c['admin']))->toBe(2);

    // In the group, they manage its lessons too
    inGroup($this->gold, $moderator);
    expect(lclList($moderator))->toBe(['In the gold course', 'In the writing course'])->and(lclCount($moderator))->toBe(2);
});

test('nothing of another community is in the list', function () {
    $mine = $this->c;
    $question = lclWrite($this->c['member'], $this->lesson, 'Here');
    lessonCommentsSetUp($this);
    $theirs = lclWrite($this->c['member'], $this->lesson, 'There');
    // The same person is of both teams
    $this->c['community']->users()->attach($mine['admin'], ['role' => KnowiiCommunityMemberRole::Admin]);

    expect(lclList($mine['admin']))->toBe(['There'])->and(lclCount($mine['admin']))->toBe(1);
    lclSettle($mine['admin'], $question)->assertNotFound();
    lclSettle($mine['admin'], $theirs)->assertOk();
});

// The number of the navigation
// ---------------------------------------------------------------------------------------------------------------------

test('the entry of the navigation needs a space where the comments are on or where some are', function () {
    $this->spaces['pages']->update(['comments_enabled' => true]);
    lclWrite($this->c['member'], $this->page, 'A question');
    $this->spaces['pages']->update(['comments_enabled' => false]);
    Space::query()->whereKey([$this->spaces['course']->id, $this->spaces['public']->id])->delete();
    // Off, with a comment
    expect(lclCount($this->c['admin']))->toBe(0)->and(lclPage($this->c['admin'])->json('props.spaces.*.name'))->toBe(['Handbook']);

    // Off, without one
    Comment::query()->delete();
    expect(lclCount($this->c['admin']))->toBeNull();

    // On, without one
    $this->spaces['pages']->update(['comments_enabled' => true]);
    expect(lclCount($this->c['admin']))->toBe(0);

    // A personal community has one member
    $this->c['community']->update(['visibility' => KnowiiCommunityVisibility::Personal]);
    expect(lclPage($this->c['owner'])->assertOk()->json('props.community'))->not->toHaveKey('lesson_comments_waiting');
});

test('a member and a person outside of the community get no number, and no query for it', function () {
    lclWrite($this->ada, $this->publicLesson, 'A question');
    $queries = function (User $reader): array {
        previewAsk($reader, 'GET', previewUrl($this->publicLesson))->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page = previewAsk($reader, 'GET', previewUrl($this->publicLesson))->assertOk();
        DB::disableQueryLog();
        expect($page->json('props.community'))->not->toHaveKey('lesson_comments_waiting');

        return array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => str_contains($query, 'settled_at') || preg_match('/from "spaces" where "community_id" = \? and "type" in/', $query) === 1);
    };

    expect($queries($this->c['member']))->toBe([])->and($queries($this->c['outsider']))->toBe([]);
});

// "No answer needed"
// ---------------------------------------------------------------------------------------------------------------------

test('"No answer needed" takes a thread out until its author writes again, and "Undo" puts it back', function () {
    $question = lclWrite($this->c['member'], $this->lesson, 'Thank you for this lesson');
    $updated = $question->fresh()?->updated_at;
    $this->travel(5)->minutes();

    $line = lclSettle($this->c['moderator'], $question)->assertOk();
    expect($line->json('data.settled'))->toBeTrue()->and($line->json('data.waiting'))->toBeFalse()
        ->and($question->fresh()?->updated_at->equalTo($updated))->toBeTrue()
        ->and(lclList($this->c['admin']))->toBe([])
        ->and(lclCount($this->c['admin']))->toBe(0)
        ->and(previewAsk($this->c['admin'], 'GET', lclPath().'?view=all')->json('data.*.settled'))->toBe([true]);

    $undone = previewAsk($this->c['admin'], 'DELETE', lclPath($question))->assertOk();
    expect($undone->json('data.settled'))->toBeFalse()->and($undone->json('data.waiting'))->toBeTrue()->and(lclList($this->c['admin']))->toHaveCount(1);

    lclSettle($this->c['moderator'], $question)->assertOk();
    lclWrite($this->c['member'], $this->lesson, 'One more thing', $question);
    expect(lclList($this->c['admin']))->toBe(['Thank you for this lesson'])->and(lclCount($this->c['admin']))->toBe(1);
});

test('a comment that the person did not read yet still waits', function () {
    $question = lclWrite($this->c['member'], $this->lesson, 'Thank you');
    lclWrite($this->c['member'], $this->lesson, 'And how do I print it?', $question);

    // The list of the person shows the first comment only
    $line = lclSettle($this->c['moderator'], $question, ['last_comment' => $question->cuid])->assertOk();

    expect($line->json('data.waiting'))->toBeTrue()->and($line->json('data.last_words.body'))->toBe('And how do I print it?')->and(lclList($this->c['admin']))->toBe(['Thank you']);
});

test('"No answer needed" of a colleague who read less changes nothing', function () {
    $question = lclWrite($this->c['member'], $this->lesson, 'A question');
    $last = lclWrite($this->c['member'], $this->lesson, 'Solved, thank you', $question);
    lclSettle($this->c['admin'], $question, ['last_comment' => $last->cuid])->assertOk();

    lclSettle($this->c['moderator'], $question, ['last_comment' => $question->cuid])->assertOk()->assertJsonPath('data.settled', true);

    expect(lclList($this->c['admin']))->toBe([]);
});

test('only the first comment of a thread of the list takes "No answer needed"', function () {
    $question = lclWrite($this->c['member'], $this->lesson, 'A question');
    $reply = lclWrite($this->ada, $this->lesson, 'A reply', $question);
    $ofTeam = lclWrite($this->c['admin'], $this->lesson, 'Of the team');
    $other = lclWrite($this->ada, $this->lesson, 'Another thread');
    $post = Comment::factory()->create(['community_id' => $this->c['community']->id, 'author_id' => $this->c['member']->id]);

    foreach ([$reply, $ofTeam, $post] as $comment) {
        lclSettle($this->c['admin'], $comment)->assertNotFound();
        expect($comment->fresh()?->settled_at)->toBeNull();
    }
    lclSettle($this->c['admin'], $question, ['last_comment' => $other->cuid])->assertStatus(400);
    lclSettle($this->c['admin'], $question, ['last_comment' => ['x']])->assertStatus(400);
    expect($question->fresh()?->settled_at)->toBeNull();
});

// The database
// ---------------------------------------------------------------------------------------------------------------------

test('the queries of the list and of the number do not grow with the lines, the spaces or the closed pages', function () {
    $count = function (User $reader, string $route): int {
        lclPage($reader, [], $route)->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        lclPage($reader, [], $route)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $write = function (Page $page): void {
        // Each page has a person of its own
        $person = User::factory()->withUserProfile()->create();
        $this->c['community']->users()->attach($person, ['role' => KnowiiCommunityMemberRole::Member]);
        inGroup($this->gold, $person);
        $question = lclWrite($person, $page, 'A question');
        lclWrite($this->c['admin'], $page, 'An answer', $question);
        lclWrite($person, $page, 'More', $question);
        lclWrite($person, $page, 'Another question');
    };
    $gold = lclGroupCourse();
    inGroup($this->gold, $this->c['moderator']);
    $write($this->lesson);
    $moderator = $this->c['moderator'];
    $few = [$count($moderator, 'lesson-comments.index'), $count($moderator, 'members.index')];

    foreach (range(1, 4) as $number) {
        $space = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Groups]);
        $space->accessGroups()->attach($this->gold);
        $write(Page::factory()->inSpace($space)->create());
        Page::factory()->inSpace($space)->create(['comments_closed' => true]);
    }
    array_map($write, [$gold, $this->page, $this->publicLesson]);

    expect(lclCount($moderator))->toBe(16)
        ->and([$count($moderator, 'lesson-comments.index'), $count($moderator, 'members.index')])->toBe($few);
});

test('the migration goes back and forth, and a second run changes nothing', function () {
    $question = lclWrite($this->c['member'], $this->lesson, 'A question');
    $migration = require database_path('migrations/2027_01_05_100000_add_settled_at_to_comments.php');
    $index = static fn (): ?string => DB::table('pg_indexes')->where('indexname', 'comments_page_threads_index')->value('indexdef');

    $migration->down();
    expect(Schema::hasColumn('comments', 'settled_at'))->toBeFalse()->and($index())->toBeNull();
    $migration->up();
    $migration->up();
    expect($question->fresh()?->settled_at)->toBeNull()
        ->and($index())->toContain('(page_id, id) WHERE ((page_id IS NOT NULL) AND (parent_id IS NULL) AND (deleted_at IS NULL))');
});
