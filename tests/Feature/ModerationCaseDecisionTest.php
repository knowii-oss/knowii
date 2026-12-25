<?php

use App\ApiRoutes;
use App\Contracts\Chat\DeletesChatMessages;
use App\Contracts\Reports\DecidesModerationCases;
use App\Contracts\Reports\ReportsContent;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiReportResult;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Conversations\ConversationChanged;
use App\Events\ModerationCases\ModerationCasesChanged;
use App\Events\Spaces\SpaceContentChanged;
use App\Exceptions\ConflictException;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\CommunityJoinBlock;
use App\Models\CommunityResource;
use App\Models\Conversation;
use App\Models\Event as EventModel;
use App\Models\EventAnswer;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\Resource;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Events\GateEvaluated;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The team decides on a moderation case (#1394, slice R2b of the reports design): keep, remove the content through the
 * delete of a moderator, remove the member, the rule and the note, one decision per case, and who may decide.
 */

beforeEach(function () {
    Mail::fake();
    $this->c = communityWithMembers();
    $community = $this->c['community'];
    $this->author = User::factory()->withUserProfile()->create(['name' => 'Aurelia Authorname']);
    $this->reporter = User::factory()->withUserProfile()->create();
    $this->other = User::factory()->withUserProfile()->create();
    foreach ([$this->author, $this->reporter, $this->other] as $user) {
        $community->users()->attach($user, ['role' => KnowiiCommunityMemberRole::Member]);
    }
    $group = SpaceGroup::factory()->create(['community_id' => $community->id]);
    $space = fn (KnowiiSpaceType $type) => Space::factory()->inGroup($group)
        ->create(['type' => $type, 'visibility' => KnowiiSpaceVisibility::Members, 'posting_policy' => KnowiiSpacePostingPolicy::Members]);
    $this->discussion = $space(KnowiiSpaceType::Discussion);
    $this->chat = $space(KnowiiSpaceType::Chat);
    $this->resources = $space(KnowiiSpaceType::Resources);
    $this->events = $space(KnowiiSpaceType::Events);
});

/**
 * The item of the kind, written by the author (or the given person), reported by the reporter: its open case
 *
 * @return array{0: ModerationCase, 1: Post|Comment|ChatMessage|CommunityResource|EventModel|User}
 */
function mcdReported(string $kind, ?User $author = null): array
{
    $test = test();
    $author ??= $test->author;
    $item = match ($kind) {
        'post' => Post::factory()->inSpace($test->discussion)->create(['author_id' => $author->id, 'title' => 'A loud post', 'body' => 'Buy now']),
        'comment' => Comment::factory()->onPost(Post::factory()->inSpace($test->discussion)->create(['author_id' => $test->other->id]))->create(['author_id' => $author->id, 'body' => 'A rude comment']),
        'chat_message' => ChatMessage::factory()->inSpace($test->chat)->create(['author_id' => $author->id, 'body' => 'A rude message']),
        'resource' => CommunityResource::factory()->create([
            'space_id' => $test->resources->id, 'community_id' => $test->c['community']->id, 'curator_id' => $author->profile->id,
            'name' => 'A scam site', 'description' => 'It sells nothing', 'resource_id' => Resource::factory()->create(['url' => 'https://scam.example/offer'])->id,
        ]),
        'event' => EventModel::factory()->inSpace($test->events)->hostedBy($author)->create(['title' => 'A free seminar', 'body' => 'Bring your bank card']),
        'profile' => $author,
        // A message of a new conversation of the author and the reporter
        'direct_message' => (function () use ($test, $author): ChatMessage {
            $conversation = Conversation::query()->create(['community_id' => $test->c['community']->id, 'created_by' => $author->id]);
            $conversation->participants()->attach([$author->id, $test->reporter->id]);

            return ChatMessage::factory()->create(['space_id' => null, 'conversation_id' => $conversation->id, 'community_id' => $test->c['community']->id, 'author_id' => $author->id, 'body' => 'A private threat']);
        })(),
    };
    $report = app(ReportsContent::class)->report($test->reporter, $test->c['community'], ['item_kind' => $kind, 'item_cuid' => $item->cuid, 'reason' => 'spam']);

    return [$report->moderationCase, $item];
}

/**
 * @param  array<string, mixed>  $body
 * @param  list<string>  $abilities
 */
function mcdDecide(User $user, string $caseCuid, array $body, array $abilities = ['moderation:write']): TestResponse
{
    $test = test();
    Sanctum::actingAs($user, $abilities);

    return $test->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MODERATION_CASE_DECISION, [
        ApiRoutes::PARAM_COMMUNITY => $test->c['community']->cuid, ApiRoutes::PARAM_MODERATION_CASE => $caseCuid,
    ]), $body);
}

