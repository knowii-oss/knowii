<?php

use App\ApiRoutes;
use App\Contracts\Chat\DeletesChatMessages;
use App\Contracts\Comments\DeletesComments;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Contracts\Events\DeletesEvents;
use App\Contracts\Posts\DeletesPosts;
use App\Contracts\Reports\ClosesModerationCases;
use App\Contracts\Reports\DecidesModerationCases;
use App\Contracts\Reports\ReportsContent;
use App\Contracts\Resources\DeletesCommunityResources;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiModerationGround;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiReportItemKind;
use App\Enums\KnowiiReportResult;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\ModerationCases\ModerationCasesChanged;
use App\Events\Spaces\SpaceContentChanged;
use App\Exceptions\BusinessException;
use App\Exceptions\ConflictException;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\CommunityJoinBlock;
use App\Models\CommunityResource;
use App\Models\Event as EventModel;
use App\Models\EventAnswer;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\Resource;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\ReportableItems;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Events\GateEvaluated;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * A person of the team removes content or a member outside the queue (#1394, slice R5 of the reports design, decision 15):
 * the rule and the note, the decided case with the source `team`, and the open report that the removal decides.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->reporter = User::factory()->withUserProfile()->create();
    $this->c['community']->users()->attach($this->reporter, ['role' => KnowiiCommunityMemberRole::Member]);
    $group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    $space = fn (KnowiiSpaceType $type) => Space::factory()->inGroup($group)->create(['type' => $type, 'visibility' => KnowiiSpaceVisibility::Members]);
    $this->discussion = $space(KnowiiSpaceType::Discussion);
    $this->chat = $space(KnowiiSpaceType::Chat);
    $this->resources = $space(KnowiiSpaceType::Resources);
    $this->events = $space(KnowiiSpaceType::Events);
});

// The deletes of what a member wrote: a comment has a route on a post, on a resource and on an event
const TRM_KINDS = ['post', 'comment', 'resource_comment', 'event_comment', 'chat_message', 'resource', 'event'];

/**
 * The check of the right to remove the item: the policy of the delete for a resource and an event, the right to decide for
 * the others
 */
function trmAbility(string $kind): string
{
    return in_array($kind, ['resource', 'event'], true) ? 'delete' : 'decide';
}

function trmKind(string $kind): string
{
    return str_ends_with($kind, '_comment') ? 'comment' : $kind;
}

/**
 * An item of the kind that the person wrote
 */
function trmItem(string $kind, User $author): Post|Comment|ChatMessage|CommunityResource|EventModel
{
    $test = test();

    return match ($kind) {
        'post' => Post::factory()->inSpace($test->discussion)->create(['author_id' => $author->id]),
        'comment' => Comment::factory()->onPost(Post::factory()->inSpace($test->discussion)->create(['author_id' => $test->reporter->id]))->create(['author_id' => $author->id]),
        'resource_comment' => Comment::factory()->create(['post_id' => null, 'community_id' => $test->c['community']->id, 'author_id' => $author->id, 'community_resource_id' => trmItem('resource', $test->reporter)->id]),
        'event_comment' => Comment::factory()->create(['post_id' => null, 'community_id' => $test->c['community']->id, 'author_id' => $author->id, 'event_id' => EventModel::factory()->inSpace($test->events)->hostedBy($test->reporter)->create()->id]),
        'chat_message' => ChatMessage::factory()->inSpace($test->chat)->create(['author_id' => $author->id]),
        // Its author is its host
        'event' => EventModel::factory()->inSpace($test->events)->hostedBy($author)->create(['title' => 'A free seminar', 'body' => 'Bring your bank card']),
        'resource' => CommunityResource::factory()->create([
            'space_id' => $test->resources->id, 'community_id' => $test->c['community']->id, 'curator_id' => $author->profile->id,
            'name' => 'A scam site', 'description' => 'It sells nothing', 'resource_id' => Resource::factory()->create(['url' => 'https://scam.example/'.CommunityResource::query()->count()])->id,
        ]),
    };
}

/**
 * @param  array<string, mixed>  $body
 */
function trmDelete(User $user, Post|Comment|ChatMessage|CommunityResource|EventModel $item, array $body = []): TestResponse
{
    $test = test();
    Sanctum::actingAs($user, ['*']);
    $community = [ApiRoutes::PARAM_COMMUNITY => $test->c['community']->cuid];

    return $test->deleteJson(match (true) {
        $item instanceof Post => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_POST, [...$community, ApiRoutes::PARAM_SPACE => $item->space->cuid, ApiRoutes::PARAM_POST => $item->cuid]),
        $item instanceof Comment && $item->community_resource_id !== null => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_RESOURCE_COMMENT, [...$community, ApiRoutes::PARAM_SPACE => $test->resources->cuid, ApiRoutes::PARAM_RESOURCE => $item->communityResource->cuid, ApiRoutes::PARAM_COMMENT => $item->cuid]),
        $item instanceof Comment && $item->event_id !== null => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_COMMENT, [...$community, ApiRoutes::PARAM_SPACE => $test->events->cuid, ApiRoutes::PARAM_EVENT => $item->event->cuid, ApiRoutes::PARAM_COMMENT => $item->cuid]),
        $item instanceof Comment => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_POST_COMMENT, [...$community, ApiRoutes::PARAM_SPACE => $item->post->space->cuid, ApiRoutes::PARAM_POST => $item->post->cuid, ApiRoutes::PARAM_COMMENT => $item->cuid]),
        $item instanceof ChatMessage => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_MESSAGE, [...$community, ApiRoutes::PARAM_SPACE => $item->space->cuid, ApiRoutes::PARAM_MESSAGE => $item->cuid]),
        $item instanceof CommunityResource => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_RESOURCE, [...$community, ApiRoutes::PARAM_SPACE => $item->space->cuid, ApiRoutes::PARAM_RESOURCE => $item->cuid]),
        $item instanceof EventModel => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT, [...$community, ApiRoutes::PARAM_SPACE => $item->space->cuid, ApiRoutes::PARAM_EVENT => $item->cuid]),
    }, $body);
}

/**
 * @param  array<string, mixed>  $body
 */
function trmRemoveMember(User $user, User $member, array $body = []): TestResponse
{
    $test = test();
    Sanctum::actingAs($user, ['*']);

    return $test->deleteJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MEMBER, [ApiRoutes::PARAM_COMMUNITY => $test->c['community']->cuid, ApiRoutes::PARAM_MEMBER => $member->cuid]), $body);
}

function trmReport(string $kind, string $cuid): ModerationCase
{
    $test = test();

    return app(ReportsContent::class)->report($test->reporter, $test->c['community'], ['item_kind' => $kind, 'item_cuid' => $cuid, 'reason' => 'spam'])->moderationCase;
}

/**
 * The rights of the moderators: the defaults with these changes
 *
 * @param  array<string, bool>  $changes
 */
function trmModerators(array $changes): User
{
    test()->c['community']->forceFill(['moderator_permissions' => [...KnowiiModeratorPermission::defaults(), ...$changes]])->save();

    return User::query()->findOrFail(test()->c['moderator']->id);
}

/**
 * The messages of the log from now on
 *
 * @return ArrayObject<int, string>
 */
function trmLog(): ArrayObject
{
    $lines = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $event) use ($lines): void {
        $lines->append($event->message);
    });

    return $lines;
}

test('own content never makes a case and asks for no rule, also for a person of the team', function (string $kind) {
    foreach (['member', 'moderator', 'admin', 'owner'] as $role) {
        $item = trmItem($kind, $this->c[$role]);

        trmDelete($this->c[$role], $item)->assertSuccessful();

        $left = $item->newQuery()->whereKey($item->id)->first();
        expect($left === null || $left->isDeleted())->toBeTrue();
    }
    expect(ModerationCase::query()->count())->toBe(0);
})->with(TRM_KINDS);

