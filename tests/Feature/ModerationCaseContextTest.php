<?php

use App\ApiRoutes;
use App\Contracts\Reports\ReportsContent;
use App\Contracts\Reports\WithdrawsReports;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiSpaceType;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\Report;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The window of a reported direct message (#1394, slice R2c, section 5.3 and decision 10 of the reports design): the team
 * reads the reported message and up to 5 earlier messages of the two people of the report (its author and the people who
 * reported it). A message of another participant shows without text, name or date, and nothing after the reported message
 * shows.
 */

beforeEach(function () {
    Mail::fake();
    $this->c = communityWithMembers();
    $community = $this->c['community'];
    $this->author = User::factory()->withUserProfile()->create(['name' => 'Aurelia Authorname']);
    $this->reporter = User::factory()->withUserProfile()->create(['name' => 'Rufus Reportername']);
    $this->third = User::factory()->withUserProfile()->create(['name' => 'Thea Thirdperson']);
    foreach ([$this->author, $this->reporter, $this->third] as $user) {
        $community->users()->attach($user, ['role' => KnowiiCommunityMemberRole::Member]);
    }
    $this->conversation = Conversation::query()->create(['community_id' => $community->id, 'created_by' => $this->author->id]);
    $this->conversation->participants()->attach([$this->author->id, $this->reporter->id, $this->third->id]);
    $this->at = Carbon::parse('2026-12-01 10:00:00');
});

/**
 * A message of the person in the conversation of the test, one minute after the one before
 *
 * @param  array<string, mixed>  $state
 */
function mcxSay(User $user, string $body, array $state = []): ChatMessage
{
    $test = test();
    $test->at = $test->at->copy()->addMinute();

    return ChatMessage::factory()->create([
        'space_id' => null, 'conversation_id' => $test->conversation->id, 'community_id' => $test->c['community']->id,
        'author_id' => $user->id, 'body' => $body, 'created_at' => $test->at, ...$state,
    ]);
}

function mcxReport(User $reporter, ChatMessage $message): Report
{
    return app(ReportsContent::class)->report($reporter, test()->c['community'], ['item_kind' => 'direct_message', 'item_cuid' => $message->cuid, 'reason' => 'harassment']);
}

/**
 * @param  list<string>  $abilities
 */
function mcxShow(User $reader, string $caseCuid, array $abilities = ['moderation:read', 'messages:read']): TestResponse
{
    Sanctum::actingAs($reader, $abilities);

    return test()->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MODERATION_CASE, [
        ApiRoutes::PARAM_COMMUNITY => test()->c['community']->cuid, ApiRoutes::PARAM_MODERATION_CASE => $caseCuid,
    ]));
}

/**
 * The window as short lines: "other", "deleted" or the text of the message
 *
 * @return list<string>
 */
function mcxLines(TestResponse $response): array
{
    return array_map(static fn (array $line): string => match (true) {
        $line['kind'] === 'other' => 'other',
        $line['is_deleted'] => 'deleted',
        default => $line['body'],
    }, $response->json('data.context'));
}

test('the window holds the 5 earlier messages of the author and the reporter, the others without text, name or date, and nothing after', function () {
    mcxSay($this->author, 'Qx too early');
    mcxSay($this->third, 'Qx third before the window');
    mcxSay($this->reporter, 'Qx one');
    mcxSay($this->author, 'Qx two');
    mcxSay($this->third, 'Qx third inside');
    mcxSay($this->third, 'Qx third inside again');
    mcxSay($this->reporter, 'Qx three');
    mcxSay($this->author, '', ['deleted_at' => now()]);
    mcxSay($this->third, '', ['notice' => 'left']);
    mcxSay($this->author, 'Qx five');
    mcxSay($this->third, 'Qx third just before');
    $reported = mcxSay($this->author, 'Qx the threat');
    mcxSay($this->reporter, 'Qx after the threat');
    mcxSay($this->author, 'Qx after again');
    $case = mcxReport($this->reporter, $reported)->moderationCase;

    $response = mcxShow($this->c['moderator'], $case->cuid)->assertOk();

    expect(mcxLines($response))->toBe(['Qx one', 'Qx two', 'other', 'Qx three', 'deleted', 'Qx five', 'other'])
        ->and($response->json('data.context.0'))->toEqual(['kind' => 'message', 'author' => ['cuid' => $this->reporter->cuid, 'name' => $this->reporter->name, 'username' => $this->reporter->username, 'avatar_url' => $this->reporter->avatar_url], 'body' => 'Qx one', 'is_deleted' => false, 'created_at' => $response->json('data.context.0.created_at')])
        ->and($response->json('data.context.2'))->toBe(['kind' => 'other', 'author' => null, 'body' => null, 'is_deleted' => false, 'created_at' => null])
        ->and($response->json('data.context.4.body'))->toBeNull()
        ->and($response->json('data.context.4.author.cuid'))->toBe($this->author->cuid)
        ->and($response->json('data.current.copy'))->toBe('Qx the threat')
        ->and($response->json('data.current.url'))->toBeNull()
        ->and($response->json('data.space'))->toBeNull();
    $raw = (string) $response->getContent();
    foreach ([$this->third->cuid, $this->third->username, $this->third->name, 'Qx third', 'Qx too early', 'Qx after', $this->conversation->cuid] as $hidden) {
        expect($raw)->not->toContain($hidden);
    }
});

