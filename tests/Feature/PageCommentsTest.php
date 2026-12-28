<?php

use App\Contracts\Comments\CreatesComments;
use App\Contracts\Pages\DeletesPages;
use App\Contracts\Users\DeletesAccounts;
use App\Contracts\Users\ExportsUsers;
use App\Enums\KnowiiSpaceType;
use App\Events\Spaces\SpaceContentChanged;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\Comment;
use App\Models\Event as EventModel;
use App\Models\Mention;
use App\Models\Page;
use App\Models\Post;
use App\Models\Reaction;
use App\Models\Space;
use App\Models\Upload;
use App\Models\UploadUsage;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Visus\Cuid2\Cuid2;

/*
 * The comments of a lesson and of a page (#1440, ADR 0097): the routes with each reader, the order of the refusals, the scoped
 * bindings, the markers, the reactions, the check of the table, the cascades, the live updates and the page. The quiz has its
 * own file (LessonCommentQuizTest), and the switches too (LessonCommentSwitchTest).
 */

beforeEach(function () {
    Event::fake([SpaceTreeChanged::class, SpaceContentChanged::class]);
    lessonCommentsSetUp($this);
});

/**
 * The status of each route of the comments of a page for one reader. The comment of the member is the one to change.
 *
 * @return array<string, int>
 */
function pageCommentStatuses(?User $reader, Page $page): array
{
    $comment = lessonComment(test()->c['member'], $page, 'The first '.LESSON_COMMENT_SECRET);
    $isAuthor = $reader?->id === test()->c['member']->id;
    $statuses = [];
    foreach ([
        'list' => ['GET', lessonCommentsPath($page), []],
        'create' => ['POST', lessonCommentsPath($page), ['body' => 'A new comment']],
        'react' => ['POST', lessonCommentsPath($page, $comment, '/reactions'), ['emoji' => '👍']],
        'who reacted' => ['GET', lessonCommentsPath($page, $comment, '/reactions'), []],
        'update' => ['PATCH', lessonCommentsPath($page, $comment), ['body' => 'Changed']],
        // The author gives no rule; a person of the team names it (#1394)
        'delete' => ['DELETE', lessonCommentsPath($page, $comment), $isAuthor ? [] : ['ground' => 'policy_spam']],
    ] as $route => [$method, $url, $input]) {
        $response = previewAsk($reader, $method, $url, $input);
        $statuses[$route] = $response->status();
        // A refusal never says anything of the comments
        if ($response->status() >= 400) {
            expect($response->getContent())->not->toContain(LESSON_COMMENT_SECRET);
        }
    }

    return $statuses;
}

// The readers and the routes
// ---------------------------------------------------------------------------------------------------------------------

test('each reader gets its answer from each route of the comments of a lesson and of a page', function (?string $reader, string $where, array $expected) {
    expect(pageCommentStatuses($reader === null ? null : $this->c[$reader], $this->{$where}))->toBe($expected);
})->with([
    // A visitor reads the comments of a public course, and writes nothing
    'a visitor, public course' => [null, 'publicLesson', ['list' => 200, 'create' => 401, 'react' => 401, 'who reacted' => 401, 'update' => 401, 'delete' => 401]],
    'a visitor, members course' => [null, 'lesson', ['list' => 404, 'create' => 401, 'react' => 401, 'who reacted' => 401, 'update' => 401, 'delete' => 401]],
    'an outsider, public course' => ['outsider', 'publicLesson', ['list' => 200, 'create' => 403, 'react' => 403, 'who reacted' => 200, 'update' => 403, 'delete' => 403]],
    'an outsider, members course' => ['outsider', 'lesson', ['list' => 404, 'create' => 404, 'react' => 404, 'who reacted' => 404, 'update' => 404, 'delete' => 404]],
    // The posting policy of these spaces is "moderators": it says who writes the lessons, not who comments
    'the author of the comment' => ['member', 'lesson', ['list' => 200, 'create' => 201, 'react' => 200, 'who reacted' => 200, 'update' => 200, 'delete' => 204]],
    'the author of the comment, on a page' => ['member', 'page', ['list' => 200, 'create' => 201, 'react' => 200, 'who reacted' => 200, 'update' => 200, 'delete' => 204]],
    'a moderator' => ['moderator', 'lesson', ['list' => 200, 'create' => 201, 'react' => 200, 'who reacted' => 200, 'update' => 403, 'delete' => 204]],
    'the author of the lesson, an admin' => ['admin', 'lesson', ['list' => 200, 'create' => 201, 'react' => 200, 'who reacted' => 200, 'update' => 403, 'delete' => 204]],
    'the owner' => ['owner', 'page', ['list' => 200, 'create' => 201, 'react' => 200, 'who reacted' => 200, 'update' => 403, 'delete' => 204]],
]);