test('an own resource and an own event take no rule, and an open report on them stays for the nightly close', function (string $kind) {
    $item = trmItem($kind, $this->c['member']);
    $case = trmReport($kind, $item->cuid);

    trmDelete($this->c['member'], $item, ['ground' => 'policy_spam'])->assertStatus(400)->assertJsonValidationErrorFor('ground');
    trmDelete($this->c['member'], $item, ['note' => 'Mine'])->assertStatus(400)->assertJsonValidationErrorFor('note');
    expect($item->fresh())->not->toBeNull();

    trmDelete($this->c['member'], $item)->assertNoContent();
    expect(ModerationCase::query()->count())->toBe(1)
        ->and($case->refresh()->isOpen())->toBeTrue();
})->with(['resource', 'event']);

/**
 * Whether the item is gone, or a marker
 */
function trmRemoved(Post|Comment|ChatMessage|CommunityResource|EventModel $item): bool
{
    $now = $item->fresh();

    return $now === null || (! $now instanceof CommunityResource && ! $now instanceof EventModel && $now->isDeleted());
}

test('each kind, for another person: a decided team case, and the author reads the statement', function (string $kind) {
    $item = trmItem($kind, $this->c['member']);

    trmDelete($this->c['moderator'], $item, ['ground' => 'community_rules', 'note' => 'Rule 3: no selling.'])->assertSuccessful();

    $case = ModerationCase::query()->sole();
    expect(trmRemoved($item))->toBeTrue()
        ->and($case->source->value)->toBe('team')
        ->and($case->status->value)->toBe('decided')
        ->and($case->item_kind->value)->toBe(trmKind($kind))
        ->and($case->item_cuid)->toBe($item->cuid)
        ->and($case->author_id)->toBe($this->c['member']->id)
        ->and($case->content_action?->value)->toBe('removed')
        ->and((string) $case->content_copy)->not->toBe('')
        ->and($case->decided_by)->toBe($this->c['moderator']->id);

    Sanctum::actingAs($this->c['member'], ['reports:read']);
    $answer = $this->getJson(ApiRoutes::path(ApiRoutes::USER_MODERATION_DECISIONS))->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.source', 'team')
        ->assertJsonPath('data.0.note', 'Rule 3: no selling.')
        ->assertJsonPath('data.0.statement.rule', 'It breaks: a rule of this community. '.KnowiiModerationGround::CommunityRules->explanation())
        ->assertJsonPath('data.0.statement.origin', 'The team found it. A person of the team decided. No automated tool was used.');
    expect($answer->json('data.0.statement.decision'))->toContain('removed your '.$case->item_kind->label())
        ->and((string) $answer->getContent())->not->toContain($this->c['moderator']->cuid)->not->toContain($this->c['moderator']->username);
})->with(TRM_KINDS);

test('each kind, for another person: no rule, a rule that needs a note, and a person without the right change nothing', function (string $kind) {
    $item = trmItem($kind, $this->c['member']);
    $ofAdmin = trmItem($kind, $this->c['admin']);
    $log = trmLog();

    trmDelete($this->c['moderator'], $item)->assertStatus(400)->assertJsonValidationErrorFor('ground');
    trmDelete($this->c['moderator'], $item, ['ground' => 'policy_illegal'])->assertStatus(400)->assertJsonValidationErrorFor('note');
    trmDelete($this->c['moderator'], $ofAdmin, ['ground' => 'policy_spam'])->assertForbidden();
    trmDelete($this->reporter, $item, ['ground' => 'policy_spam'])->assertForbidden();

    expect(trmRemoved($item))->toBeFalse()
        ->and(trmRemoved($ofAdmin))->toBeFalse()
        ->and(ModerationCase::query()->count())->toBe(0)
        ->and(array_filter($log->getArrayCopy(), static fn (string $line): bool => str_contains($line, 'delete')))->toBe([]);
})->with(TRM_KINDS);

test('each kind: the author gives no rule for their own content', function (string $kind) {
    $item = trmItem($kind, $this->c['member']);

    trmDelete($this->c['member'], $item, ['ground' => 'policy_spam'])->assertStatus(400)->assertJsonValidationErrorFor('ground');
    trmDelete($this->c['member'], $item, ['note' => 'Mine'])->assertStatus(400)->assertJsonValidationErrorFor('note');

    expect(trmRemoved($item))->toBeFalse();
})->with(TRM_KINDS);

test('each kind: the content of a deleted account takes no rule and makes no case', function (string $kind) {
    $item = trmItem($kind, $this->c['member']);
    $item->forceFill([match (true) {
        $item instanceof CommunityResource => 'curator_id',
        $item instanceof EventModel => 'host_id',
        default => 'author_id',
    } => null])->save();

    trmDelete($this->c['moderator'], $item)->assertSuccessful();

    expect(trmRemoved($item))->toBeTrue()
        ->and(ModerationCase::query()->count())->toBe(0);
})->with(TRM_KINDS);

test('each kind: an open report, held or not, is decided by the delete', function (string $kind, bool $held) {
    $item = trmItem($kind, $this->c['member']);
    $case = trmReport(trmKind($kind), $item->cuid);
    $case->forceFill(['held_at' => $held ? now() : null])->save();

    trmDelete($this->c['moderator'], $item, ['ground' => 'policy_spam'])->assertSuccessful();

    expect(trmRemoved($item))->toBeTrue()
        ->and(ModerationCase::query()->sole()->id)->toBe($case->id)
        ->and($case->refresh()->source->value)->toBe('report')
        ->and($case->held_at !== null)->toBe($held)
        ->and($case->resultForReporter())->toBe(KnowiiReportResult::Removed);
})->with(TRM_KINDS)->with(['an open case' => false, 'a held case' => true]);

test('each kind: a decision in the queue at the same moment as the delete stands alone', function (string $kind) {
    $item = trmItem($kind, $this->c['member']);
    $openCase = ModerationCase::query()->findOrFail(trmReport(trmKind($kind), $item->cuid)->id);
    trmBetweenCheckAndLock(fn () => app(DecidesModerationCases::class)->decide($this->c['admin'], $this->c['community'], $openCase, ['content_action' => 'removed', 'ground' => 'policy_malware']), trmAbility($kind));

    // The item is gone (404), or a marker (403)
    expect(trmDelete($this->c['moderator'], $item, ['ground' => 'policy_spam'])->status())->toBe($item instanceof ChatMessage ? 403 : 404);

    $case = ModerationCase::query()->sole();
    expect($case->decided_by)->toBe($this->c['admin']->id)
        ->and($case->ground?->value)->toBe('policy_malware');
})->with(TRM_KINDS);

test('a delete with the comments or the replies says so in the case; a marker keeps the link to it for its author', function (string $kind) {
    $delete = function (array $body) use ($kind): Post|Comment {
        $item = trmItem($kind, $this->c['member']);
        $post = $item instanceof Post ? $item : $item->post;
        Comment::factory()->onPost($post)->create(['author_id' => $this->reporter->id, 'parent_id' => $item instanceof Comment ? $item->id : null]);
        trmDelete($this->c['moderator'], $item, ['ground' => 'policy_spam', ...$body])->assertSuccessful();

        return $item;
    };

    $gone = $delete([$kind === 'post' ? 'delete_comments' : 'delete_replies' => true]);
    $marker = $delete([]);

    $caseOf = fn (Post|Comment $item): ModerationCase => ModerationCase::query()->where('item_cuid', $item->cuid)->sole();
    expect($gone->fresh())->toBeNull()
        ->and($caseOf($gone)->content_action?->value)->toBe('removed_with_replies')
        ->and($marker->fresh()?->isDeleted())->toBeTrue()
        ->and($caseOf($marker)->content_action?->value)->toBe('removed')
        ->and($caseOf($marker)->{$kind.'_id'})->toBe($marker->id);

    // The delete of the marker with its discussion judges nobody
    trmDelete($this->c['moderator'], $marker->fresh(), [$kind === 'post' ? 'delete_comments' : 'delete_replies' => true])->assertNoContent();
    expect(ModerationCase::query()->count())->toBe(2);
})->with(['post', 'comment']);