function mcdManageMembers(bool $allowed): void
{
    test()->c['community']->forceFill(['moderator_permissions' => [...KnowiiModeratorPermission::defaults(), KnowiiModeratorPermission::ManageMembers->value => $allowed]])->save();
}

test('keep: the case closes as decided by the person, the item stays, and the reporter reads "Kept"', function () {
    [$case, $post] = mcdReported('post');

    $response = mcdDecide($this->c['moderator'], $case->cuid, ['content_action' => 'kept'])->assertOk();

    $case->refresh();
    expect($case->status)->toBe(KnowiiModerationCaseStatus::Decided)
        ->and($case->content_action?->value)->toBe('kept')
        ->and($case->member_removed)->toBeFalse()
        ->and($case->ground)->toBeNull()
        ->and($case->note)->toBeNull()
        ->and($case->decided_by)->toBe($this->c['moderator']->id)
        ->and($case->decided_at)->not->toBeNull()
        ->and($case->closed_at)->not->toBeNull()
        ->and($case->resultForReporter())->toBe(KnowiiReportResult::Kept)
        ->and(Post::query()->whereKey($post->id)->whereNull('deleted_at')->exists())->toBeTrue();
    $response->assertJsonPath('data.cuid', $case->cuid)
        ->assertJsonPath('data.status', 'decided')
        ->assertJsonPath('data.content_action', 'kept')
        ->assertJsonPath('data.decided_by.cuid', $this->c['moderator']->cuid)
        ->assertJsonPath('data.content_copy', 'Buy now');
});

test('remove: each kind goes through the delete of a moderator, and the case keeps the rule and the note', function (string $kind, Closure $isRemoved) {
    [$case, $item] = mcdReported($kind);

    mcdDecide($this->c['moderator'], $case->cuid, ['content_action' => 'removed', 'ground' => 'policy_spam', 'note' => "Same link\nin every space"])->assertOk();

    $case->refresh();
    expect($isRemoved($item))->toBeTrue()
        ->and($case->status)->toBe(KnowiiModerationCaseStatus::Decided)
        ->and($case->content_action?->value)->toBe('removed')
        ->and($case->ground?->value)->toBe('policy_spam')
        ->and($case->note)->toBe("Same link\nin every space")
        // The case keeps the author and the copy: the record of the decision
        ->and($case->author_id)->toBe($this->author->id)
        ->and($case->content_copy)->not->toBeNull()
        ->and($case->resultForReporter())->toBe(KnowiiReportResult::Removed);
})->with([
    'a post' => ['post', fn (Post $post) => ! Post::query()->whereKey($post->id)->exists()],
    'a comment' => ['comment', fn (Comment $comment) => ! Comment::query()->whereKey($comment->id)->exists()],
    'a chat message, as a marker' => ['chat_message', fn (ChatMessage $message) => ChatMessage::query()->whereKey($message->id)->whereNotNull('deleted_at')->where('body', '')->exists()],
    'a resource' => ['resource', fn (CommunityResource $resource) => ! CommunityResource::query()->whereKey($resource->id)->exists()],
    'an event' => ['event', fn (EventModel $event) => ! EventModel::query()->whereKey($event->id)->exists()],
    'a direct message, as a marker' => ['direct_message', fn (ChatMessage $message) => ChatMessage::query()->whereKey($message->id)->whereNotNull('deleted_at')->where('body', '')->exists()],
]);

test('a removed direct message reaches its conversation live as a deleted message; the case keeps its copy', function () {
    Event::fake([ConversationChanged::class, ModerationCasesChanged::class]);
    [$case, $message] = mcdReported('direct_message');

    mcdDecide($this->c['admin'], $case->cuid, ['content_action' => 'removed', 'ground' => 'policy_harassment'])->assertOk();

    expect($case->refresh()->content_copy)->toBe('A private threat')
        ->and($case->source->value)->toBe('report');
    Event::assertDispatched(ConversationChanged::class, fn (ConversationChanged $event): bool => $event->name === ConversationChanged::MESSAGE_DELETED && $event->messageCuid === $message->cuid);
});