test('members comment a lesson and reply, and a reply to a reply goes to its thread', function () {
    $created = previewAsk($this->c['member'], 'POST', lessonCommentsPath($this->lesson), ['body' => 'Is this **enough**? <script>x</script>'])->assertCreated();
    expect($created->json('data.body_html'))->toContain('<strong>enough</strong>')->not->toContain('<script>')
        ->and($created->json('data.can_delete'))->toBeTrue();
    $answer = previewAsk($this->c['admin'], 'POST', lessonCommentsPath($this->lesson), ['body' => 'It is', 'parent_cuid' => $created->json('data.cuid')])->assertCreated();
    previewAsk($this->c['member'], 'POST', lessonCommentsPath($this->lesson), ['body' => 'Thank you', 'parent_cuid' => $answer->json('data.cuid')])->assertCreated();

    $list = previewAsk($this->c['moderator'], 'GET', lessonCommentsPath($this->lesson))->assertOk();
    expect($list->json('metadata.totalCount'))->toBe(3)
        ->and($list->json('data'))->toHaveCount(1)
        ->and($list->json('data.0.replies.*.body'))->toBe(['It is', 'Thank you']);

    $comment = Comment::whereCuid($created->json('data.cuid'))->firstOrFail();
    expect($comment->page_id)->toBe($this->lesson->id)
        ->and([$comment->post_id, $comment->community_resource_id, $comment->event_id])->toBe([null, null, null])
        ->and($comment->community_id)->toBe($this->c['community']->id)
        ->and($comment->subject()->is($this->lesson))->toBeTrue();
});

test('a visitor reads the comments of a public lesson with the authors as names only', function () {
    lessonComment($this->c['member'], $this->publicLesson, 'Read by anyone');

    $response = previewAsk(null, 'GET', lessonCommentsPath($this->publicLesson))->assertOk();

    expect((string) $response->json('data.0.body_html'))->toContain('Read by anyone')
        ->and($response->json('data.0.body'))->toBeNull()
        ->and($response->json('data.0.author.cuid'))->toBe($this->c['member']->cuid)
        ->and($response->getContent())->not->toContain($this->c['member']->email);
});

test('a section has no comments, for its team too', function () {
    foreach (['member', 'owner'] as $reader) {
        previewAsk($this->c[$reader], 'GET', lessonCommentsPath($this->section))->assertNotFound();
        previewAsk($this->c[$reader], 'POST', lessonCommentsPath($this->section), ['body' => 'Here?'])->assertNotFound();
    }

    expect(Comment::query()->count())->toBe(0);
});

test('a member who lost the access gets the refusal of the space on every route, also for their own comment, which stays', function () {
    $comment = lessonComment($this->c['member'], $this->lesson, 'Mine');
    $this->spaces['course']->update(['visibility' => 'groups']);

    foreach ([['GET', lessonCommentsPath($this->lesson)], ['POST', lessonCommentsPath($this->lesson)], ['PATCH', lessonCommentsPath($this->lesson, $comment)], ['DELETE', lessonCommentsPath($this->lesson, $comment)], ['POST', lessonCommentsPath($this->lesson, $comment, '/reactions')], ['GET', lessonCommentsPath($this->lesson, $comment, '/reactions')]] as [$method, $url]) {
        previewAsk($this->c['member'], $method, $url, ['body' => 'Again', 'emoji' => '👍'])->assertForbidden();
    }
    // The action gives the same refusal to a caller that is not a route: a lesson that does not exist
    expect(fn () => lessonComment($this->c['member'], $this->lesson, 'Again'))->toThrow(ModelNotFoundException::class);

    $export = app(ExportsUsers::class)->export(User::query()->findOrFail($this->c['member']->id));
    $zip = new ZipArchive;
    $zip->open($export);
    $comments = json_decode((string) $zip->getFromName('comments.json'), true);
    $zip->close();
    @unlink($export);
    expect($comment->fresh()?->body)->toBe('Mine')
        ->and(collect($comments['comments'])->firstWhere('cuid', $comment->cuid))->toMatchArray(['post' => null, 'resource' => null, 'event' => null, 'page' => ['cuid' => $this->lesson->cuid, 'title' => 'Write a title']]);
});