test('a resource without a curator is deleted without a rule and without a case', function () {
    $resource = trmItem('resource', $this->c['member']);
    $resource->forceFill(['curator_id' => null])->save();

    trmDelete($this->c['moderator'], $resource->fresh())->assertNoContent();

    expect(ModerationCase::query()->count())->toBe(0);
});

test('the resource of another person: a decided case with the source team, the copy, the curator, the rule and the note', function () {
    Event::fake([ModerationCasesChanged::class]);
    $resource = trmItem('resource', $this->c['member']);

    trmDelete($this->c['moderator'], $resource, ['ground' => 'policy_spam', 'note' => "Same link\nin every space"])->assertNoContent();

    $case = ModerationCase::query()->sole();
    expect($resource->fresh())->toBeNull()
        ->and($case->source->value)->toBe('team')
        ->and($case->status->value)->toBe('decided')
        ->and($case->item_kind->value)->toBe('resource')
        ->and($case->item_cuid)->toBe($resource->cuid)
        ->and($case->community_resource_id)->toBeNull()
        ->and($case->space_id)->toBe($this->resources->id)
        ->and($case->author_id)->toBe($this->c['member']->id)
        ->and($case->content_title)->toBe('A scam site')
        ->and($case->content_copy)->toBe("It sells nothing\n\nAddress: https://scam.example/0")
        ->and($case->content_copied_at)->not->toBeNull()
        ->and($case->content_action?->value)->toBe('removed')
        ->and($case->member_removed)->toBeFalse()
        ->and($case->ground?->value)->toBe('policy_spam')
        ->and($case->note)->toBe("Same link\nin every space")
        ->and($case->decided_by)->toBe($this->c['moderator']->id)
        ->and($case->decided_at)->not->toBeNull()
        ->and($case->closed_at)->not->toBeNull();
    // No case was open: no queue changes
    Event::assertNotDispatched(ModerationCasesChanged::class);
    // The curator reads it, without the person who decided
    Sanctum::actingAs($this->c['member'], ['reports:read']);
    $answer = $this->getJson(ApiRoutes::path(ApiRoutes::USER_MODERATION_DECISIONS))->assertOk()
        ->assertJsonPath('data.0.cuid', $case->cuid)
        ->assertJsonPath('data.0.source', 'team');
    expect((string) $answer->getContent())->not->toContain($this->c['moderator']->cuid);
});

test('the team removes an event that a member plans to attend in one step, with and without an open report', function (bool $reported) {
    $event = trmItem('event', $this->c['member']);
    $case = $reported ? trmReport('event', $event->cuid) : null;
    EventAnswer::factory()->to($event)->of($this->reporter)->yes()->create();
    Event::fake([SpaceContentChanged::class]);

    trmDelete($this->c['moderator'], $event, ['ground' => 'policy_spam'])->assertNoContent();

    $decided = ModerationCase::query()->sole();
    expect($event->fresh())->toBeNull()
        ->and($decided->content_action?->value)->toBe('removed')
        ->and($decided->id)->toBe($case->id ?? $decided->id);
    Event::assertDispatchedTimes(SpaceContentChanged::class, 1);
})->with(['without a report' => false, 'with an open report' => true]);

test('an event without a host takes no rule, so a delete of the team cancels it first when members answered', function () {
    $event = trmItem('event', $this->c['member']);
    $event->update(['host_id' => null]);
    EventAnswer::factory()->to($event)->of($this->reporter)->yes()->create();

    trmDelete($this->c['moderator'], $event)->assertStatus(422)->assertJsonPath('message', 'Cancel it first, so members are told.');

    $event->update(['state' => KnowiiEventState::Cancelled]);
    trmDelete($this->c['moderator'], $event)->assertNoContent();
    expect(ModerationCase::query()->count())->toBe(0);
});

test('an open case that the person may not decide stays: the delete makes a decided case for the host of today', function (string $author) {
    $event = trmItem('event', $this->c[$author]);
    $case = trmReport('event', $event->cuid);
    $event->update(['host_id' => $this->c['member']->id]);

    $answer = trmDelete($this->c['moderator'], $event, ['ground' => 'policy_spam', 'note' => 'The same event again'])->assertNoContent();

    $own = ModerationCase::query()->whereKeyNot($case->id)->sole();
    expect($event->fresh())->toBeNull()
        ->and((string) $answer->getContent())->toBe('')
        ->and($case->refresh()->isOpen())->toBeTrue()
        ->and($case->ground)->toBeNull()
        ->and($own->source->value)->toBe('team')
        ->and($own->status->value)->toBe('decided')
        ->and($own->author_id)->toBe($this->c['member']->id)
        ->and($own->decided_by)->toBe($this->c['moderator']->id)
        ->and($own->content_title)->toBe($event->title);

    // The event is gone: the nightly step closes the case that waits
    app(ClosesModerationCases::class)->closeGone();
    expect($case->refresh()->status->value)->toBe('gone');
})->with(['an admin, the host at the report' => 'admin', 'the person who deletes, the host at the report' => 'moderator']);

test('an open case that the person may decide is decided by the delete, also after a change of the host', function () {
    $event = trmItem('event', $this->c['member']);
    $case = trmReport('event', $event->cuid);
    $other = User::factory()->withUserProfile()->create();
    $this->c['community']->users()->attach($other, ['role' => KnowiiCommunityMemberRole::Member]);
    $event->update(['host_id' => $other->id]);

    trmDelete($this->c['moderator'], $event, ['ground' => 'policy_spam'])->assertNoContent();

    expect(ModerationCase::query()->sole()->id)->toBe($case->id)
        ->and($case->refresh()->author_id)->toBe($this->c['member']->id)
        ->and($case->content_action?->value)->toBe('removed');
});

/**
 * An event with an open case about its host of the report, which has another host now (null: none)
 *
 * @return array{EventModel, ModerationCase}
 */
function trmReportedThenGivenTo(string $author, ?string $host): array
{
    $event = trmItem('event', test()->c[$author]);
    $case = trmReport('event', $event->cuid);
    $event->update(['host_id' => $host === null ? null : test()->c[$host]->id]);

    return [$event, $case];
}