test('the delete route of a conversation still refuses the team: only the decision on a report removes a direct message', function () {
    [, $message] = mcdReported('direct_message');
    $conversation = $message->conversation ?? throw new RuntimeException('no conversation');
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_CONVERSATION_MESSAGE, [
        ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_CONVERSATION => $conversation->cuid, ApiRoutes::PARAM_MESSAGE => $message->cuid,
    ]);

    foreach (['owner', 'admin', 'moderator'] as $role) {
        Sanctum::actingAs($this->c[$role], ['messages:read', 'messages:write']);
        $this->deleteJson($path)->assertForbidden();
    }
    expect($message->refresh()->isDeleted())->toBeFalse();
});

test('the removal of a direct message for a decision checks the case before it changes anything', function () {
    [$case, $message] = mcdReported('direct_message');
    [$otherCase] = mcdReported('direct_message', $this->other);
    $remover = app(DeletesChatMessages::class);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message;
    });

    // The case of another message, a person who may not decide on the case, and a case that is no longer open
    expect(fn () => $remover->removeByDecision($this->c['admin'], $message, $otherCase))->toThrow(AuthorizationException::class)
        ->and(fn () => $remover->removeByDecision($this->c['member'], $message, $case))->toThrow(AuthorizationException::class)
        ->and(fn () => $remover->removeByDecision($this->author, $message, $case))->toThrow(AuthorizationException::class);
    // A message that is already a marker, and a line "left the conversation", on their open case
    [$markerCase, $marker] = mcdReported('direct_message', $this->other);
    $marker->update(['deleted_at' => now(), 'body' => '']);
    [$noticeCase, $notice] = mcdReported('direct_message', $this->other);
    $notice->update(['notice' => 'left', 'body' => '']);
    $markerUpdatedAt = $marker->refresh()->updated_at;
    expect(fn () => $remover->removeByDecision($this->c['admin'], $marker, $markerCase))->toThrow(AuthorizationException::class)
        ->and(fn () => $remover->removeByDecision($this->c['admin'], $notice, $noticeCase))->toThrow(AuthorizationException::class)
        ->and($notice->refresh()->isDeleted())->toBeFalse()
        ->and($marker->refresh()->updated_at?->equalTo($markerUpdatedAt))->toBeTrue();
    $case->forceFill(['status' => KnowiiModerationCaseStatus::Gone, 'closed_at' => now(), 'content_title' => null, 'content_copy' => null, 'content_copied_at' => null])->save();
    expect(fn () => $remover->removeByDecision($this->c['admin'], $message, $case))->toThrow(AuthorizationException::class)
        ->and($message->refresh()->isDeleted())->toBeFalse()
        ->and($logged)->not->toContain('Chat message deleted');
});

test('a post with a comment of another person stays as a marker, or goes with its discussion on request', function () {
    [$case, $post] = mcdReported('post');
    $comment = Comment::factory()->onPost($post)->create(['author_id' => $this->other->id]);
    [$second, $secondPost] = mcdReported('post');
    $secondComment = Comment::factory()->onPost($secondPost)->create(['author_id' => $this->other->id]);

    mcdDecide($this->c['admin'], $case->cuid, ['content_action' => 'removed', 'ground' => 'policy_spam'])->assertOk();
    mcdDecide($this->c['admin'], $second->cuid, ['content_action' => 'removed', 'delete_replies' => true, 'ground' => 'policy_spam'])->assertOk();

    expect(Post::query()->whereKey($post->id)->whereNotNull('deleted_at')->exists())->toBeTrue()
        ->and(Comment::query()->whereKey($comment->id)->exists())->toBeTrue()
        ->and($case->refresh()->content_action?->value)->toBe('removed')
        ->and(Post::query()->whereKey($secondPost->id)->exists())->toBeFalse()
        ->and(Comment::query()->whereKey($secondComment->id)->exists())->toBeFalse()
        ->and($second->refresh()->content_action?->value)->toBe('removed_with_replies');
});

