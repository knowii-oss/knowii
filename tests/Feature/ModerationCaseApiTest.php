<?php

use App\ApiRoutes;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiReportItemKind;
use App\Enums\KnowiiReportReason;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\Comment;
use App\Models\Event;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\Report;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\Upload;
use App\Models\User;
use App\Support\Markdown;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Jetstream\Jetstream;
use Laravel\Sanctum\Sanctum;

/*
 * The queue of the team in the API (#1394, slice R2a of the reports design): the list, its count and one case, their
 * abilities, their answers, and what the team reads of a case. Who reads which case is tested in ModerationCaseAccessTest.
 */

const MCQ_LINE_KEYS = [
    'cuid', 'item_kind', 'item_cuid', 'source', 'status', 'space', 'author', 'content_title', 'excerpt', 'reports_count',
    'reasons', 'result', 'content_action', 'member_removed', 'ground', 'note', 'decided_by', 'decided_at', 'closed_at', 'created_at',
];

beforeEach(function () {
    $this->c = communityWithMembers();
    $community = $this->c['community'];
    $this->otherModerator = User::factory()->withUserProfile()->create();
    $community->users()->attach($this->otherModerator, ['role' => KnowiiCommunityMemberRole::Moderator]);
    $group = SpaceGroup::factory()->create(['community_id' => $community->id]);
    $this->space = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Members, 'posting_policy' => KnowiiSpacePostingPolicy::Members]);
    $this->post = Post::factory()->inSpace($this->space)->create(['author_id' => $this->c['member']->id, 'title' => 'A loud post', 'body' => 'Buy **now** at a link', 'edited_at' => null]);
});

function mcqPath(string $route, array $params = []): string
{
    return ApiRoutes::path($route, [ApiRoutes::PARAM_COMMUNITY => test()->c['community']->cuid, ...$params]);
}

function mcqList(string $query = ''): TestResponse
{
    return test()->getJson(mcqPath(ApiRoutes::COMMUNITY_MODERATION_CASES).$query);
}

function mcqShow(string $cuid): TestResponse
{
    return test()->getJson(mcqPath(ApiRoutes::COMMUNITY_MODERATION_CASE, [ApiRoutes::PARAM_MODERATION_CASE => $cuid]));
}

/**
 * An open case on a new post of the given author, created the given number of days ago
 */
function mcqCase(User $author, int $daysAgo = 0, array $state = []): ModerationCase
{
    $post = Post::factory()->inSpace(test()->space)->create(['author_id' => $author->id]);

    return ModerationCase::factory()->onPost($post)->create(['created_at' => now()->subDays($daysAgo), ...$state]);
}

test('the queue lists the open cases that the reader may decide, oldest first, one line per case', function () {
    $first = ModerationCase::factory()->onPost($this->post)->create(['created_at' => now()->subDays(2), 'content_copy' => str_repeat('A long text. ', 40)]);
    Report::factory()->on($first)->by($this->c['admin'])->create(['reason' => KnowiiReportReason::Harassment]);
    Report::factory()->on($first)->by(User::factory()->create())->create(['reason' => KnowiiReportReason::Spam]);
    Report::factory()->on($first)->by(User::factory()->create())->create(['reason' => KnowiiReportReason::Spam]);
    $second = mcqCase($this->c['member'], 1);
    // The content of another moderator: not for a moderator
    $ofModerator = mcqCase($this->otherModerator, 3);
    mcqCase($this->c['member'], 4, ['status' => KnowiiModerationCaseStatus::Gone, 'content_copy' => null, 'content_title' => null, 'closed_at' => now()]);
    Sanctum::actingAs($this->c['moderator'], ['moderation:read']);

    $response = mcqList()->assertOk();

    expect(array_column($response->json('data'), 'cuid'))->toBe([$first->cuid, $second->cuid])
        ->and(array_keys($response->json('data.0')))->toEqualCanonicalizing(MCQ_LINE_KEYS)
        ->and($response->json('data.0.reports_count'))->toBe(3)
        ->and($response->json('data.0.reasons'))->toBe(['spam', 'harassment'])
        ->and($response->json('data.0.author.cuid'))->toBe($this->c['member']->cuid)
        ->and($response->json('data.0.space.cuid'))->toBe($this->space->cuid)
        ->and(mb_strlen((string) $response->json('data.0.excerpt')))->toBe(200)
        ->and($response->json('metadata.pagination.totalCount'))->toBe(2)
        // A line holds no reporter
        ->and($response->getContent())->not->toContain($this->c['admin']->cuid);

    Sanctum::actingAs($this->c['admin'], ['moderation:read']);
    expect(array_column(mcqList()->assertOk()->json('data'), 'cuid'))->toBe([$ofModerator->cuid, $first->cuid, $second->cuid]);
});