test('a reporter who left the conversation still counts, and so does every other person who reported', function () {
    $fourth = User::factory()->withUserProfile()->create();
    $this->c['community']->users()->attach($fourth, ['role' => KnowiiCommunityMemberRole::Member]);
    $this->conversation->participants()->attach($fourth->id);
    mcxSay($this->reporter, 'Qx from the reporter');
    mcxSay($this->third, 'Qx from the second reporter');
    mcxSay($fourth, 'Qx from the fourth');
    $reported = mcxSay($this->author, 'Qx the threat');
    $case = mcxReport($this->reporter, $reported)->moderationCase;
    mcxReport($this->third, $reported);
    $this->conversation->participants()->detach($this->reporter->id);

    expect(mcxLines(mcxShow($this->c['admin'], $case->cuid)->assertOk()))->toBe(['Qx from the reporter', 'Qx from the second reporter', 'other']);
});

test('a withdrawn report of a held case no longer opens the messages of its reporter', function () {
    mcxSay($this->reporter, 'Qx from the reporter');
    mcxSay($this->third, 'Qx from the withdrawn reporter');
    $reported = mcxSay($this->author, 'Qx the threat');
    $case = mcxReport($this->reporter, $reported)->moderationCase;
    $withdrawn = mcxReport($this->third, $reported);
    $case->forceFill(['held_at' => now()])->save();
    app(WithdrawsReports::class)->withdraw($this->third, $this->c['community'], $withdrawn);

    $response = mcxShow($this->c['admin'], $case->cuid)->assertOk();

    expect(mcxLines($response))->toBe(['Qx from the reporter', 'other'])
        ->and((string) $response->getContent())->not->toContain('Qx from the withdrawn reporter');
});

test('a conversation that is gone leaves an empty window, and a case of another kind has none', function () {
    mcxSay($this->reporter, 'Qx from the reporter');
    $case = mcxReport($this->reporter, mcxSay($this->author, 'Qx the threat'))->moderationCase;
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]))->create(['type' => KnowiiSpaceType::Discussion]);
    $postCase = ModerationCase::factory()->onPost(Post::factory()->inSpace($space)->create(['author_id' => $this->author->id]))->create();

    expect(mcxShow($this->c['admin'], $postCase->cuid)->assertOk()->json('data.context'))->toBeNull();

    $this->conversation->delete();
    $response = mcxShow($this->c['admin'], $case->cuid)->assertOk();
    expect($response->json('data.context'))->toBe([])
        ->and($response->json('data.current'))->toBeNull()
        ->and($response->json('data.content_copy'))->toBe('Qx the threat');
});

test('the case of a direct message goes to the people who rank above its author, as every case', function () {
    $this->conversation->participants()->attach($this->c['admin']->id);
    $ofAdmin = mcxReport($this->reporter, mcxSay($this->c['admin'], 'Qx of the admin'))->moderationCase;
    $ofMember = mcxReport($this->reporter, mcxSay($this->author, 'Qx of the member'))->moderationCase;

    mcxShow($this->c['moderator'], $ofAdmin->cuid)->assertNotFound();
    mcxShow($this->c['moderator'], $ofMember->cuid)->assertOk();
    mcxShow($this->c['owner'], $ofAdmin->cuid)->assertOk();
});

