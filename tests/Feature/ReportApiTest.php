<?php

use App\ApiRoutes;
use App\Constants;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Mail\IllegalContentReported;
use App\Models\ChatMessage;
use App\Models\Community;
use App\Models\Conversation;
use App\Models\Event;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\Report;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Laravel\Jetstream\Jetstream;
use Laravel\Sanctum\Sanctum;

/*
 * The API of the reports (#1394, ADR 0081): the three routes, their abilities, their answers, and what a reporter reads
 * of their reports. The rules of a report are tested on the action in ReportsTest.
 */

beforeEach(function () {
    Mail::fake();
    RateLimiter::clear('reports');
    config(['legal.operator' => 'Example Ltd (Ireland)', 'legal.contact_email' => 'operator@example.com']);
    $this->c = communityWithMembers();
    $this->author = User::factory()->withUserProfile()->create();
    $this->c['community']->users()->attach($this->author, ['role' => KnowiiCommunityMemberRole::Member]);
    $group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    $this->space = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Members, 'posting_policy' => KnowiiSpacePostingPolicy::Members]);
    $this->hidden = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Groups]);
    $this->post = Post::factory()->inSpace($this->space)->create(['author_id' => $this->author->id]);
});

function rpaReport(array $body, ?Community $community = null): TestResponse
{
    return test()->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_REPORTS, [ApiRoutes::PARAM_COMMUNITY => ($community ?? test()->c['community'])->cuid]), $body);
}

function rpaPostBody(array $more = []): array
{
    return ['item_kind' => 'post', 'item_cuid' => test()->post->cuid, 'reason' => 'spam', ...$more];
}

test('a member reports a post: 201 with the report, then 200 with the same report', function () {
    Sanctum::actingAs($this->c['member'], ['reports:write']);

    $created = rpaReport(rpaPostBody(['text' => "The same link\nin every space"]))->assertCreated();
    $again = rpaReport(rpaPostBody(['reason' => 'harassment']))->assertOk();

    $report = Report::query()->sole();
    $created->assertJsonPath('data.cuid', $report->cuid)
        ->assertJsonPath('data.community.cuid', $this->c['community']->cuid)
        ->assertJsonPath('data.community.slug', $this->c['community']->slug)
        ->assertJsonPath('data.item_kind', 'post')
        ->assertJsonPath('data.item_cuid', $this->post->cuid)
        ->assertJsonPath('data.reason', 'spam')
        ->assertJsonPath('data.text', "The same link\nin every space")
        ->assertJsonPath('data.good_faith', false)
        ->assertJsonPath('data.result', 'open')
        ->assertJsonPath('data.result_label', 'Open')
        ->assertJsonPath('data.result_text', null)
        ->assertJsonPath('data.item_url', route('posts.show', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => $this->space->slug, 'postSlug' => $this->post->slug]));
    expect(array_keys($created->json('data')))->toEqualCanonicalizing(['cuid', 'community', 'item_kind', 'item_cuid', 'reason', 'text', 'good_faith', 'result', 'result_label', 'result_text', 'item_url', 'created_at']);
    $again->assertJsonPath('data.cuid', $report->cuid)->assertJsonPath('data.reason', 'spam')
        ->assertJsonPath('message', 'You reported this already.');
});

test('a member reports an event with the same ability, and never reads its meeting link in the answer', function () {
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]))->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Members]);
    $event = Event::factory()->inSpace($space)->hostedBy($this->author)->create();
    $body = ['item_kind' => 'event', 'item_cuid' => $event->cuid, 'reason' => 'spam'];

    Sanctum::actingAs($this->c['member'], ['reports:read', 'events:write']);
    rpaReport($body)->assertForbidden();
    Sanctum::actingAs($this->c['member'], ['reports:write']);
    $created = rpaReport($body)->assertCreated()
        ->assertJsonPath('data.item_kind', 'event')
        ->assertJsonPath('data.item_cuid', $event->cuid)
        ->assertJsonPath('data.item_url', route('events.show', ['communitySlug' => $this->c['community']->slug, 'spaceSlug' => $space->slug, 'eventSlug' => $event->slug]));
    expect((string) $created->getContent())->not->toContain('meet.example.com');

    // The person withdraws it, as for every kind
    $this->deleteJson(ApiRoutes::path(ApiRoutes::COMMUNITY_REPORT, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_REPORT => $created->json('data.cuid')]))->assertNoContent();
    expect(ModerationCase::query()->count())->toBe(0);
});

