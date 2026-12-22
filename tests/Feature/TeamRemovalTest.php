<?php

use App\ApiRoutes;
use App\Contracts\Comments\DeletesComments;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Contracts\Posts\DeletesPosts;
use App\Contracts\Reports\DecidesModerationCases;
use App\Contracts\Reports\ReportsContent;
use App\Contracts\Resources\DeletesCommunityResources;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiReportResult;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\ModerationCases\ModerationCasesChanged;
use App\Exceptions\ConflictException;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\CommunityJoinBlock;
use App\Models\CommunityResource;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\Resource;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
});

/**
 * An item of the kind that the person wrote
 */
function trmItem(string $kind, User $author): Post|Comment|ChatMessage|CommunityResource
{
    $test = test();

    return match ($kind) {
        'post' => Post::factory()->inSpace($test->discussion)->create(['author_id' => $author->id]),
        'comment' => Comment::factory()->onPost(Post::factory()->inSpace($test->discussion)->create(['author_id' => $test->reporter->id]))->create(['author_id' => $author->id]),
        'chat_message' => ChatMessage::factory()->inSpace($test->chat)->create(['author_id' => $author->id]),
        'resource' => CommunityResource::factory()->create([
            'space_id' => $test->resources->id, 'community_id' => $test->c['community']->id, 'curator_id' => $author->profile->id,
            'name' => 'A scam site', 'description' => 'It sells nothing', 'resource_id' => Resource::factory()->create(['url' => 'https://scam.example/'.CommunityResource::query()->count()])->id,
        ]),
    };
}

/**
 * @param  array<string, mixed>  $body
 */
function trmDelete(User $user, Post|Comment|ChatMessage|CommunityResource $item, array $body = []): TestResponse
{
    $test = test();
    Sanctum::actingAs($user, ['*']);
    $community = [ApiRoutes::PARAM_COMMUNITY => $test->c['community']->cuid];

    return $test->deleteJson(match (true) {
        $item instanceof Post => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_POST, [...$community, ApiRoutes::PARAM_SPACE => $item->space->cuid, ApiRoutes::PARAM_POST => $item->cuid]),
        $item instanceof Comment => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_POST_COMMENT, [...$community, ApiRoutes::PARAM_SPACE => $item->post->space->cuid, ApiRoutes::PARAM_POST => $item->post->cuid, ApiRoutes::PARAM_COMMENT => $item->cuid]),
        $item instanceof ChatMessage => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_MESSAGE, [...$community, ApiRoutes::PARAM_SPACE => $item->space->cuid, ApiRoutes::PARAM_MESSAGE => $item->cuid]),
        $item instanceof CommunityResource => ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_RESOURCE, [...$community, ApiRoutes::PARAM_SPACE => $item->space->cuid, ApiRoutes::PARAM_RESOURCE => $item->cuid]),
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
})->with(['post', 'comment', 'chat_message', 'resource']);

test('an own resource takes no rule, and an open report on it stays for the nightly close', function () {
    $resource = trmItem('resource', $this->c['member']);
    $case = trmReport('resource', $resource->cuid);

    trmDelete($this->c['member'], $resource, ['ground' => 'policy_spam'])->assertStatus(400)->assertJsonValidationErrorFor('ground');
    trmDelete($this->c['member'], $resource, ['note' => 'Mine'])->assertStatus(400)->assertJsonValidationErrorFor('note');
    expect($resource->fresh())->not->toBeNull();

    trmDelete($this->c['member'], $resource)->assertNoContent();
    expect(ModerationCase::query()->count())->toBe(1)
        ->and($case->refresh()->isOpen())->toBeTrue();
});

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

test('a person who may delete the resource but not decide on its open report is refused, and the answer names no report', function () {
    $moderator = trmModerators(['delete_content' => false, 'manage_spaces' => true]);
    $resource = trmItem('resource', $this->c['member']);
    $free = trmItem('resource', $this->c['member']);
    $case = trmReport('resource', $resource->cuid);
    $log = trmLog();

    $answer = trmDelete($moderator, $resource, ['ground' => 'policy_spam'])->assertStatus(422);

    expect($answer->json('message'))->toBe('You cannot remove this resource. Ask a person of the team who can delete content.')
        ->and(strtolower((string) $answer->getContent()))->not->toContain('report')
        ->and($resource->fresh())->not->toBeNull()
        ->and($case->refresh()->isOpen())->toBeTrue()
        ->and($log->getArrayCopy())->not->toContain('Resource deleted');

    // Without an open report, the same person deletes it with a rule
    trmDelete($moderator, $free, ['ground' => 'policy_spam'])->assertNoContent();
    expect(ModerationCase::query()->where('item_cuid', $free->cuid)->sole()->source->value)->toBe('team');
});

/**
 * Runs the callback once, at the first read of the cases without a lock: between the check and the lock of a removal
 */
function trmBetweenCheckAndLock(Closure $callback): void
{
    $done = false;
    DB::listen(function (QueryExecuted $query) use (&$done, $callback): void {
        if (! $done && str_starts_with($query->sql, 'select * from "moderation_cases"') && ! str_ends_with($query->sql, 'for update')) {
            $done = true;
            $callback();
        }
    });
}