test('the excerpt of a case keeps the signs that a person typed, with the same number of queries', function () {
    $case = ModerationCase::factory()->onPost($this->post)->create(['content_copy' => 'Plain words']);
    Report::factory()->on($case)->by($this->c['admin'])->create();
    Sanctum::actingAs($this->c['owner'], ['moderation:read']);
    $excerptAndQueries = function (string $copy, array $more = []) use ($case): array {
        $case->forceFill(['content_copy' => $copy, ...$more])->save();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $excerpt = mcqList()->assertOk()->json('data.0.excerpt');
        DB::disableQueryLog();

        return [$excerpt, count(DB::getQueryLog())];
    };
    mcqList()->assertOk();
    [, $queries] = $excerptAndQueries('Plain words');

    // The copy of a post is Markdown. Its picture is an upload of the instance, and costs no query
    $picture = Upload::create([
        'community_id' => $this->c['community']->id,
        'user_id' => $this->c['member']->id,
        'disk' => 'public',
        'path' => 'uploads/garden.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 10,
        'width' => 300,
        'height' => 200,
        'alt' => '',
    ]);
    // The address of an upload holds its cuid: the renderer asks for the picture when it writes sizes
    $picture->forceFill(['path' => "uploads/{$this->c['community']->cuid}/2026/12/{$picture->cuid}.webp"])->save();
    $copy = "I <3 notes, a < b. Call **foo_bar()** in C#\n\n![IMG_1]({$picture->url()})";
    expect(Markdown::render($copy))->toContain(' width="300"')
        ->and($excerptAndQueries($copy))->toBe(['I <3 notes, a < b. Call foo_bar() in C#', $queries]);
});

test('the line of a case says what was reported when the copy has no words', function (string $copy, string $excerpt) {
    ModerationCase::factory()->onPost($this->post)->create(['content_copy' => $copy]);
    Sanctum::actingAs($this->c['owner'], ['moderation:read']);

    expect(mcqList()->assertOk()->json('data.0.excerpt'))->toBe($excerpt);
})->with([
    'a picture' => ['![The garden](/storage/a.webp)', 'Picture: The garden'],
    'a picture without an alternative text' => ['![](/storage/a.webp)', 'Picture'],
    'only code' => ["```\nnpm test\n```", 'npm test'],
    'code next to a text' => ["Hi\n\n```\nnpm test\n```", 'Hi npm test'],
    'a line' => ['---', ''],
]);

test('the excerpt of a case reads the copy of each kind as its author wrote it: Markdown, or plain text', function (KnowiiReportItemKind $kind) {
    $case = (new ModerationCase)->forceFill(['item_kind' => $kind, 'content_copy' => 'I **like** foo_bar']);

    expect($case->copyExcerpt(200))->toBe(match ($kind) {
        KnowiiReportItemKind::Post, KnowiiReportItemKind::Comment, KnowiiReportItemKind::ChatMessage, KnowiiReportItemKind::DirectMessage, KnowiiReportItemKind::Event => 'I like foo_bar',
        KnowiiReportItemKind::Resource, KnowiiReportItemKind::Profile => 'I **like** foo_bar',
    });
})->with(KnowiiReportItemKind::cases());