test('a person of the team who deletes an event with an open case about another person names a rule, also when the event is theirs now', function (string $user, ?string $host) {
    [$event, $case] = trmReportedThenGivenTo('member', $host);
    // Members still expect it: the removal takes one step
    EventAnswer::factory()->to($event)->of($this->reporter)->yes()->create();

    trmDelete($this->c[$user], $event)->assertStatus(400)->assertJsonValidationErrorFor('ground');
    expect($event->fresh())->not->toBeNull()
        ->and($case->refresh()->isOpen())->toBeTrue();

    trmDelete($this->c[$user], $event, ['ground' => 'community_rules', 'note' => 'Rule 3: no selling.'])->assertNoContent();

    // The delete decides the case about the author of the report's time: no second case
    expect($event->fresh())->toBeNull()
        ->and(ModerationCase::query()->sole()->id)->toBe($case->id)
        ->and($case->refresh()->source->value)->toBe('report')
        ->and($case->status->value)->toBe('decided')
        ->and($case->author_id)->toBe($this->c['member']->id)
        ->and($case->content_action?->value)->toBe('removed')
        ->and($case->ground?->value)->toBe('community_rules')
        ->and($case->decided_by)->toBe($this->c[$user]->id)
        ->and($case->resultForReporter())->toBe(KnowiiReportResult::Removed);
    // That person reads the statement
    Sanctum::actingAs($this->c['member'], ['reports:read']);
    $this->getJson(ApiRoutes::path(ApiRoutes::USER_MODERATION_DECISIONS))->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.note', 'Rule 3: no selling.');
})->with([
    'a moderator, the host now' => ['moderator', 'moderator'],
    'an admin, the host now' => ['admin', 'admin'],
    'the owner, the host now' => ['owner', 'owner'],
    'a moderator, and the event has no host now' => ['moderator', null],
]);

test('the delete of an own event takes a rule only when it decides a case', function (string $user, string $author) {
    $this->c['another admin'] = User::factory()->withUserProfile()->create();
    $this->c['community']->users()->attach($this->c['another admin'], ['role' => KnowiiCommunityMemberRole::Admin]);
    [$event, $case] = trmReportedThenGivenTo($author, $user);
    $plain = trmItem('event', $this->c[$user]);
    if ($user === 'moderator') {
        trmModerators([KnowiiModeratorPermission::DeleteContent->value => false]);
    }

    // A rule is refused, and the delete without a rule goes through
    foreach ([['ground' => 'policy_spam'], []] as $body) {
        $answers = array_map(fn (EventModel $item): array => [($answer = trmDelete(User::query()->findOrFail($this->c[$user]->id), $item, $body))->status(), (string) $answer->getContent()], [$event, $plain]);
        expect($answers[0])->toBe($answers[1]);
    }

    expect($event->fresh())->toBeNull()
        ->and(ModerationCase::query()->sole()->id)->toBe($case->id)
        ->and($case->refresh()->isOpen())->toBeTrue();
    app(ClosesModerationCases::class)->closeGone();
    expect($case->refresh()->status->value)->toBe('gone');
})->with([
    'a member' => ['member', 'admin'],
    'a moderator without the right to delete content' => ['moderator', 'member'],
    'a moderator, and a case about an admin' => ['moderator', 'admin'],
    'an admin, and a case about another admin' => ['admin', 'another admin'],
    'an admin, and a case about themself' => ['admin', 'admin'],
]);

test('an own event with an open case about a deleted account takes no rule: nobody would read it', function () {
    [$event, $case] = trmReportedThenGivenTo('member', 'admin');
    $case->forceFill(['author_id' => null])->save();

    trmDelete($this->c['admin'], $event, ['ground' => 'policy_spam'])->assertStatus(400)->assertJsonValidationErrorFor('ground');
    trmDelete($this->c['admin'], $event)->assertNoContent();

    expect($case->refresh()->isOpen())->toBeTrue();

});

test('the event of another host, with an open case about a deleted account: the host of today reads the rule and the note', function () {
    [$event, $case] = trmReportedThenGivenTo('member', 'moderator');
    $case->forceFill(['author_id' => null])->save();

    trmDelete($this->c['admin'], $event)->assertStatus(400)->assertJsonValidationErrorFor('ground');
    trmDelete($this->c['admin'], $event, ['ground' => 'community_rules', 'note' => 'Rule 3: no selling.'])->assertNoContent();

    // The delete makes a decided case about the host; the case without an author closes at night
    $own = ModerationCase::query()->whereKeyNot($case->id)->sole();
    expect($event->fresh())->toBeNull()
        ->and($own->source->value)->toBe('team')
        ->and($own->status->value)->toBe('decided')
        ->and($own->author_id)->toBe($this->c['moderator']->id)
        ->and($case->refresh()->isOpen())->toBeTrue();
    Sanctum::actingAs($this->c['moderator'], ['reports:read']);
    $this->getJson(ApiRoutes::path(ApiRoutes::USER_MODERATION_DECISIONS))->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.note', 'Rule 3: no selling.');

    app(ClosesModerationCases::class)->closeGone();
    expect($case->refresh()->status->value)->toBe('gone');
});

test('the person who decides a case with the delete ranks above its author, and is the host of today or ranks above them', function () {
    [$event, $case] = trmReportedThenGivenTo('member', 'moderator');
    $may = fn (string $role, string $ability): bool => Gate::forUser($this->c[$role])->allows($ability, ModerationCase::query()->findOrFail($case->id));

    expect(collect(['owner', 'admin', 'moderator', 'member'])->mapWithKeys(fn (string $role): array => [$role => [$may($role, 'decide'), $may($role, 'decideByDelete')]])->all())
        ->toBe(['owner' => [true, true], 'admin' => [true, true], 'moderator' => [false, true], 'member' => [false, false]]);

    $event->update(['host_id' => $this->c['admin']->id]);
    expect([$may('admin', 'decide'), $may('admin', 'decideByDelete')])->toBe([false, true])
        ->and([$may('moderator', 'decide'), $may('moderator', 'decideByDelete')])->toBe([false, false]);
});

test('the case of an own event is read under the lock: the rule is asked for the case of that moment', function () {
    // Another person of the team keeps the event at the same moment: no rule is left to name, and no case is made
    [$kept, $case] = trmReportedThenGivenTo('member', 'admin');
    $openCase = ModerationCase::query()->findOrFail($case->id);
    trmBetweenCheckAndLock(fn () => app(DecidesModerationCases::class)->decide($this->c['owner'], $this->c['community'], $openCase, ['content_action' => 'kept']), 'delete');
    trmDelete($this->c['admin'], $kept, ['ground' => 'policy_spam'])->assertStatus(400)->assertJsonValidationErrorFor('ground');
    expect($kept->fresh())->not->toBeNull()
        ->and(ModerationCase::query()->sole()->decided_by)->toBe($this->c['owner']->id);
    trmDelete($this->c['admin'], $kept)->assertNoContent();

    // The event of a member gets a report and a new host at the same moment: the rule that the admin named decides the case
    $event = trmItem('event', $this->c['member']);
    trmBetweenCheckAndLock(function () use ($event): void {
        trmReport('event', $event->cuid);
        EventModel::query()->findOrFail($event->id)->update(['host_id' => $this->c['admin']->id]);
    }, 'delete');
    trmDelete($this->c['admin'], $event, ['ground' => 'policy_spam'])->assertNoContent();
    expect(ModerationCase::query()->where('item_cuid', $event->cuid)->sole()->author_id)->toBe($this->c['member']->id);
});

test('a case about another person that opens while its host deletes the event asks for the rule', function () {
    [$event, $case] = trmReportedThenGivenTo('member', 'admin');
    $attributes = $case->getAttributes();
    $case->delete();
    trmBetweenCheckAndLock(fn () => DB::table('moderation_cases')->insert($attributes), 'delete');

    trmDelete($this->c['admin'], $event)->assertStatus(400)->assertJsonValidationErrorFor('ground');

    expect($event->fresh())->not->toBeNull()
        ->and(ModerationCase::query()->sole()->isOpen())->toBeTrue();
});