test('a comment with a reply of another person stays as a marker, or goes with its replies on request', function () {
    [$case, $comment] = mcdReported('comment');
    $reply = Comment::factory()->replyTo($comment)->create(['author_id' => $this->other->id]);
    [$second, $secondComment] = mcdReported('comment');
    $secondReply = Comment::factory()->replyTo($secondComment)->create(['author_id' => $this->other->id]);

    mcdDecide($this->c['moderator'], $case->cuid, ['content_action' => 'removed', 'ground' => 'policy_harassment'])->assertOk();
    mcdDecide($this->c['moderator'], $second->cuid, ['content_action' => 'removed', 'delete_replies' => true, 'ground' => 'policy_harassment'])->assertOk();

    expect(Comment::query()->whereKey($comment->id)->whereNotNull('deleted_at')->exists())->toBeTrue()
        ->and(Comment::query()->whereKey($reply->id)->exists())->toBeTrue()
        ->and(Comment::query()->whereKey($secondComment->id)->exists())->toBeFalse()
        ->and(Comment::query()->whereKey($secondReply->id)->exists())->toBeFalse()
        ->and($second->refresh()->content_action?->value)->toBe('removed_with_replies');
});

test('remove the member with the content: the member leaves the community and cannot join again by themself', function () {
    [$case, $post] = mcdReported('post');

    mcdDecide($this->c['admin'], $case->cuid, ['content_action' => 'removed', 'remove_member' => true, 'ground' => 'community_rules', 'note' => 'Rule 3: no selling.'], ['moderation:write', 'communities:write'])->assertOk();

    $case->refresh();
    expect($this->author->fresh()?->belongsToCommunity($this->c['community']))->toBeFalse()
        ->and(CommunityJoinBlock::query()->where('community_id', $this->c['community']->id)->where('user_id', $this->author->id)->exists())->toBeTrue()
        ->and(Post::query()->whereKey($post->id)->exists())->toBeFalse()
        ->and($case->member_removed)->toBeTrue()
        ->and($case->content_action?->value)->toBe('removed')
        ->and($case->note)->toBe('Rule 3: no selling.');
});

test('keep the item and remove its author: the reporter reads that the author was removed, also in their list', function () {
    [$case, $post] = mcdReported('post');
    [$removed] = mcdReported('comment', $this->other);

    mcdDecide($this->c['admin'], $case->cuid, ['content_action' => 'kept', 'remove_member' => true, 'ground' => 'policy_harassment'], ['moderation:write', 'communities:write'])
        ->assertOk()
        // The team reads the same words in the case
        ->assertJsonPath('data.result', 'Kept, and the author was removed from the community');
    mcdDecide($this->c['admin'], $removed->cuid, ['content_action' => 'removed', 'remove_member' => true, 'ground' => 'policy_spam'], ['moderation:write', 'communities:write'])->assertOk();

    expect($case->refresh()->resultForReporter())->toBe(KnowiiReportResult::KeptMemberRemoved)
        ->and(KnowiiReportResult::KeptMemberRemoved->label())->toBe('Kept, and the author was removed from the community')
        ->and($removed->refresh()->resultForReporter())->toBe(KnowiiReportResult::Removed)
        ->and(Post::query()->whereKey($post->id)->whereNull('deleted_at')->exists())->toBeTrue();
    Sanctum::actingAs($this->reporter, ['reports:read']);
    $results = collect($this->getJson(ApiRoutes::path(ApiRoutes::USER_REPORTS))->assertOk()->json('data'))->pluck('result', 'item_cuid');
    expect($results[$post->cuid])->toBe('kept_member_removed');
    mcdDecide($this->c['admin'], $case->cuid, ['content_action' => 'kept'])
        ->assertStatus(409)
        ->assertJsonPath('message', $this->c['admin']->name.' decided already: Kept, and the author was removed from the community.');
});

test('a profile: keep it, or remove the member; its content is never "removed"', function () {
    [$kept] = mcdReported('profile', $this->other);
    [$case] = mcdReported('profile');

    mcdDecide($this->c['admin'], $case->cuid, ['content_action' => 'removed', 'ground' => 'policy_impersonation'])->assertStatus(400);
    mcdDecide($this->c['admin'], $kept->cuid, ['content_action' => 'kept'])->assertOk();
    mcdDecide($this->c['admin'], $case->cuid, ['content_action' => 'kept', 'remove_member' => true, 'ground' => 'policy_impersonation'], ['moderation:write', 'communities:write'])->assertOk();

    $case->refresh();
    expect($kept->refresh()->resultForReporter())->toBe(KnowiiReportResult::Kept)
        ->and($case->member_removed)->toBeTrue()
        ->and($case->content_action?->value)->toBe('kept')
        ->and($case->resultForReporter())->toBe(KnowiiReportResult::RemovedFromCommunity)
        ->and($this->author->fresh()?->belongsToCommunity($this->c['community']))->toBeFalse();
});