test('a person who cannot read the item gets the same answer as for an item that does not exist', function () {
    $hiddenPost = Post::factory()->inSpace($this->hidden)->create(['author_id' => $this->author->id]);
    Sanctum::actingAs($this->c['member'], ['reports:write']);

    $missing = rpaReport(rpaPostBody(['item_cuid' => 'nothing-has-this-cuid']))->assertNotFound();
    $hidden = rpaReport(rpaPostBody(['item_cuid' => $hiddenPost->cuid]))->assertNotFound();

    expect($hidden->json())->toBe($missing->json())
        ->and($hidden->getContent())->not->toContain($hiddenPost->cuid)
        ->and(ModerationCase::query()->count())->toBe(0);
});

test('a report of a direct message with a token also needs messages:read: without it, the answer of an item that does not exist', function () {
    $conversation = Conversation::query()->create(['community_id' => $this->c['community']->id, 'created_by' => $this->author->id, 'direct_key' => Conversation::directKey($this->author, $this->c['member'])]);
    $conversation->participants()->attach([$this->author->id, $this->c['member']->id]);
    $message = ChatMessage::factory()->create(['space_id' => null, 'conversation_id' => $conversation->id, 'community_id' => $this->c['community']->id, 'author_id' => $this->author->id]);
    $body = ['item_kind' => 'direct_message', 'item_cuid' => $message->cuid, 'reason' => 'harassment'];

    Sanctum::actingAs($this->c['member'], ['reports:write']);
    $refused = rpaReport($body)->assertNotFound();
    $missing = rpaReport([...$body, 'item_cuid' => 'nothing-has-this-cuid'])->assertNotFound();
    expect($refused->json())->toBe($missing->json())
        ->and(ModerationCase::query()->count())->toBe(0);

    Sanctum::actingAs($this->c['member'], ['reports:write', 'messages:read']);
    rpaReport($body)->assertCreated()->assertJsonPath('data.item_kind', 'direct_message');
});

test('the answers of the refusals: 400, 403, 422 and 429', function () {
    $publicSpace = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]))->create(['visibility' => KnowiiSpaceVisibility::Public]);
    $publicPost = Post::factory()->inSpace($publicSpace)->create(['author_id' => $this->author->id]);

    Sanctum::actingAs($this->c['outsider'], ['reports:write']);
    rpaReport(rpaPostBody(['item_cuid' => $publicPost->cuid]))->assertForbidden();

    Sanctum::actingAs($this->author, ['reports:write']);
    rpaReport(rpaPostBody())->assertStatus(422)->assertJsonPath('message', 'You cannot report your own post.');

    Sanctum::actingAs($this->c['member'], ['reports:write']);
    rpaReport(['item_cuid' => $this->post->cuid, 'reason' => 'spam'])->assertStatus(400)->assertJsonValidationErrors(['item_kind']);
    rpaReport(rpaPostBody(['reason' => 'illegal', 'text' => 'A law']))->assertStatus(400)->assertJsonValidationErrors(['good_faith']);
    $ownerPost = Post::factory()->inSpace($this->space)->create(['author_id' => $this->c['owner']->id]);
    rpaReport(rpaPostBody(['item_cuid' => $ownerPost->cuid]))->assertStatus(422)
        ->assertJsonPath('message', $this->c['owner']->name.' runs this community, so its team cannot decide on what they write. To report it, write to Example Ltd (Ireland), who runs this platform: operator@example.com.');

    RateLimiter::increment('reports-daily:'.$this->c['member']->id.':'.$this->c['community']->id, 86400, 10);
    rpaReport(rpaPostBody())->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('category', 'business')
        ->assertJsonPath('message', 'You sent many reports today. You can send more tomorrow, or write to operator@example.com.');
});

test('the limit of reports in one minute answers in words for the dialog', function () {
    Sanctum::actingAs($this->c['member'], ['reports:write']);
    foreach (range(1, Constants::REPORTS_PER_MINUTE) as $i) {
        rpaReport(rpaPostBody())->assertSuccessful();
    }

    rpaReport(rpaPostBody())->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('category', 'business')
        ->assertJsonPath('message', 'You sent several reports in a short time. Wait a minute, then send again.');
});