test('the host of an event can change, with and without an open case', function (string $to) {
    $answers = array_map(function (bool $reported) use ($to): array {
        $event = trmItem('event', $this->c['member']);
        if ($reported) {
            trmReport('event', $event->cuid);
        }
        Sanctum::actingAs($this->c['admin'], ['*']);
        $answer = $this->patchJson(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->events->cuid, ApiRoutes::PARAM_EVENT => $event->cuid]), ['host_cuid' => $this->c[$to]->cuid])->assertOk();
        expect($event->refresh()->host_id)->toBe($this->c[$to]->id);

        return [$answer->json('message'), array_keys($answer->json('data')), $answer->json('data.host')];
    }, [true, false]);

    expect($answers[0])->toBe($answers[1]);
})->with(['the admin themself' => 'admin', 'a moderator' => 'moderator']);

test('the host is read on the locked event: the answer of a delete is the answer for the host of that moment', function (string $user, string $before, ?string $after, array $body, int $status) {
    $event = trmItem('event', $this->c[$before]);
    trmBetweenCheckAndLock(fn () => EventModel::query()->findOrFail($event->id)->update(['host_id' => $after === null ? null : $this->c[$after]->id]), 'delete');

    trmDelete($this->c[$user], $event, $body)->assertStatus($status);

    expect($event->fresh())->not->toBeNull()
        ->and(ModerationCase::query()->count())->toBe(0);
})->with([
    'an own event that has another host now, for a member' => ['member', 'member', 'moderator', [], 403],
    'an own event that has another host now, for an admin: the rule is asked' => ['admin', 'admin', 'member', [], 400],
    'the event of another host that is the own event now: no rule' => ['admin', 'member', 'admin', ['ground' => 'policy_spam'], 400],
    'the event of another host that has no host now: no rule' => ['admin', 'member', null, ['ground' => 'policy_spam'], 400],
]);

test('a draft event: an admin removes the draft of a member with a rule and without a live update; a moderator gets the answer of an event that does not exist', function () {
    $draft = trmItem('event', $this->c['member']);
    $draft->update(['state' => KnowiiEventState::Draft]);
    Event::fake([SpaceContentChanged::class]);

    trmDelete($this->c['moderator'], $draft, ['ground' => 'policy_spam'])->assertNotFound();
    expect($draft->fresh())->not->toBeNull();

    trmDelete($this->c['admin'], $draft, ['ground' => 'policy_spam'])->assertNoContent();
    expect(ModerationCase::query()->sole()->author_id)->toBe($this->c['member']->id);
    Event::assertNotDispatched(SpaceContentChanged::class);
});

test('the right on an event is the right on the event of now: a change of its host or a return to draft at the same moment stops the delete', function (Closure $change, bool $reported) {
    $event = trmItem('event', $this->c['member']);
    $case = $reported ? trmReport('event', $event->cuid) : null;
    trmBetweenCheckAndLock(fn () => EventModel::query()->findOrFail($event->id)->update($change()), 'delete');

    trmDelete($this->c['moderator'], $event, ['ground' => 'policy_spam'])->assertStatus(422);

    expect($event->fresh())->not->toBeNull()
        ->and(ModerationCase::query()->where('status', 'decided')->count())->toBe(0)
        ->and($case?->refresh()->isOpen())->toBe($reported ? true : null);
})->with([
    'an admin is the host' => [fn () => ['host_id' => test()->c['admin']->id]],
    'a draft again' => [fn () => ['state' => KnowiiEventState::Draft]],
])->with(['without a report' => false, 'with an open report' => true]);

test('the rule and the note of a resource: the refusals change nothing', function (array $body, string $field) {
    $resource = trmItem('resource', $this->c['member']);
    $log = trmLog();

    trmDelete($this->c['admin'], $resource, $body)->assertStatus(400)->assertJsonValidationErrorFor($field);

    expect($resource->fresh())->not->toBeNull()
        ->and(ModerationCase::query()->count())->toBe(0)
        ->and($log->getArrayCopy())->not->toContain('Resource deleted');
})->with([
    'no rule' => [[], 'ground'],
    'a rule that does not exist' => [['ground' => 'too_loud'], 'ground'],
    'illegal content without a note' => [['ground' => 'policy_illegal'], 'note'],
    'a rule of the community without a note' => [['ground' => 'community_rules', 'note' => " \n "], 'note'],
    'a note that is too long' => [['ground' => 'policy_spam', 'note' => str_repeat('a', 1001)], 'note'],
]);

test('the right comes before the fields: a person who may not delete gets 403, also without a rule', function () {
    $resource = trmItem('resource', $this->c['admin']);

    trmDelete($this->c['moderator'], $resource)->assertForbidden();
    trmDelete($this->reporter, $resource, ['ground' => 'policy_spam'])->assertForbidden();

    expect($resource->fresh())->not->toBeNull()
        ->and(ModerationCase::query()->count())->toBe(0);
});

test('an open report on the resource: the delete decides that case, its source stays report, and the reporter reads "Removed"', function (bool $held) {
    Event::fake([ModerationCasesChanged::class]);
    $resource = trmItem('resource', $this->c['member']);
    $case = trmReport('resource', $resource->cuid);
    $case->forceFill(['held_at' => $held ? now() : null])->save();
    Event::fake([ModerationCasesChanged::class]);

    trmDelete($this->c['moderator'], $resource, ['ground' => 'policy_rights'])->assertNoContent();

    expect(ModerationCase::query()->count())->toBe(1)
        ->and($case->refresh()->status->value)->toBe('decided')
        ->and($case->source->value)->toBe('report')
        ->and($case->ground?->value)->toBe('policy_rights')
        ->and($case->decided_by)->toBe($this->c['moderator']->id)
        ->and($case->held_at !== null)->toBe($held)
        ->and($case->reports()->count())->toBe(1)
        ->and($case->resultForReporter())->toBe(KnowiiReportResult::Removed)
        ->and($resource->fresh())->toBeNull();
    Event::assertDispatched(ModerationCasesChanged::class, fn (ModerationCasesChanged $event): bool => in_array($this->c['owner']->cuid, $event->userCuids, true));
})->with(['an open case' => false, 'a held case' => true]);

test('a held case that a delete decided stays after its period until the operator releases it', function () {
    $resource = trmItem('resource', $this->c['member']);
    $case = trmReport('resource', $resource->cuid);
    $case->forceFill(['held_at' => now()])->save();
    trmDelete($this->c['moderator'], $resource, ['ground' => 'policy_spam'])->assertNoContent();

    $this->travel(400)->days();
    $this->artisan('retention:prune')->assertSuccessful();

    expect($case->fresh()?->content_copy)->not->toBeNull();
});

test('a person who may not delete content gets the same answer for a resource with and without an open report', function () {
    $moderator = trmModerators(['delete_content' => false, 'manage_spaces' => true]);
    $reported = trmItem('resource', $this->c['member']);
    $free = trmItem('resource', $this->c['member']);
    $case = trmReport('resource', $reported->cuid);

    $answers = array_map(static fn (CommunityResource $resource): array => [
        ($answer = trmDelete($moderator, $resource, ['ground' => 'policy_spam']))->status(), $answer->json('message'),
    ], [$reported, $free]);

    expect($answers[0])->toBe($answers[1])
        ->and($answers[0][0])->toBe(403)
        ->and($case->refresh()->isOpen())->toBeTrue()
        ->and(CommunityResource::query()->whereKey([$reported->id, $free->id])->count())->toBe(2);
});

/**
 * Runs the callback once, after the check of the right and before the transaction that locks the case. The check of a
 * resource, of an event and of one's own content is the policy of the delete, the check of the others is the right to decide
 */
function trmBetweenCheckAndLock(Closure $callback, string $ability = 'decide'): void
{
    $done = false;
    Event::listen(GateEvaluated::class, function (GateEvaluated $event) use (&$done, $callback, $ability): void {
        if (! $done && $event->ability === $ability) {
            $done = true;
            $callback();
        }
    });
}