test('the excerpt of a profile is its plain text: no sign has a meaning', function () {
    ModerationCase::factory()->onProfile($this->c['member'], $this->c['community'])->create(['content_copy' => "Username: ada\nBio: I _like_ # and <b> and [this](x)"]);
    Sanctum::actingAs($this->c['owner'], ['moderation:read']);

    expect(mcqList()->assertOk()->json('data.0.excerpt'))->toBe('Username: ada Bio: I _like_ # and <b> and [this](x)');
});

test('the closed cases come newest first, with the result and who decided', function () {
    $kept = mcqCase($this->c['member'], 5, ['status' => KnowiiModerationCaseStatus::Decided, 'content_action' => 'kept', 'decided_by' => $this->c['admin']->id, 'decided_at' => now()->subDay(), 'closed_at' => now()->subDay()]);
    $gone = mcqCase($this->c['member'], 6, ['status' => KnowiiModerationCaseStatus::Gone, 'content_copy' => null, 'content_title' => null, 'closed_at' => now()]);
    mcqCase($this->c['member']);
    Sanctum::actingAs($this->c['moderator'], ['moderation:read']);

    $response = mcqList('?status=closed')->assertOk();

    expect(array_column($response->json('data'), 'cuid'))->toBe([$gone->cuid, $kept->cuid])
        ->and($response->json('data.1.content_action'))->toBe('kept')
        ->and($response->json('data.1.decided_by.cuid'))->toBe($this->c['admin']->cuid)
        ->and($response->json('data.0.status'))->toBe('gone')
        ->and($response->json('data.0.excerpt'))->toBeNull()
        // The words of the result come from the server: the screens show them as they come
        ->and($response->json('data.0.result'))->toBe('No longer there')
        ->and($response->json('data.1.result'))->toBe('Kept');
});

test('the team reads the rule and the note of a decided case, in the queue and on the case', function () {
    $case = mcqCase($this->c['member'], 1, ['status' => KnowiiModerationCaseStatus::Decided, 'content_action' => 'removed', 'ground' => 'community_rules',
        'note' => "Rule 3:\nno selling.", 'decided_by' => $this->c['admin']->id, 'decided_at' => now(), 'closed_at' => now()]);

    foreach (['moderator', 'owner'] as $name) {
        Sanctum::actingAs($this->c[$name], ['moderation:read']);
        mcqList('?status=closed')->assertOk()->assertJsonPath('data.0.ground', 'community_rules')->assertJsonPath('data.0.note', "Rule 3:\nno selling.");
        mcqShow($case->cuid)->assertOk()->assertJsonPath('data.ground', 'community_rules')->assertJsonPath('data.note', "Rule 3:\nno selling.");
    }
});

test('the queue filters by the kind of item, and refuses another value of a filter', function () {
    mcqCase($this->c['member']);
    $profile = ModerationCase::factory()->onProfile($this->c['member'], $this->c['community'])->create();
    $events = Space::factory()->inGroup($this->space->spaceGroup)->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Members]);
    $event = ModerationCase::factory()->onEvent(Event::factory()->inSpace($events)->create(['host_id' => $this->c['member']->id]))->create();
    Sanctum::actingAs($this->c['moderator'], ['moderation:read']);

    expect(array_column(mcqList('?itemKind=profile')->assertOk()->json('data'), 'cuid'))->toBe([$profile->cuid])
        ->and(array_column(mcqList('?itemKind=event')->assertOk()->json('data'), 'cuid'))->toBe([$event->cuid])
        ->and(mcqList('?itemKind=post')->assertOk()->json('metadata.pagination.totalCount'))->toBe(1);
    mcqList('?status=everything')->assertStatus(400);
    mcqList('?itemKind=page')->assertStatus(400);
});

test('the count holds the open cases that the reader may decide; a person without "delete content" gets 403', function () {
    mcqCase($this->c['member']);
    mcqCase($this->c['member'], 1);
    mcqCase($this->otherModerator);
    mcqCase($this->c['member'], 2, ['status' => KnowiiModerationCaseStatus::Gone, 'content_copy' => null, 'content_title' => null, 'closed_at' => now()]);
    $count = fn () => $this->getJson(mcqPath(ApiRoutes::COMMUNITY_MODERATION_CASES_COUNT));

    Sanctum::actingAs($this->c['moderator'], ['moderation:read']);
    $count()->assertOk()->assertJsonPath('data.count', 2);
    Sanctum::actingAs($this->c['admin'], ['moderation:read']);
    $count()->assertOk()->assertJsonPath('data.count', 3);

    foreach (['member', 'outsider'] as $name) {
        Sanctum::actingAs($this->c[$name], ['moderation:read']);
        $count()->assertForbidden();
        mcqList()->assertForbidden();
    }
});