test('a comment of another lesson, of a post or of an event is not reachable through the address of this lesson', function () {
    $ofOther = lessonComment($this->c['member'], $this->page, 'On the other page');
    $post = Post::factory()->inSpace(Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Discussion]))->create();
    $ofPost = app(CreatesComments::class)->create($this->c['member'], $post, ['body' => 'On a post']);
    $event = EventModel::factory()->inSpace(Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Events]))->hostedBy($this->c['owner'])->create();
    $ofEvent = app(CreatesComments::class)->create($this->c['member'], $event, ['body' => 'On an event']);

    foreach ([$ofOther, $ofPost, $ofEvent] as $comment) {
        previewAsk($this->c['member'], 'PATCH', lessonCommentsPath($this->lesson, $comment), ['body' => 'x'])->assertNotFound();
        previewAsk($this->c['member'], 'DELETE', lessonCommentsPath($this->lesson, $comment))->assertNotFound();
        previewAsk($this->c['member'], 'POST', lessonCommentsPath($this->lesson, $comment, '/reactions'), ['emoji' => '👍'])->assertNotFound();
        previewAsk($this->c['member'], 'GET', lessonCommentsPath($this->lesson, $comment, '/reactions'))->assertNotFound();
        previewAsk($this->c['member'], 'GET', lessonCommentsPath($this->lesson).'?comment='.$comment->cuid)->assertNotFound();
        // A reply to the comment of another item is a field error
        previewAsk($this->c['member'], 'POST', lessonCommentsPath($this->lesson), ['body' => 'x', 'parent_cuid' => $comment->cuid])->assertStatus(400);
    }
    previewAsk($this->c['member'], 'GET', lessonCommentsPath($this->page).'?comment='.$ofOther->cuid)->assertOk()->assertJsonPath('data.0.cuid', $ofOther->cuid);
});

// Markers, reactions, mentions and images
// ---------------------------------------------------------------------------------------------------------------------

test('a comment with a reply of another member stays as a marker, and a moderator deletes it with its replies', function () {
    $comment = lessonComment($this->c['member'], $this->lesson, 'The question');
    lessonComment($this->c['admin'], $this->lesson, 'The answer', $comment);

    previewAsk($this->c['member'], 'DELETE', lessonCommentsPath($this->lesson, $comment))->assertOk();
    expect($comment->fresh()?->isDeleted())->toBeTrue()->and($comment->fresh()?->body)->toBe('')->and(Comment::query()->count())->toBe(2);
    previewAsk($this->c['member'], 'DELETE', lessonCommentsPath($this->lesson, $comment), ['delete_replies' => true])->assertForbidden();
    previewAsk($this->c['moderator'], 'DELETE', lessonCommentsPath($this->lesson, $comment), ['delete_replies' => true])->assertNoContent();

    expect(Comment::query()->count())->toBe(0);
});

test('members react to the comments of a lesson, and the lesson itself takes no reaction', function () {
    $comment = lessonComment($this->c['member'], $this->lesson);

    previewAsk($this->c['admin'], 'POST', lessonCommentsPath($this->lesson, $comment, '/reactions'), ['emoji' => '👍'])
        ->assertOk()->assertJsonPath('data', [['emoji' => '👍', 'count' => 1, 'reacted' => true]]);
    previewAsk($this->c['member'], 'GET', lessonCommentsPath($this->lesson, $comment, '/reactions'))->assertOk()->assertJsonPath('data.0.members.0.cuid', $this->c['admin']->cuid);

    expect(Schema::hasColumn('reactions', 'page_id'))->toBeFalse()
        ->and(collect(app('router')->getRoutes()->getRoutes())->map->uri()->filter(fn (string $uri) => str_ends_with($uri, '{page}/reactions'))->all())->toBe([]);
});