test('a decision in the queue at the same moment as the delete: one decision stands, and the delete finds the resource gone', function () {
    $resource = trmItem('resource', $this->c['member']);
    $case = trmReport('resource', $resource->cuid);
    $openCase = ModerationCase::query()->findOrFail($case->id);
    trmBetweenCheckAndLock(fn () => app(DecidesModerationCases::class)->decide($this->c['admin'], $this->c['community'], $openCase, ['content_action' => 'removed', 'ground' => 'policy_malware']), 'delete');

    expect(fn () => app(DeletesCommunityResources::class)->delete($this->c['moderator'], $resource, ['ground' => 'policy_spam']))->toThrow(ModelNotFoundException::class)
        ->and(ModerationCase::query()->count())->toBe(1)
        ->and($case->refresh()->decided_by)->toBe($this->c['admin']->id)
        ->and($case->ground?->value)->toBe('policy_malware');
});

test('a "keep" in the queue at the same moment as the delete: both stand, each with its own case', function () {
    $resource = trmItem('resource', $this->c['member']);
    $case = trmReport('resource', $resource->cuid);
    $openCase = ModerationCase::query()->findOrFail($case->id);
    trmBetweenCheckAndLock(fn () => app(DecidesModerationCases::class)->decide($this->c['admin'], $this->c['community'], $openCase, ['content_action' => 'kept']), 'delete');

    app(DeletesCommunityResources::class)->delete($this->c['moderator'], $resource, ['ground' => 'policy_spam']);

    expect($case->refresh()->content_action?->value)->toBe('kept')
        ->and(ModerationCase::query()->where('source', 'team')->sole()->content_action?->value)->toBe('removed')
        ->and($resource->fresh())->toBeNull();
});

test('a decision in the queue after the delete reads the locked case and gets the conflict', function () {
    $resource = trmItem('resource', $this->c['member']);
    $seenInQueue = ModerationCase::query()->findOrFail(trmReport('resource', $resource->cuid)->id);
    trmDelete($this->c['moderator'], $resource, ['ground' => 'policy_spam'])->assertNoContent();

    expect(fn () => app(DecidesModerationCases::class)->decide($this->c['admin'], $this->c['community'], $seenInQueue, ['content_action' => 'kept']))
        ->toThrow(ConflictException::class, $this->c['moderator']->name.' decided already: Removed.');
});

test('two deletes at once make one case', function () {
    $resource = trmItem('resource', $this->c['member']);
    trmBetweenCheckAndLock(fn () => app(DeletesCommunityResources::class)->delete($this->c['admin'], CommunityResource::query()->findOrFail($resource->id), ['ground' => 'policy_spam']), 'delete');

    expect(fn () => app(DeletesCommunityResources::class)->delete($this->c['moderator'], $resource, ['ground' => 'policy_malware']))->toThrow(ModelNotFoundException::class)
        ->and(ModerationCase::query()->sole()->decided_by)->toBe($this->c['admin']->id);
});

test('the delete locks the case, then the item, before it writes anything, as a decision in the queue does', function () {
    $resource = trmItem('resource', $this->c['member']);
    trmReport('resource', $resource->cuid);
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = strtolower($query->sql);
    });

    app(DeletesCommunityResources::class)->delete($this->c['moderator'], $resource, ['ground' => 'policy_spam']);

    $first = static fn (string $pattern): int => array_key_first(preg_grep($pattern, $statements) ?: []) ?? -1;
    $caseLock = $first('/^select .* from "moderation_cases" .* for update$/');
    $itemLock = $first('/^select .* from "community_resources" .* for update$/');
    expect($caseLock)->toBeGreaterThan(-1)
        ->and($itemLock)->toBeGreaterThan($caseLock)
        ->and($first('/^update "moderation_cases"/'))->toBeGreaterThan($itemLock)
        ->and($first('/^delete from "community_resources"/'))->toBeGreaterThan($itemLock);
});

test('a delete that fails leaves the resource, and no decision', function (bool $reported) {
    $resource = trmItem('resource', $this->c['member']);
    $case = $reported ? trmReport('resource', $resource->cuid) : null;
    CommunityResource::deleting(fn () => throw new RuntimeException('The delete fails'));

    expect(fn () => app(DeletesCommunityResources::class)->delete($this->c['moderator'], $resource, ['ground' => 'policy_spam']))->toThrow(RuntimeException::class, 'The delete fails')
        ->and($resource->fresh())->not->toBeNull()
        ->and(ModerationCase::query()->where('status', 'decided')->count())->toBe(0)
        ->and(ModerationCase::query()->count())->toBe($case === null ? 0 : 1);
})->with(['without a report' => false, 'with an open report' => true]);

test('the removal of a member because of what they wrote: a decided case with the copy of the profile', function () {
    $member = $this->c['member'];

    trmRemoveMember($this->c['admin'], $member, ['ground' => 'policy_harassment', 'note' => 'Insults in three comments.'])->assertNoContent();

    $case = ModerationCase::query()->sole();
    expect($member->fresh()?->belongsToCommunity($this->c['community']))->toBeFalse()
        ->and(CommunityJoinBlock::query()->where('user_id', $member->id)->exists())->toBeTrue()
        ->and($case->source->value)->toBe('team')
        ->and($case->item_kind->value)->toBe('profile')
        ->and($case->author_id)->toBe($member->id)
        ->and($case->content_action?->value)->toBe('kept')
        ->and($case->member_removed)->toBeTrue()
        ->and($case->content_copy)->toContain('Username: '.$member->username)
        ->and($case->ground?->value)->toBe('policy_harassment')
        ->and($case->note)->toBe('Insults in three comments.')
        ->and($case->decided_by)->toBe($this->c['admin']->id);
    // A former member reads the statement
    Sanctum::actingAs($member->fresh() ?? $member, ['reports:read']);
    $this->getJson(ApiRoutes::path(ApiRoutes::USER_MODERATION_DECISIONS))->assertOk()
        ->assertJsonPath('data.0.cuid', $case->cuid)
        ->assertJsonPath('data.0.note', 'Insults in three comments.');
});

test('the removal of a member for another reason makes no case, and leaves an open report as it is', function () {
    $case = trmReport('profile', $this->c['member']->cuid);

    trmRemoveMember($this->c['admin'], $this->c['member'])->assertNoContent();

    expect(ModerationCase::query()->count())->toBe(1)
        ->and($case->refresh()->isOpen())->toBeTrue();
});

test('the note is always required with the rule of a removal of a member; the refusals change nothing', function (array $body, string $field) {
    trmRemoveMember($this->c['admin'], $this->c['member'], $body)->assertStatus(400)->assertJsonValidationErrorFor($field);

    expect($this->c['member']->fresh()?->belongsToCommunity($this->c['community']))->toBeTrue()
        ->and(ModerationCase::query()->count())->toBe(0);
})->with([
    'spam without a note' => [['ground' => 'policy_spam'], 'note'],
    'harassment with an empty note' => [['ground' => 'policy_harassment', 'note' => '  '], 'note'],
    'a rule of the community without a note' => [['ground' => 'community_rules'], 'note'],
    'a note without a rule' => [['note' => 'Insults'], 'ground'],
    'a rule that does not exist' => [['ground' => 'too_loud', 'note' => 'Insults'], 'ground'],
]);

test('the right to remove the member comes before the fields', function () {
    trmRemoveMember($this->c['moderator'], $this->c['member'], ['ground' => 'policy_spam'])->assertForbidden();
    trmRemoveMember($this->c['admin'], $this->c['owner'], ['ground' => 'policy_spam'])->assertForbidden();

    expect(ModerationCase::query()->count())->toBe(0);
});