test('remove the member needs "manage members" and, with a token, communities:write; a refusal changes nothing', function () {
    [$case, $post] = mcdReported('post');
    $body = ['content_action' => 'removed', 'remove_member' => true, 'ground' => 'policy_spam'];
    $unchanged = function () use ($case, $post): void {
        expect($case->fresh()?->status)->toBe(KnowiiModerationCaseStatus::Open)
            ->and(Post::query()->whereKey($post->id)->exists())->toBeTrue()
            ->and($this->author->fresh()?->belongsToCommunity($this->c['community']))->toBeTrue();
    };

    // The refusal comes before anything changes: no delete starts, also one that a rollback would undo
    $deletes = [];
    Event::listen(MessageLogged::class, function (MessageLogged $logged) use (&$deletes): void {
        if (str_starts_with($logged->message, 'Post deleted')) {
            $deletes[] = $logged->message;
        }
    });

    // A moderator without "manage members"
    mcdDecide($this->c['moderator'], $case->cuid, $body, ['moderation:write', 'communities:write'])->assertForbidden();
    $unchanged();

    // A token without communities:write, for a person who may remove the member
    mcdDecide($this->c['admin'], $case->cuid, $body, ['moderation:write'])->assertForbidden();
    $unchanged();
    expect($deletes)->toBe([]);

    // A moderator with "manage members"
    mcdManageMembers(true);
    mcdDecide($this->c['moderator'], $case->cuid, $body, ['moderation:write', 'communities:write'])->assertOk();
    expect($case->fresh()?->member_removed)->toBeTrue();
});

test('one decision per case: a second decision answers 409 with who decided, and changes nothing', function () {
    [$case, $post] = mcdReported('post');

    mcdDecide($this->c['moderator'], $case->cuid, ['content_action' => 'kept'])->assertOk();
    $second = mcdDecide($this->c['admin'], $case->cuid, ['content_action' => 'removed', 'ground' => 'policy_spam'])->assertStatus(409);

    expect($second->json('message'))->toBe($this->c['moderator']->name.' decided already: Kept.')
        ->and($case->refresh()->decided_by)->toBe($this->c['moderator']->id)
        ->and($case->content_action?->value)->toBe('kept')
        ->and(Post::query()->whereKey($post->id)->exists())->toBeTrue();
});

test('two deciders at once: the second one reads the locked row, not the case that it loaded, and gets the conflict', function () {
    [$case, $post] = mcdReported('post');
    // Both people load the open case; the first one decides
    $seenBySecond = ModerationCase::query()->findOrFail($case->id);
    app(DecidesModerationCases::class)->decide($this->c['moderator'], $this->c['community'], ModerationCase::query()->findOrFail($case->id), ['content_action' => 'kept']);

    expect(fn () => app(DecidesModerationCases::class)->decide($this->c['admin'], $this->c['community'], $seenBySecond, ['content_action' => 'removed', 'ground' => 'policy_spam']))
        ->toThrow(ConflictException::class, $this->c['moderator']->name.' decided already: Kept.')
        ->and(Post::query()->whereKey($post->id)->exists())->toBeTrue()
        ->and($case->refresh()->decided_by)->toBe($this->c['moderator']->id);
});

test('the decision reads the case with a row lock inside its transaction, before it removes or writes anything', function () {
    [$case] = mcdReported('post');
    $baseLevel = DB::transactionLevel();
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements) {
        $statements[] = ['sql' => strtolower($query->sql), 'level' => DB::transactionLevel()];
    });

    mcdDecide($this->c['admin'], $case->cuid, ['content_action' => 'removed', 'ground' => 'policy_spam'])->assertOk();

    $first = fn (string $pattern): ?int => array_key_first(array_filter($statements, static fn (array $statement): bool => preg_match($pattern, $statement['sql']) === 1));
    $lock = $first('/^select .* from "moderation_cases" where .* for update$/');
    $removal = $first('/^(delete from|update) "posts"/');
    $decision = $first('/^update "moderation_cases"/');

    expect($lock)->not->toBeNull('the decision reads the case without a row lock')
        ->and($statements[$lock]['level'] ?? 0)->toBeGreaterThan($baseLevel)
        ->and($removal)->toBeGreaterThan($lock)
        ->and($decision)->toBeGreaterThan($lock)
        ->and($statements[$decision]['level'] ?? 0)->toBe($statements[$lock]['level'] ?? -1);
});