test('a deleted lesson, space or community deletes the comments of its lessons, with their reactions and mentions', function (string $what) {
    $this->c['admin']->forceFill(['username' => 'the-teacher'])->save();
    $comment = lessonComment($this->c['member'], $this->lesson, 'Hello @the-teacher');
    lessonComment($this->c['admin'], $this->lesson, 'Hi', $comment);
    $comment->reactions()->create(['community_id' => $comment->community_id, 'user_id' => $this->c['admin']->id, 'emoji' => '👍']);
    expect(Mention::query()->where('comment_id', $comment->id)->count())->toBe(1);

    match ($what) {
        'lesson' => app(DeletesPages::class)->delete($this->c['owner'], $this->lesson),
        'space' => $this->spaces['course']->delete(),
        'community' => $this->c['community']->delete(),
    };

    expect([Comment::query()->count(), Reaction::query()->count(), Mention::query()->count()])->toBe([0, 0, 0]);
})->with(['lesson', 'space', 'community']);

test('an image of a comment is in use while the comment shows it', function () {
    $upload = Upload::query()->create(['community_id' => $this->c['community']->id, 'user_id' => $this->c['member']->id, 'disk' => 'local', 'cuid' => $cuid = (new Cuid2)->toString(), 'path' => 'uploads/'.$this->c['community']->cuid.'/2026/12/'.$cuid.'.webp', 'mime_type' => 'image/webp', 'size_bytes' => 8, 'width' => 1, 'height' => 1, 'alt' => 'A']);

    $comment = lessonComment($this->c['member'], $this->lesson, 'Look ![a](/storage/uploads/'.$this->c['community']->cuid.'/2026/12/'.$upload->cuid.'.webp)');

    expect(UploadUsage::query()->where('comment_id', $comment->id)->pluck('upload_id')->all())->toBe([$upload->id]);
});

// The table and the live updates
// ---------------------------------------------------------------------------------------------------------------------

test('a comment belongs to exactly one item', function (array $items) {
    $post = Post::factory()->inSpace(Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Discussion]))->create();
    $values = ['post' => ['post_id' => $post->id], 'lesson' => ['page_id' => $this->lesson->id]];

    Comment::query()->insert([
        'cuid' => 'one-item-check', 'community_id' => $this->c['community']->id, 'author_id' => $this->c['member']->id, 'body' => 'x', 'body_html' => 'x', 'created_at' => now(), 'updated_at' => now(),
        ...array_merge(...array_map(fn (string $item) => $values[$item], $items)),
    ]);
})->with(['a lesson and a post' => [['lesson', 'post']], 'none' => [[]]])->throws(QueryException::class, 'comments_one_item_check');

test('the live updates of a comment carry the lesson and the comment, never a text', function () {
    $comment = lessonComment($this->c['member'], $this->lesson, 'A '.LESSON_COMMENT_SECRET);
    previewAsk($this->c['admin'], 'POST', lessonCommentsPath($this->lesson, $comment, '/reactions'), ['emoji' => '👍'])->assertOk();
    previewAsk($this->c['member'], 'PATCH', lessonCommentsPath($this->lesson, $comment), ['body' => 'Another '.LESSON_COMMENT_SECRET])->assertOk();
    previewAsk($this->c['member'], 'DELETE', lessonCommentsPath($this->lesson, $comment))->assertNoContent();

    $sent = Event::dispatched(SpaceContentChanged::class)->map(fn (array $arguments) => [$arguments[0]->broadcastAs(), $arguments[0]->broadcastWith()])->all();
    expect(array_column($sent, 0))->toBe([SpaceContentChanged::COMMENT_CREATED, SpaceContentChanged::REACTIONS_CHANGED, SpaceContentChanged::COMMENT_UPDATED, SpaceContentChanged::COMMENT_DELETED]);
    foreach ($sent as [, $payload]) {
        expect($payload)->toBe(['space_cuid' => $this->spaces['course']->cuid, 'page_cuid' => $this->lesson->cuid, 'comment_cuid' => $comment->cuid]);
    }
});

test('the migration goes down, deleting the comments of lessons, and up again with the comments of the courses on', function () {
    $migration = require database_path('migrations/2027_01_04_100000_add_page_comments.php');
    $post = Post::factory()->inSpace(Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Discussion]))->create();
    $ofPost = app(CreatesComments::class)->create($this->c['member'], $post, ['body' => 'On a post']);
    lessonComment($this->c['member'], $this->lesson, 'On a lesson');
    $check = fn (): object => DB::selectOne("select pg_get_constraintdef(oid) as definition, convalidated from pg_constraint where conname = 'comments_one_item_check'");

    $migration->down();
    expect(Schema::hasColumn('comments', 'page_id'))->toBeFalse()
        ->and(Comment::query()->pluck('id')->all())->toBe([$ofPost->id])
        ->and($check()->definition)->toContain('num_nonnulls(post_id, community_resource_id, event_id) = 1');

    $migration->up();
    // A run that stopped after the first step goes on from there
    $migration->up();
    expect($check()->definition)->toContain('num_nonnulls(post_id, community_resource_id, event_id, page_id) = 1')
        ->and($check()->convalidated)->toBeTrue()
        ->and(Space::query()->where('comments_enabled', true)->pluck('id')->sort()->values()->all())->toBe(collect([$this->spaces['course']->id, $this->spaces['public']->id])->sort()->values()->all())
        ->and(Page::query()->where('comments_closed', true)->exists())->toBeFalse();
    lessonComment($this->c['member'], $this->lesson, 'On a lesson again');
});