test('a case: the copy, the item as it is now, every report with its reporter, and the earlier decisions on the item', function () {
    $earlier = ModerationCase::factory()->onPost($this->post)->kept($this->c['admin'])->create(['decided_at' => now()->subDays(3), 'closed_at' => now()->subDays(3)]);
    $case = ModerationCase::factory()->onPost($this->post)->create(['content_copied_at' => now()->subMinute()]);
    $mine = Report::factory()->on($case)->by($this->c['moderator'])->create(['reason' => KnowiiReportReason::Other, 'text' => 'It sells a scam']);
    $theirs = Report::factory()->on($case)->by($this->c['admin'])->create();
    Sanctum::actingAs($this->c['moderator'], ['moderation:read']);

    $response = mcqShow($case->cuid)->assertOk();

    $response->assertJsonPath('data.cuid', $case->cuid)
        ->assertJsonPath('data.content_title', 'A loud post')
        ->assertJsonPath('data.content_copy', 'Buy **now** at a link')
        ->assertJsonPath('data.current.is_marker', false)
        ->assertJsonPath('data.current.title', 'A loud post')
        ->assertJsonPath('data.current.copy', 'Buy **now** at a link')
        ->assertJsonPath('data.current.changed', false)
        ->assertJsonPath('data.current.replies_count', 0)
        ->assertJsonPath('data.result', 'Open')
        ->assertJsonPath('data.held', false)
        // A moderator does not manage the members by default; no other open case
        ->assertJsonPath('data.can_remove_member', false)
        ->assertJsonPath('data.next_case_cuid', null)
        ->assertJsonPath('data.reports_count', 2)
        ->assertJsonPath('data.reports.0.cuid', $mine->cuid)
        ->assertJsonPath('data.reports.0.reporter.cuid', $this->c['moderator']->cuid)
        ->assertJsonPath('data.reports.0.text', 'It sells a scam')
        ->assertJsonPath('data.reports.0.is_mine', true)
        ->assertJsonPath('data.reports.1.cuid', $theirs->cuid)
        ->assertJsonPath('data.reports.1.is_mine', false)
        ->assertJsonPath('data.earlier_decisions.0.cuid', $earlier->cuid)
        ->assertJsonPath('data.earlier_decisions.0.content_action', 'kept')
        ->assertJsonPath('data.earlier_decisions.0.result', 'Kept')
        ->assertJsonPath('data.earlier_decisions.0.decided_by.cuid', $this->c['admin']->cuid);
    expect($response->json('data.current.url'))->toContain($this->post->slug)
        ->and($response->json('data.earlier_decisions'))->toHaveCount(1);

    // The author edits the post after the report
    $this->post->forceFill(['body' => 'Buy later', 'edited_at' => now()])->save();
    mcqShow($case->cuid)->assertOk()->assertJsonPath('data.current.changed', true)->assertJsonPath('data.current.copy', 'Buy later')
        ->assertJsonPath('data.content_copy', 'Buy **now** at a link');
});