test('a decided case that the person may not read answers as a case that does not exist, without who decided', function () {
    [$ofMember] = mcdReported('post');
    $otherModerator = User::factory()->withUserProfile()->create();
    $this->c['community']->users()->attach($otherModerator, ['role' => KnowiiCommunityMemberRole::Moderator]);
    [$ofModerator] = mcdReported('post', $otherModerator);
    mcdDecide($this->c['admin'], $ofMember->cuid, ['content_action' => 'kept'])->assertOk();
    mcdDecide($this->c['admin'], $ofModerator->cuid, ['content_action' => 'kept'])->assertOk();
    $missing = mcdDecide($this->c['moderator'], 'nothing-has-this-cuid', ['content_action' => 'kept'])->assertNotFound();

    foreach ([[$this->c['member'], $ofMember], [$this->c['moderator'], $ofModerator]] as [$person, $case]) {
        $answer = mcdDecide($person, $case->cuid, ['content_action' => 'kept'])->assertNotFound();
        expect($answer->json())->toBe($missing->json())
            ->and(str_contains((string) $answer->getContent(), $this->c['admin']->name))->toBeFalse('the answer names who decided');
    }
});

test('a case that closed without a decision answers 409 too', function () {
    [$case, $post] = mcdReported('post');
    $case->forceFill(['status' => 'gone', 'content_title' => null, 'content_copy' => null, 'closed_at' => now()])->save();

    expect(mcdDecide($this->c['admin'], $case->cuid, ['content_action' => 'kept'])->assertStatus(409)->json('message'))->toBe('This report is closed already: No longer there.');
});

test('the rule and the note: required for a removal, the note for two rules, and refused on a keep', function (array $body) {
    [$case, $post] = mcdReported('post');

    mcdDecide($this->c['admin'], $case->cuid, $body)->assertStatus(400);

    expect($case->fresh()?->status)->toBe(KnowiiModerationCaseStatus::Open)
        ->and(Post::query()->whereKey($post->id)->exists())->toBeTrue();
})->with([
    'no action' => [[]],
    'another action' => [['content_action' => 'hidden']],
    'a removal without a rule' => [['content_action' => 'removed']],
    'a rule that does not exist' => [['content_action' => 'removed', 'ground' => 'too_loud']],
    'illegal content without a note' => [['content_action' => 'removed', 'ground' => 'policy_illegal']],
    'a rule of the community without a note' => [['content_action' => 'removed', 'ground' => 'community_rules', 'note' => "  \n "]],
    'a note that is too long' => [['content_action' => 'removed', 'ground' => 'policy_spam', 'note' => str_repeat('a', 1001)]],
    'a rule on a keep' => [['content_action' => 'kept', 'ground' => 'policy_spam']],
    'a note on a keep' => [['content_action' => 'kept', 'note' => 'Nothing wrong here']],
    'the replies on a keep' => [['content_action' => 'kept', 'delete_replies' => true]],
    'remove_member that is not a boolean' => [['content_action' => 'kept', 'remove_member' => 'maybe']],
    'a removal of the member without a rule' => [['content_action' => 'kept', 'remove_member' => true]],
]);

test('a chat message, a resource and an event have no option for their replies', function (string $kind) {
    [$case] = mcdReported($kind);

    mcdDecide($this->c['admin'], $case->cuid, ['content_action' => 'removed', 'delete_replies' => true, 'ground' => 'policy_spam'])->assertStatus(400);

    expect($case->fresh()?->status)->toBe(KnowiiModerationCaseStatus::Open);
})->with(['chat_message', 'resource', 'event']);

test('the team removes an event that a member plans to attend in one step', function () {
    [$case, $event] = mcdReported('event');
    EventAnswer::factory()->to($event)->of($this->other)->yes()->create();

    mcdDecide($this->c['moderator'], $case->cuid, ['content_action' => 'removed', 'ground' => 'policy_spam'])->assertOk();

    expect($event->fresh())->toBeNull()
        ->and($case->refresh()->resultForReporter())->toBe(KnowiiReportResult::Removed);
});