test('a report "Against the law" answers 201 and mails the operator', function () {
    Sanctum::actingAs($this->c['member'], ['reports:write']);

    rpaReport(rpaPostBody(['reason' => 'illegal', 'text' => 'It names a home address.', 'good_faith' => true]))->assertCreated()
        ->assertJsonPath('data.good_faith', true);

    Mail::assertQueued(IllegalContentReported::class, fn (IllegalContentReported $mail): bool => $mail->hasTo('operator@example.com'));
});

test('the routes need the abilities of the reports, which a new token does not have', function () {
    expect(Jetstream::$defaultPermissions)->not->toContain('reports:read')->not->toContain('reports:write')
        ->and(Jetstream::$permissions)->toContain('reports:read', 'reports:write');

    Sanctum::actingAs($this->c['member'], ['posts:read', 'posts:write', 'communities:write', 'reports:read']);
    rpaReport(rpaPostBody())->assertForbidden();

    Sanctum::actingAs($this->c['member'], ['reports:write']);
    $report = Report::query()->where('cuid', rpaReport(rpaPostBody())->assertCreated()->json('data.cuid'))->sole();
    $this->getJson(ApiRoutes::path(ApiRoutes::USER_REPORTS))->assertForbidden();
    Sanctum::actingAs($this->c['member'], ['reports:read']);
    $this->deleteJson(ApiRoutes::path(ApiRoutes::COMMUNITY_REPORT, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_REPORT => $report->cuid]))->assertForbidden();
    $this->getJson(ApiRoutes::path(ApiRoutes::USER_REPORTS))->assertOk();
});

test('the reporter withdraws their report: 204; a report of another person is 404, a closed case 422', function () {
    $mine = Report::factory()->on(ModerationCase::factory()->onPost($this->post)->create())->by($this->c['member'])->create();
    $theirs = Report::factory()->on($mine->moderationCase)->by($this->c['moderator'])->create();
    $path = fn (Report $report) => ApiRoutes::path(ApiRoutes::COMMUNITY_REPORT, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_REPORT => $report->cuid]);
    Sanctum::actingAs($this->c['member'], ['reports:write']);

    $this->deleteJson($path($theirs))->assertNotFound();
    $this->deleteJson(ApiRoutes::path(ApiRoutes::COMMUNITY_REPORT, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_REPORT => 'nothing-has-this-cuid']))->assertNotFound();
    $this->deleteJson($path($mine))->assertNoContent();
    expect(Report::query()->whereKey($mine->id)->exists())->toBeFalse();

    $closed = Report::factory()->on(ModerationCase::factory()->onPost(Post::factory()->inSpace($this->space)->create())->kept()->create())->by($this->c['member'])->create();
    $this->deleteJson($path($closed))->assertStatus(422)->assertJsonPath('message', 'This report is closed. It can no longer be withdrawn.');
});

test('the own list: the reports of the person in every community, newest first, with the result and nothing of the others', function () {
    $other = communityWithMembers();
    $other['community']->users()->attach($this->c['member'], ['role' => KnowiiCommunityMemberRole::Member]);
    $open = ModerationCase::factory()->onPost($this->post)->create();
    $kept = ModerationCase::factory()->onPost(Post::factory()->create(['community_id' => $other['community']->id]))->kept($this->c['owner'])->create(['community_id' => $other['community']->id]);
    $first = Report::factory()->on($kept)->by($this->c['member'])->create(['created_at' => now()->subDay()]);
    $second = Report::factory()->on($open)->by($this->c['member'])->create(['text' => 'Mine']);
    // The report of another person on the same case
    $someone = Report::factory()->on($open)->by($this->c['moderator'])->create(['text' => 'Theirs']);
    Sanctum::actingAs($this->c['member'], ['reports:read']);

    $response = $this->getJson(ApiRoutes::path(ApiRoutes::USER_REPORTS).'?limit=10')->assertOk();

    expect(array_column($response->json('data'), 'cuid'))->toBe([$second->cuid, $first->cuid])
        ->and(array_column($response->json('data'), 'result'))->toBe(['open', 'kept'])
        ->and($response->json('metadata.pagination.totalCount'))->toBe(2)
        ->and($response->getContent())->not->toContain($someone->cuid)
        ->and($response->getContent())->not->toContain('Theirs')
        ->and($response->getContent())->not->toContain($this->c['moderator']->cuid)
        ->and($response->getContent())->not->toContain($this->c['owner']->cuid);
});