// The page
// ---------------------------------------------------------------------------------------------------------------------

test('the page of a lesson carries its comments and the rights on them', function (?string $reader, string $where, bool $canComment, bool $canModerate) {
    lessonComment($this->c['member'], $this->{$where}, 'On the page');

    $answer = previewAsk($reader === null ? null : $this->c[$reader], 'GET', previewUrl($this->{$where}))->assertOk();
    $props = $answer->json('props');

    expect($props['comments'])->toMatchArray(['state' => 'open', 'off_by' => null, 'count' => 1])
        ->and($props['comments']['items'][0]['body_html'])->toContain('On the page')
        // On a page the Markdown source is for the author of the comment only (ADR 0044)
        ->and($props['comments']['items'][0]['body'])->toBe($reader === 'member' ? 'On the page' : null)
        ->and($props['comments']['pagination'])->toMatchArray(['limit' => 100, 'offset' => 0, 'nextOffset' => null, 'totalCount' => 1])
        ->and($props['permissions']['canComment'])->toBe($canComment)
        ->and($props['permissions']['canModerateComments'])->toBe($canModerate);
})->with([
    'a visitor of a public course' => [null, 'publicLesson', false, false],
    'an outsider of a public course' => ['outsider', 'publicLesson', false, false],
    'a member' => ['member', 'lesson', true, false],
    'a member, on a page' => ['member', 'page', true, false],
    'a moderator' => ['moderator', 'lesson', true, true],
    'the owner' => ['owner', 'lesson', true, true],
]);

test('a moderator without the right to delete content comments, and does not moderate', function () {
    DB::table('communities')->where('id', $this->c['community']->id)->update(['moderator_permissions' => json_encode(['delete_content' => false])]);

    $permissions = previewAsk($this->c['moderator'], 'GET', previewUrl($this->lesson))->assertOk()->json('props.permissions');

    expect($permissions)->toMatchArray(['canManagePages' => true, 'canComment' => true, 'canModerateComments' => false]);
});

test('the queries of the page do not grow with its comments', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        previewAsk($this->c['member'], 'GET', previewUrl($this->lesson))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $write = fn (int $threads) => collect(range(1, $threads))->each(fn () => Comment::factory()
        ->replyTo(Comment::factory()->onPage($this->lesson)->create(['author_id' => $this->c['member']->id]))
        ->create(['author_id' => $this->c['admin']->id]));
    $write(1);
    $count();
    $few = $count();
    $write(6);

    expect($count())->toBe($few);
});

// A deleted account
// ---------------------------------------------------------------------------------------------------------------------

test('the comments of a deleted account stay without an author, and go or stay as markers with the content', function (bool $withContent) {
    $alone = lessonComment($this->c['member'], $this->lesson, 'Without replies');
    $answered = lessonComment($this->c['member'], $this->lesson, 'That the admin answered');
    lessonComment($this->c['admin'], $this->lesson, 'The answer of the admin', $answered);

    app(DeletesAccounts::class)->delete(User::query()->findOrFail($this->c['member']->id), ['delete_content' => $withContent]);

    if ($withContent) {
        expect($alone->fresh())->toBeNull()->and($answered->fresh()?->isDeleted())->toBeTrue()->and($answered->fresh()?->author_id)->toBeNull();
    } else {
        expect($alone->fresh()?->body)->toBe('Without replies')->and($alone->fresh()?->author_id)->toBeNull()->and($answered->fresh()?->isDeleted())->toBeFalse();
    }
    expect(Comment::query()->where('body', 'The answer of the admin')->exists())->toBeTrue();
})->with(['with its content' => [true], 'without its content' => [false]]);