test('the author of the case is the host at the first report: this person reads the statement, also after a change of the host', function () {
    [$case, $event] = mcdReported('event');
    $event->update(['host_id' => $this->other->id]);

    mcdDecide($this->c['moderator'], $case->cuid, ['content_action' => 'removed', 'ground' => 'policy_spam'])->assertOk();

    expect($event->fresh())->toBeNull()
        ->and($case->refresh()->author_id)->toBe($this->author->id)
        ->and(ModerationCase::query()->decisionsAbout($this->author)->pluck('id')->all())->toBe([$case->id])
        ->and(ModerationCase::query()->decisionsAbout($this->other)->count())->toBe(0);
});

test('a decision on an event asks a rank above the author of the case and above the host of today', function () {
    [$case, $event] = mcdReported('event');
    $event->update(['host_id' => $this->c['admin']->id]);
    $remove = ['content_action' => 'removed', 'ground' => 'policy_spam'];

    mcdDecide($this->c['moderator'], $case->cuid, $remove)->assertNotFound();
    mcdDecide($this->c['moderator'], $case->cuid, ['content_action' => 'kept'])->assertNotFound();
    mcdDecide($this->c['admin'], $case->cuid, $remove)->assertNotFound();
    expect($event->fresh())->not->toBeNull()->and($case->fresh()?->isOpen())->toBeTrue();

    mcdDecide($this->c['owner'], $case->cuid, $remove)->assertOk();
    expect($event->fresh())->toBeNull();
});

test('the rank above the host is read on the locked event: a host who changes at the same moment stops the removal', function () {
    [$case, $event] = mcdReported('event');
    $steps = [];
    Event::listen(GateEvaluated::class, function (GateEvaluated $gate) use (&$steps, $event): void {
        if ($gate->ability === 'decide') {
            // Another host, after the first check of the right and before the lock
            if ($steps === []) {
                EventModel::query()->findOrFail($event->id)->update(['host_id' => $this->c['admin']->id]);
            }
            $steps[] = 'right';
        }
    });
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$steps): void {
        if (str_contains($query->sql, 'from "events"') && str_contains($query->sql, 'for update')) {
            $steps[] = 'lock';
        }
    });

    mcdDecide($this->c['moderator'], $case->cuid, ['content_action' => 'removed', 'ground' => 'policy_spam'])->assertForbidden();

    expect($steps)->toBe(['right', 'lock', 'right'])
        ->and($event->fresh())->not->toBeNull()
        ->and($case->fresh()?->isOpen())->toBeTrue();
});

test('an event that its host put back to draft: the team still decides on its case, and a moderator reads the copy only', function () {
    [$case, $event] = mcdReported('event');
    $event->update(['state' => KnowiiEventState::Draft, 'body' => 'A new text of the draft']);
    $current = function (User $reader) use ($case): array {
        Sanctum::actingAs($reader, ['moderation:read']);

        return $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MODERATION_CASE, [
            ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_MODERATION_CASE => $case->cuid,
        ]))->assertOk()->json('data.current');
    };

    expect($current($this->c['moderator']))->toBe(['is_marker' => false, 'title' => null, 'copy' => null, 'changed' => false, 'url' => null, 'replies_count' => null])
        ->and($current($this->c['admin']))->toMatchArray(['title' => 'A free seminar', 'changed' => true])
        ->and($current($this->c['admin'])['copy'])->toContain('A new text of the draft')
        ->and($current($this->c['admin'])['url'])->toContain($event->slug);

    mcdDecide($this->c['moderator'], $case->cuid, ['content_action' => 'removed', 'ground' => 'policy_spam'])->assertOk();
    expect($event->fresh())->toBeNull();
});

test('the rank of the host decides who decides on the event; the people of the space learn the removal live', function () {
    [$ofModerator] = mcdReported('event', $this->c['moderator']);
    [$ofMember, $event] = mcdReported('event');
    Event::fake([SpaceContentChanged::class]);

    mcdDecide($this->c['moderator'], $ofModerator->cuid, ['content_action' => 'removed', 'ground' => 'policy_spam'])->assertNotFound();
    mcdDecide($this->c['moderator'], $ofMember->cuid, ['content_action' => 'removed', 'ground' => 'policy_spam'])->assertOk();

    Event::assertDispatchedTimes(SpaceContentChanged::class, 1);
    Event::assertDispatched(SpaceContentChanged::class, fn (SpaceContentChanged $change) => $change->broadcastAs() === SpaceContentChanged::EVENT_DELETED && in_array($event->cuid, $change->broadcastWith(), true));
});