test('an open report on the profile: the removal with a rule decides that case', function () {
    $case = trmReport('profile', $this->c['member']->cuid);

    trmRemoveMember($this->c['admin'], $this->c['member'], ['ground' => 'policy_impersonation', 'note' => 'The name of another person.'])->assertNoContent();

    expect(ModerationCase::query()->count())->toBe(1)
        ->and($case->refresh()->source->value)->toBe('report')
        ->and($case->resultForReporter())->toBe(KnowiiReportResult::RemovedFromCommunity);
});

test('a person who may not delete content removes a member for another reason only: the same answer with and without an open report', function () {
    $moderator = trmModerators(['delete_content' => false, 'manage_members' => true]);
    $case = trmReport('profile', $this->c['member']->cuid);
    $body = ['ground' => 'policy_spam', 'note' => 'Only links.'];

    $reported = trmRemoveMember($moderator, $this->c['member'], $body)->assertStatus(422);
    $free = trmRemoveMember($moderator, $this->reporter, $body)->assertStatus(422);

    expect($reported->json('message'))->toBe('Only a person of the team who can delete content removes a member because of what they wrote or their profile.')
        ->and($free->json('message'))->toBe($reported->json('message'))
        ->and($case->refresh()->isOpen())->toBeTrue()
        ->and($this->c['member']->fresh()?->belongsToCommunity($this->c['community']))->toBeTrue()
        ->and($this->reporter->fresh()?->belongsToCommunity($this->c['community']))->toBeTrue();

    trmRemoveMember($moderator, $this->reporter)->assertNoContent();
});

test('a decision in the queue makes no second case, for each kind and for the member', function (string $kind) {
    $item = trmItem($kind, $this->c['member']);
    $case = trmReport($kind, $item->cuid);

    app(DecidesModerationCases::class)->decide($this->c['admin'], $this->c['community'], $case, ['content_action' => 'removed', 'remove_member' => true, 'ground' => 'policy_spam']);

    expect(ModerationCase::query()->sole()->source->value)->toBe('report')
        ->and($case->refresh()->member_removed)->toBeTrue();
})->with(['post', 'comment', 'chat_message', 'resource', 'event']);

test('the delete for a decision takes the open case of this item only, from a person who may decide on it', function (string $kind) {
    $item = trmItem($kind, $this->c['member']);
    $case = trmReport($kind, $item->cuid);
    $otherCase = trmReport($kind, trmItem($kind, $this->c['member'])->cuid);
    $log = trmLog();
    $remove = fn (User $user, ModerationCase $with) => match (true) {
        $item instanceof Post => app(DeletesPosts::class)->removeByDecision($user, $item, $with),
        $item instanceof Comment => app(DeletesComments::class)->removeByDecision($user, $item, $with),
        $item instanceof ChatMessage => app(DeletesChatMessages::class)->removeByDecision($user, $item, $with),
        $item instanceof CommunityResource => app(DeletesCommunityResources::class)->removeByDecision($user, $item, $with),
        $item instanceof EventModel => app(DeletesEvents::class)->removeByDecision($user, $item, $with),
    };

    expect(fn () => $remove($this->c['admin'], $otherCase))->toThrow(AuthorizationException::class)
        ->and(fn () => $remove($this->c['member'], $case))->toThrow(AuthorizationException::class);
    $case->forceFill(['status' => 'decided', 'content_action' => 'kept', 'decided_at' => now(), 'closed_at' => now()])->save();
    expect(fn () => $remove($this->c['admin'], $case))->toThrow(AuthorizationException::class)
        ->and($item->fresh())->not->toBeNull()
        ->and(array_filter($log->getArrayCopy(), static fn (string $line): bool => str_contains($line, 'deleted')))->toBe([]);
})->with(['post', 'comment', 'chat_message', 'resource', 'event']);

test('the actions refuse a person without the right before their first log line', function () {
    $post = trmItem('post', $this->c['admin']);
    $comment = trmItem('comment', $this->c['admin']);
    $resource = trmItem('resource', $this->c['admin']);
    $message = trmItem('chat_message', $this->c['admin']);
    $event = trmItem('event', $this->c['admin']);
    $log = trmLog();

    foreach ([
        fn () => app(DeletesPosts::class)->delete($this->c['moderator'], $post),
        fn () => app(DeletesComments::class)->delete($this->c['moderator'], $comment),
        fn () => app(DeletesChatMessages::class)->delete($this->c['moderator'], $message),
        fn () => app(DeletesCommunityResources::class)->delete($this->c['moderator'], $resource),
        fn () => app(DeletesEvents::class)->delete($this->c['moderator'], $event),
        fn () => app(RemovesCommunityMembers::class)->remove($this->c['moderator'], $this->c['community'], $this->c['admin']->cuid),
    ] as $attempt) {
        expect($attempt)->toThrow(AuthorizationException::class);
    }
    expect($log->getArrayCopy())->toBe([]);
});

test('the right is read again under the lock: a right that goes at the same moment stops the removal', function (string $kind, bool $reported) {
    $item = trmItem($kind, $this->c['member']);
    $case = $reported ? ModerationCase::query()->findOrFail(trmReport(trmKind($kind), $item->cuid)->id) : null;
    trmBetweenCheckAndLock(fn () => trmModerators(['delete_content' => false]), trmAbility($kind));

    trmDelete($this->c['moderator'], $item, ['ground' => 'policy_spam'])->assertStatus(422);

    expect(trmRemoved($item))->toBeFalse()
        ->and(ModerationCase::query()->where('status', 'decided')->count())->toBe(0)
        ->and($case?->refresh()->isOpen())->toBe($reported ? true : null);
})->with(TRM_KINDS)->with(['without a report' => false, 'with an open report' => true]);

test('the right on a member is read again under the lock', function () {
    $moderator = trmModerators(['manage_members' => true]);
    trmBetweenCheckAndLock(fn () => trmModerators(['manage_members' => true, 'delete_content' => false]));

    trmRemoveMember($moderator, $this->c['member'], ['ground' => 'policy_spam', 'note' => 'Only links.'])->assertStatus(422);

    expect($this->c['member']->fresh()?->belongsToCommunity($this->c['community']))->toBeTrue()
        ->and(ModerationCase::query()->count())->toBe(0);
});

test('a first report that arrives before the item is locked is decided by the removal', function (string $kind) {
    $item = trmItem($kind, $this->c['member']);
    $done = false;
    // The removal read that the item has no open case; the report is stored before the lock of the item
    DB::listen(function (QueryExecuted $query) use (&$done, $kind, $item): void {
        if (! $done && preg_match('/^select .* from "moderation_cases" .* for update$/', $query->sql) === 1) {
            $done = true;
            trmReport(trmKind($kind), $item->cuid);
        }
    });

    trmDelete($this->c['moderator'], $item, ['ground' => 'policy_spam'])->assertSuccessful();

    $case = ModerationCase::query()->sole();
    expect($done)->toBeTrue()
        ->and($case->source->value)->toBe('report')
        ->and($case->resultForReporter())->toBe(KnowiiReportResult::Removed);
})->with(TRM_KINDS);

test('the lock of an item gives the item as it is after the lock: an edit and a delete at the same moment count', function (bool $deleted) {
    $post = trmItem('post', $this->c['member']);
    $done = false;
    // After the first read of the post and before its lock
    DB::listen(function (QueryExecuted $query) use (&$done, $deleted, $post): void {
        if (! $done && str_contains($query->sql, 'from "posts"') && ! str_contains($query->sql, 'for update')) {
            $done = true;
            $row = Post::query()->whereKey($post->id);
            $deleted ? $row->delete() : $row->update(['body' => 'The text of now']);
        }
    });

    $item = DB::transaction(fn () => ReportableItems::lock($this->c['community'], KnowiiReportItemKind::Post, $post->cuid));

    expect($done)->toBeTrue()
        ->and($item?->copy)->toBe($deleted ? null : 'The text of now');
})->with(['an edit' => false, 'a delete' => true]);