test('a decision in the queue at the same moment as the delete: one decision stands, and the delete finds the resource gone', function () {
    $resource = trmItem('resource', $this->c['member']);
    $case = trmReport('resource', $resource->cuid);
    $openCase = ModerationCase::query()->findOrFail($case->id);
    trmBetweenCheckAndLock(fn () => app(DecidesModerationCases::class)->decide($this->c['admin'], $this->c['community'], $openCase, ['content_action' => 'removed', 'ground' => 'policy_malware']));

    expect(fn () => app(DeletesCommunityResources::class)->delete($this->c['moderator'], $resource, ['ground' => 'policy_spam']))->toThrow(ModelNotFoundException::class)
        ->and(ModerationCase::query()->count())->toBe(1)
        ->and($case->refresh()->decided_by)->toBe($this->c['admin']->id)
        ->and($case->ground?->value)->toBe('policy_malware');
});

test('a "keep" in the queue at the same moment as the delete: both stand, each with its own case', function () {
    $resource = trmItem('resource', $this->c['member']);
    $case = trmReport('resource', $resource->cuid);
    $openCase = ModerationCase::query()->findOrFail($case->id);
    trmBetweenCheckAndLock(fn () => app(DecidesModerationCases::class)->decide($this->c['admin'], $this->c['community'], $openCase, ['content_action' => 'kept']));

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
    trmBetweenCheckAndLock(fn () => app(DeletesCommunityResources::class)->delete($this->c['admin'], CommunityResource::query()->findOrFail($resource->id), ['ground' => 'policy_spam']));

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

test('a person who may remove the member but not decide on the open report of the profile is refused with a rule', function () {
    $moderator = trmModerators(['delete_content' => false, 'manage_members' => true]);
    $case = trmReport('profile', $this->c['member']->cuid);

    $answer = trmRemoveMember($moderator, $this->c['member'], ['ground' => 'policy_spam', 'note' => 'Only links.'])->assertStatus(422);

    expect($answer->json('message'))->toBe('You cannot remove this member. Ask a person of the team who can delete content.')
        ->and($case->refresh()->isOpen())->toBeTrue()
        ->and($this->c['member']->fresh()?->belongsToCommunity($this->c['community']))->toBeTrue();
});

test('a decision in the queue makes no second case, for each kind and for the member', function (string $kind) {
    $item = trmItem($kind, $this->c['member']);
    $case = trmReport($kind, $item->cuid);

    app(DecidesModerationCases::class)->decide($this->c['admin'], $this->c['community'], $case, ['content_action' => 'removed', 'remove_member' => true, 'ground' => 'policy_spam']);

    expect(ModerationCase::query()->sole()->source->value)->toBe('report')
        ->and($case->refresh()->member_removed)->toBeTrue();
})->with(['post', 'comment', 'chat_message', 'resource']);

test('the delete for a decision takes the open case of this item only, from a person who may decide on it', function (string $kind) {
    $item = trmItem($kind, $this->c['member']);
    $case = trmReport($kind, $item->cuid);
    $otherCase = trmReport($kind, trmItem($kind, $this->c['member'])->cuid);
    $log = trmLog();
    $remove = fn (User $user, ModerationCase $with) => match (true) {
        $item instanceof Post => app(DeletesPosts::class)->removeByDecision($user, $item, $with),
        $item instanceof Comment => app(DeletesComments::class)->removeByDecision($user, $item, $with),
        $item instanceof CommunityResource => app(DeletesCommunityResources::class)->removeByDecision($user, $item, $with),
    };

    expect(fn () => $remove($this->c['admin'], $otherCase))->toThrow(AuthorizationException::class)
        ->and(fn () => $remove($this->c['member'], $case))->toThrow(AuthorizationException::class);
    $case->forceFill(['status' => 'decided', 'content_action' => 'kept', 'decided_at' => now(), 'closed_at' => now()])->save();
    expect(fn () => $remove($this->c['admin'], $case))->toThrow(AuthorizationException::class)
        ->and($item->fresh())->not->toBeNull()
        ->and(array_filter($log->getArrayCopy(), static fn (string $line): bool => str_contains($line, 'deleted')))->toBe([]);
})->with(['post', 'comment', 'resource']);

test('the actions refuse a person without the right before their first log line', function () {
    $post = trmItem('post', $this->c['admin']);
    $comment = trmItem('comment', $this->c['admin']);
    $resource = trmItem('resource', $this->c['admin']);
    $log = trmLog();

    foreach ([
        fn () => app(DeletesPosts::class)->delete($this->c['moderator'], $post),
        fn () => app(DeletesComments::class)->delete($this->c['moderator'], $comment),
        fn () => app(DeletesCommunityResources::class)->delete($this->c['moderator'], $resource),
        fn () => app(RemovesCommunityMembers::class)->remove($this->c['moderator'], $this->c['community'], $this->c['admin']->cuid),
    ] as $attempt) {
        expect($attempt)->toThrow(AuthorizationException::class);
    }
    expect($log->getArrayCopy())->toBe([]);
});