test('a case names the number of the comments of a post and of the replies of a comment, and none for the other kinds', function () {
    $postCase = ModerationCase::factory()->onPost($this->post)->create();
    $top = Comment::factory()->onPost($this->post)->create(['author_id' => $this->c['member']->id]);
    Comment::factory()->onPost($this->post)->count(2)->create(['parent_id' => $top->id]);
    Comment::factory()->onPost($this->post)->create();
    $commentCase = ModerationCase::factory()->create([
        'community_id' => $this->c['community']->id, 'item_kind' => 'comment', 'post_id' => null, 'comment_id' => $top->id, 'item_cuid' => $top->cuid,
        'space_id' => $this->space->id, 'author_id' => $this->c['member']->id,
    ]);
    $profileCase = ModerationCase::factory()->onProfile($this->c['member'], $this->c['community'])->create();
    Sanctum::actingAs($this->c['moderator'], ['moderation:read']);

    mcqShow($postCase->cuid)->assertOk()->assertJsonPath('data.current.replies_count', 4);
    mcqShow($commentCase->cuid)->assertOk()->assertJsonPath('data.current.replies_count', 2);
    mcqShow($profileCase->cuid)->assertOk()->assertJsonPath('data.current.replies_count', null);
});

test('a case that the operator holds says so to the team, also when no report is left', function () {
    $case = ModerationCase::factory()->onPost($this->post)->held()->create();
    Sanctum::actingAs($this->c['moderator'], ['moderation:read']);

    mcqShow($case->cuid)->assertOk()->assertJsonPath('data.held', true)->assertJsonPath('data.reports', [])->assertJsonPath('data.reports_count', 0);
    // A line of the queue does not hold it
    expect(mcqList()->assertOk()->json('data.0'))->not->toHaveKey('held');
});

test('a case of a profile compares the copy, and a case whose item is gone has no current item', function () {
    // The profile changed since the report: its copy holds another username
    $profile = ModerationCase::factory()->onProfile($this->c['member'], $this->c['community'])->create(['content_copy' => 'Username: an-old-name']);
    $gone = ModerationCase::factory()->onPost($this->post)->create();
    Sanctum::actingAs($this->c['moderator'], ['moderation:read']);

    mcqShow($profile->cuid)->assertOk()->assertJsonPath('data.current.changed', true)->assertJsonPath('data.space', null);

    $this->post->delete();
    mcqShow($gone->cuid)->assertOk()->assertJsonPath('data.current', null);
});

test('a case that the reader may not read answers as a case that does not exist, also a case of another community', function () {
    $ofModerator = mcqCase($this->otherModerator);
    $ofMember = mcqCase($this->c['member']);
    $other = communityWithMembers();
    $other['community']->users()->attach($this->c['moderator'], ['role' => KnowiiCommunityMemberRole::Moderator]);
    $otherSpace = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $other['community']->id]))->create(['visibility' => KnowiiSpaceVisibility::Members]);
    $elsewhere = ModerationCase::factory()->onPost(Post::factory()->inSpace($otherSpace)->create(['author_id' => $other['member']->id]))->create();

    Sanctum::actingAs($this->c['moderator'], ['moderation:read']);
    $missing = mcqShow('nothing-has-this-cuid')->assertNotFound();
    $hidden = mcqShow($ofModerator->cuid)->assertNotFound();
    $foreign = mcqShow($elsewhere->cuid)->assertNotFound();
    expect($hidden->json())->toBe($missing->json())
        ->and($foreign->json())->toBe($missing->json())
        ->and($hidden->getContent())->not->toContain($ofModerator->cuid);

    // A member has no queue: every case answers as one that does not exist
    Sanctum::actingAs($this->c['member'], ['moderation:read']);
    expect(mcqShow($ofMember->cuid)->assertNotFound()->json())->toBe($missing->json());
});

test('the routes need moderation:read, which a new token does not have', function () {
    $case = mcqCase($this->c['member']);
    expect(Jetstream::$defaultPermissions)->not->toContain('moderation:read')->not->toContain('moderation:write')
        ->and(Jetstream::$permissions)->toContain('moderation:read', 'moderation:write');

    foreach ([['reports:read', 'communities:read', 'posts:read'], ['moderation:write']] as $abilities) {
        Sanctum::actingAs($this->c['admin'], $abilities);
        mcqList()->assertForbidden();
        $this->getJson(mcqPath(ApiRoutes::COMMUNITY_MODERATION_CASES_COUNT))->assertForbidden();
        mcqShow($case->cuid)->assertForbidden();
    }

    Sanctum::actingAs($this->c['admin'], ['moderation:read']);
    mcqShow($case->cuid)->assertOk();
});