test('a message of a deleted account between two counted messages shows as a line of another participant', function () {
    mcxSay($this->reporter, 'Qx before');
    mcxSay($this->third, 'Qx of a deleted account', ['author_id' => null]);
    mcxSay($this->author, 'Qx after');
    $case = mcxReport($this->reporter, mcxSay($this->author, 'Qx the threat'))->moderationCase;

    $response = mcxShow($this->c['admin'], $case->cuid)->assertOk();

    expect(mcxLines($response))->toBe(['Qx before', 'other', 'Qx after'])
        ->and((string) $response->getContent())->not->toContain('Qx of a deleted account');
});

test('two messages written at the same moment keep the order in which they were stored', function () {
    mcxSay($this->reporter, 'Qx first');
    $second = mcxSay($this->author, 'Qx second');
    mcxSay($this->reporter, 'Qx third', ['created_at' => $second->created_at]);
    $reported = mcxSay($this->author, 'Qx the threat', ['created_at' => $second->created_at]);
    $case = mcxReport($this->reporter, $reported)->moderationCase;

    expect(mcxLines(mcxShow($this->c['admin'], $case->cuid)->assertOk()))->toBe(['Qx first', 'Qx second', 'Qx third']);
});

test('the window shows only while the case is open', function (array $state) {
    mcxSay($this->reporter, 'Qx before');
    $case = mcxReport($this->reporter, mcxSay($this->author, 'Qx the threat'))->moderationCase;
    expect(mcxLines(mcxShow($this->c['admin'], $case->cuid)->assertOk()))->toBe(['Qx before']);

    $case->forceFill($state)->save();

    $response = mcxShow($this->c['admin'], $case->cuid)->assertOk();
    expect($response->json('data.context'))->toBe([])
        ->and((string) $response->getContent())->not->toContain('Qx before');
})->with([
    'decided' => [['status' => 'decided', 'content_action' => 'kept', 'decided_at' => now(), 'closed_at' => now()]],
    'gone' => [['status' => 'gone', 'content_title' => null, 'content_copy' => null, 'content_copied_at' => null, 'closed_at' => now()]],
    'not decided' => [['status' => 'not_decided', 'content_title' => null, 'content_copy' => null, 'content_copied_at' => null, 'closed_at' => now()]],
]);

test('the text of a direct message reaches a token only with messages:read too', function () {
    mcxSay($this->reporter, 'Qx before');
    $case = mcxReport($this->reporter, mcxSay($this->author, 'Qx the threat'))->moderationCase;
    $queue = fn (array $abilities): TestResponse => (function () use ($abilities): TestResponse {
        Sanctum::actingAs($this->c['admin'], $abilities);

        return $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MODERATION_CASES, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid]));
    })();

    $hidden = mcxShow($this->c['admin'], $case->cuid, ['moderation:read'])->assertOk();
    $line = $queue(['moderation:read'])->assertOk();

    expect($hidden->json('data.content_copy'))->toBeNull()
        ->and($hidden->json('data.excerpt'))->toBeNull()
        ->and($hidden->json('data.current.copy'))->toBeNull()
        ->and($hidden->json('data.context'))->toBeNull()
        ->and(array_keys($hidden->json('data')))->toEqualCanonicalizing(array_keys(mcxShow($this->c['admin'], $case->cuid)->json('data')))
        ->and((string) $hidden->getContent())->not->toContain('Qx')
        ->and($line->json('data.0.excerpt'))->toBeNull()
        ->and((string) $line->getContent())->not->toContain('Qx');
    $shown = mcxShow($this->c['admin'], $case->cuid)->assertOk();
    expect($shown->json('data.content_copy'))->toBe('Qx the threat')
        ->and($shown->json('data.excerpt'))->toBe('Qx the threat')
        ->and($shown->json('data.current.copy'))->toBe('Qx the threat')
        ->and(mcxLines($shown))->toBe(['Qx before'])
        ->and($queue(['moderation:read', 'messages:read'])->json('data.0.excerpt'))->toBe('Qx the threat');
});