test('a person who may not read the case gets the answer of a case that does not exist', function () {
    [$ofModerator] = mcdReported('post', $this->c['moderator']);
    [$ofMember] = mcdReported('post');
    $missing = mcdDecide($this->c['moderator'], 'nothing-has-this-cuid', ['content_action' => 'kept'])->assertNotFound();

    // A moderator on the content of another moderator, and a member
    expect(mcdDecide($this->c['moderator'], $ofModerator->cuid, ['content_action' => 'kept'])->assertNotFound()->json())->toBe($missing->json())
        ->and(mcdDecide($this->c['member'], $ofMember->cuid, ['content_action' => 'kept'])->assertNotFound()->json())->toBe($missing->json())
        ->and($ofModerator->fresh()?->status)->toBe(KnowiiModerationCaseStatus::Open)
        ->and($ofMember->fresh()?->status)->toBe(KnowiiModerationCaseStatus::Open);

    // A token without moderation:write
    mcdDecide($this->c['admin'], $ofMember->cuid, ['content_action' => 'kept'], ['moderation:read'])->assertForbidden();
    expect($ofMember->fresh()?->status)->toBe(KnowiiModerationCaseStatus::Open);
});

test('an item that went or became a marker before the decision: 422, and the case waits for the nightly close', function () {
    [$deleted, $post] = mcdReported('post');
    [$marked, $message] = mcdReported('chat_message');
    $post->delete();
    $message->forceFill(['deleted_at' => now(), 'body' => ''])->save();

    expect(mcdDecide($this->c['admin'], $deleted->cuid, ['content_action' => 'kept'])->assertStatus(422)->json('message'))->toBe('This post is no longer there.')
        ->and(mcdDecide($this->c['admin'], $marked->cuid, ['content_action' => 'removed', 'ground' => 'policy_spam'])->assertStatus(422)->json('message'))->toBe('This chat message is no longer there.')
        ->and($deleted->fresh()?->status)->toBe(KnowiiModerationCaseStatus::Open)
        ->and($marked->fresh()?->status)->toBe(KnowiiModerationCaseStatus::Open);
});

test('the profile of a person who left the community: the team keeps it, and cannot remove them', function () {
    [$case] = mcdReported('profile');
    $this->c['community']->users()->detach($this->author->id);

    $removal = mcdDecide($this->c['admin'], $case->cuid, ['content_action' => 'kept', 'remove_member' => true, 'ground' => 'policy_spam'], ['moderation:write', 'communities:write'])->assertStatus(422);
    expect($removal->json('message'))->toBe('Aurelia Authorname is no longer a member of this community.')
        ->and($case->fresh()?->status)->toBe(KnowiiModerationCaseStatus::Open);

    mcdDecide($this->c['admin'], $case->cuid, ['content_action' => 'kept'])->assertOk();
    expect($case->fresh()?->resultForReporter())->toBe(KnowiiReportResult::Kept);
});

test('the people who may decide on the case get a live update of their queue', function () {
    [$case] = mcdReported('post');
    Event::fake([ModerationCasesChanged::class]);

    mcdDecide($this->c['moderator'], $case->cuid, ['content_action' => 'kept'])->assertOk();

    Event::assertDispatchedTimes(ModerationCasesChanged::class, 1);
    Event::assertDispatched(ModerationCasesChanged::class, fn (ModerationCasesChanged $event) => $event->communityCuid === $this->c['community']->cuid
        && collect($event->userCuids)->sort()->values()->all() === collect([$this->c['owner']->cuid, $this->c['admin']->cuid, $this->c['moderator']->cuid])->sort()->values()->all());
});

test('the decided case is an earlier decision on the next case of the item', function () {
    [$case, $post] = mcdReported('post');
    mcdDecide($this->c['admin'], $case->cuid, ['content_action' => 'kept'])->assertOk();
    $post->forceFill(['body' => 'Buy now, really', 'edited_at' => now()->addMinute()])->save();
    $this->travel(2)->minutes();

    // A report after the edit opens a new case
    $again = app(ReportsContent::class)->report($this->reporter, $this->c['community'], ['item_kind' => 'post', 'item_cuid' => $post->cuid, 'reason' => 'spam'])->moderationCase;
    Sanctum::actingAs($this->c['admin'], ['moderation:read']);
    $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MODERATION_CASE, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_MODERATION_CASE => $again->cuid]))
        ->assertOk()
        ->assertJsonPath('data.earlier_decisions.0.cuid', $case->cuid)
        ->assertJsonPath('data.earlier_decisions.0.decided_by.cuid', $this->c['admin']->cuid);
});