test('the removal of a member locks the membership before it writes the case', function () {
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = strtolower($query->sql);
    });

    trmRemoveMember($this->c['admin'], $this->c['member'], ['ground' => 'policy_spam', 'note' => 'Only links.'])->assertNoContent();

    $first = static fn (string $pattern): int => array_key_first(preg_grep($pattern, $statements) ?: []) ?? -1;
    $lock = $first('/^select .* from "community_members" .* for update$/');
    expect($lock)->toBeGreaterThan(-1)
        ->and($first('/^insert into "moderation_cases"/'))->toBeGreaterThan($lock);
});

test('a decision on a comment of an event that the person no longer sees removes nothing', function () {
    $comment = trmItem('event_comment', $this->c['member']);
    $case = trmReport('comment', $comment->cuid);
    $comment->event?->forceFill(['state' => 'draft'])->save();

    expect(fn () => app(DeletesComments::class)->removeByDecision($this->c['moderator'], $comment->fresh() ?? $comment, $case))->toThrow(ModelNotFoundException::class)
        ->and($comment->fresh())->not->toBeNull();
});

test('the note is cleaned like every plain text: no space at the end and no character that turns the text around', function () {
    $note = "\u{202E}Same link  ";

    trmDelete($this->c['moderator'], trmItem('post', $this->c['member']), ['ground' => 'policy_spam', 'note' => $note])->assertSuccessful();
    trmRemoveMember($this->c['admin'], $this->c['member'], ['ground' => 'policy_spam', 'note' => $note])->assertNoContent();

    expect(ModerationCase::query()->pluck('note')->all())->toBe(['Same link', 'Same link']);
});

test('the right to delete content comes before the fields of the removal of a member', function () {
    $moderator = trmModerators(['delete_content' => false, 'manage_members' => true]);

    trmRemoveMember($moderator, $this->c['member'], ['ground' => 'policy_spam'])->assertStatus(422);
    trmRemoveMember($moderator, $this->c['member'], ['ground' => 'too_loud', 'note' => 'Insults'])->assertStatus(422);

    expect($this->c['member']->fresh()?->belongsToCommunity($this->c['community']))->toBeTrue();
});

test("one's own content that goes at the same moment is no longer there", function (string $kind) {
    $item = trmItem($kind, $this->c['member']);
    trmBetweenCheckAndLock(fn () => $item->newQuery()->whereKey($item->id)->delete(), 'delete');

    trmDelete($this->c['member'], $item)->assertNotFound();
})->with(['post', 'comment', 'resource', 'event']);

test('a report that arrives while the team removes the item opens no case', function (string $kind) {
    $item = $kind === 'profile' ? $this->c['member'] : trmItem($kind, $this->c['member']);
    $done = false;
    // The report read the item and that it has no open case; the removal ends before the report locks the item
    DB::listen(function (QueryExecuted $query) use (&$done, $item): void {
        if ($done || ! str_contains($query->sql, 'from "moderation_cases"') || ! in_array('decided', $query->bindings, true)) {
            return;
        }
        $done = true;
        $reason = ['ground' => 'policy_spam', 'note' => 'Only links.'];
        match (true) {
            $item instanceof Post => app(DeletesPosts::class)->delete($this->c['admin'], $item, $reason),
            $item instanceof Comment => app(DeletesComments::class)->delete($this->c['admin'], $item, $reason),
            $item instanceof ChatMessage => app(DeletesChatMessages::class)->delete($this->c['admin'], $item, $reason),
            $item instanceof CommunityResource => app(DeletesCommunityResources::class)->delete($this->c['admin'], $item, $reason),
            $item instanceof EventModel => app(DeletesEvents::class)->delete($this->c['admin'], $item, $reason),
            $item instanceof User => app(RemovesCommunityMembers::class)->remove($this->c['admin'], $this->c['community'], $item->cuid, $reason),
        };
    });

    // A chat message stays as a marker: "no longer there" (422). The others are gone (404)
    expect(fn () => trmReport($kind, $item->cuid))->toThrow($kind === 'chat_message' ? BusinessException::class : ModelNotFoundException::class)
        ->and($done)->toBeTrue()
        ->and(ModerationCase::query()->where('status', 'open')->count())->toBe(0);
})->with(['post', 'comment', 'chat_message', 'resource', 'event', 'profile']);

/**
 * The community of these tests, made again outside of the transaction of the test
 */
function trmCommunity(): void
{
    $test = test();
    $test->c = communityWithMembers();
    $test->reporter = User::factory()->withUserProfile()->create();
    $test->c['community']->users()->attach($test->reporter, ['role' => KnowiiCommunityMemberRole::Member]);
    $group = SpaceGroup::factory()->create(['community_id' => $test->c['community']->id]);
    foreach (['discussion' => KnowiiSpaceType::Discussion, 'chat' => KnowiiSpaceType::Chat, 'resources' => KnowiiSpaceType::Resources, 'events' => KnowiiSpaceType::Events] as $name => $type) {
        $test->{$name} = Space::factory()->inGroup($group)->create(['type' => $type, 'visibility' => KnowiiSpaceVisibility::Members]);
    }
}

test('after a deadlock the removal runs again on the item as it is now: the text of a chat message goes', function () {
    withoutTestTransaction(function (): void {
        trmCommunity();
        $message = trmItem('chat_message', $this->c['member']);
        // After the text was cleared
        $ended = deadlockOnce('delete from "mentions"');

        app(DeletesChatMessages::class)->delete($this->c['moderator'], $message, ['ground' => 'policy_spam']);

        $stored = ChatMessage::query()->findOrFail($message->id);
        expect($ended)->toHaveCount(1)
            ->and($stored->body)->toBe('')
            ->and($stored->body_html)->toBe('')
            ->and($stored->isDeleted())->toBeTrue()
            ->and(ModerationCase::query()->sole()->content_action?->value)->toBe('removed');
    });
});

test("after a deadlock the delete of one's own content, a decision and a report run again", function (string $kind, string $statement, string $what) {
    withoutTestTransaction(function () use ($kind, $statement, $what): void {
        trmCommunity();
        $item = trmItem($kind, $this->c['member']);
        $case = $what === 'a decision' ? ModerationCase::query()->findOrFail(trmReport($kind, $item->cuid)->id) : null;
        $ended = deadlockOnce($statement);

        match ($what) {
            'a decision' => app(DecidesModerationCases::class)->decide($this->c['admin'], $this->c['community'], $case ?? new ModerationCase, ['content_action' => 'removed', 'ground' => 'policy_spam']),
            'a report' => trmReport($kind, $item->cuid),
            default => trmDelete($this->c['member'], $item)->assertSuccessful(),
        };

        expect($ended)->toHaveCount(1)
            ->and(trmRemoved($item))->toBe($what !== 'a report')
            ->and(ModerationCase::query()->count())->toBe($what === 'the own delete' ? 0 : 1);
    });
})->with([
    'an own post' => ['post', 'delete from "posts"', 'the own delete'],
    'an own comment' => ['comment', 'delete from "comments"', 'the own delete'],
    'an own resource' => ['resource', 'delete from "community_resources"', 'the own delete'],
    'an own event' => ['event', 'delete from "events"', 'the own delete'],
    'a decision' => ['post', 'delete from "posts"', 'a decision'],
    'a report' => ['post', 'insert into "reports"', 'a report'],
]);
