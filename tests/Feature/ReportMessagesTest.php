<?php

use App\ApiRoutes;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\Notifications\Notifies;
use App\Contracts\Posts\DeletesPosts;
use App\Contracts\Reports\ClosesModerationCases;
use App\Contracts\Reports\DecidesModerationCases;
use App\Contracts\Reports\WithdrawsReports;
use App\Contracts\Users\BlocksMembers;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiNotificationKind;
use App\Events\Notifications\NotificationsChanged;
use App\Jobs\TellAboutModerationCases;
use App\Models\Comment;
use App\Models\Community;
use App\Models\MailDelivery;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\Post;
use App\Models\Report;
use App\Models\Space;
use App\Models\User;
use App\Support\ModerationStatement;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The messages about a decision on a report (#1480, ADR 0081): who gets a line, its words, who reads it, and how it goes.
 * The emails are in ReportMessagesMailTest.
 *
 * The queue is "sync" in the tests: the jobs run when the caller commits.
 */

beforeEach(function () {
    config()->set('mail.rate_limit_per_second', 0);
    Mail::fake();
    // A private community
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['name' => 'Notes']);
    $this->space = Space::factory()->create(['community_id' => $this->community->id]);
    $this->author = $this->c['member'];
    $this->author->update(['name' => 'Aurelia Authorname', 'username' => 'aurelia-u']);
    $this->reporter = User::factory()->withUserProfile()->create(['name' => 'Rupert Reportername', 'username' => 'rupert-u']);
    $this->community->users()->attach($this->reporter, ['role' => KnowiiCommunityMemberRole::Member]);
});

/**
 * An open case on a post of the author, reported by the reporter
 */
function rmtCase(?User $reporter = null, array $post = []): ModerationCase
{
    $item = Post::factory()->inSpace(test()->space)->create(['author_id' => test()->author->id, 'title' => 'Qxtitle offer', 'body' => 'Qxbody words', ...$post]);
    $case = ModerationCase::factory()->onPost($item)->create();
    Report::factory()->on($case)->by($reporter ?? test()->reporter)->create();

    return $case;
}

/**
 * @param  array<string, mixed>  $body
 */
function rmtDecide(ModerationCase $case, array $body, ?User $by = null): ModerationCase
{
    return app(DecidesModerationCases::class)->decide($by ?? test()->c['owner'], $case->community, $case, $body);
}

const RMT_REMOVE = ['content_action' => 'removed', 'ground' => 'policy_spam', 'note' => 'Qxnote for the author'];

/**
 * @return list<array{0: int, 1: string}> the recipient and the kind of each line, in the order of the ids
 */
function rmtLines(): array
{
    return array_values(Notification::query()->orderBy('id')->get()->map(fn (Notification $line): array => [$line->user_id, $line->kind->value])->all());
}

/**
 * @param  list<string>  $abilities
 */
function rmtList(User $user, array $abilities = ['notifications:read', 'reports:read'], string $query = ''): TestResponse
{
    Sanctum::actingAs($user->fresh(), $abilities);

    return test()->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS).$query)->assertOk();
}

// Who is told, and the words

test('a removed post tells its author and the person who reported it, each with their own words (#1480)', function () {
    $case = rmtDecide(rmtCase(), RMT_REMOVE);

    expect(rmtLines())->toBe([[$this->author->id, 'moderation_decision'], [$this->reporter->id, 'report_result']]);

    $line = rmtList($this->author)->assertJsonCount(1, 'data')->json('data.0');
    expect($line['message'])->toBe('Your post in Notes was removed')
        ->and($line['level'])->toBe(0)
        ->and($line['reason'])->toBe('decision_about_you')
        ->and($line['target']['decision_cuid'])->toBe($case->cuid)
        ->and($line['target']['report_cuid'])->toBeNull();

    $line = rmtList($this->reporter)->assertJsonCount(1, 'data')->json('data.0');
    expect($line['message'])->toBe('Your report on a post in Notes was handled: removed')
        ->and($line['level'])->toBe(0)
        ->and($line['reason'])->toBe('sent_report')
        ->and($line['target']['report_cuid'])->toBe(Report::query()->sole()->cuid)
        ->and($line['target']['decision_cuid'])->toBeNull();
});

test('the line of each decision for the author, and the result for the reporter (#1480)', function (array $decision, ?string $author, string $reporter) {
    $case = ModerationCase::factory()->onPost(Post::factory()->inSpace($this->space)->create(['author_id' => $this->author->id]))->decided($decision[0], $this->c['owner'])->create(['member_removed' => $decision[1], 'ground' => $author === null ? null : 'policy_spam']);
    Report::factory()->on($case)->by($this->reporter)->create();

    app(Notifies::class)->notifyModeration([$case->id]);

    if ($author === null) {
        rmtList($this->author)->assertJsonCount(0, 'data');
    } else {
        rmtList($this->author)->assertJsonPath('data.0.message', $author);
    }
    rmtList($this->reporter)->assertJsonCount(1, 'data')->assertJsonPath('data.0.message', 'Your report on a post in Notes was handled: '.$reporter);
})->with([
    'kept: the author reads nothing' => [[KnowiiModerationContentAction::Kept, false], null, 'kept'],
    'removed' => [[KnowiiModerationContentAction::Removed, false], 'Your post in Notes was removed', 'removed'],
    'removed with the member' => [[KnowiiModerationContentAction::Removed, true], 'Your post in Notes was removed, and you were removed from the community', 'removed'],
    'only the member' => [[KnowiiModerationContentAction::Kept, true], 'You were removed from Notes', 'kept, and the author was removed from the community'],
]);

test('a profile: the member reads that they were removed, and the reporter the same result; an event has its own article (#1480)', function () {
    $profile = ModerationCase::factory()->onProfile($this->author, $this->community)->decided(KnowiiModerationContentAction::Kept, $this->c['owner'])->create(['member_removed' => true, 'ground' => 'policy_impersonation']);
    Report::factory()->on($profile)->by($this->reporter)->create();
    app(Notifies::class)->notifyModeration([$profile->id]);

    rmtList($this->author)->assertJsonPath('data.0.message', 'You were removed from Notes');
    rmtList($this->reporter)->assertJsonPath('data.0.message', 'Your report on a profile in Notes was handled: removed from the community');
});

test('a removal without a report tells the author through each way that the team removes, and nobody else (#1480)', function () {
    $post = Post::factory()->inSpace($this->space)->create(['author_id' => $this->author->id]);
    app(DeletesPosts::class)->delete($this->c['owner'], $post, ['ground' => 'policy_spam', 'note' => 'Only links']);

    expect(rmtLines())->toBe([[$this->author->id, 'moderation_decision']]);
});

test('one’s own delete is no decision: nobody is told until the night, and then the reporter only (#1480)', function () {
    $case = rmtCase();
    app(DeletesPosts::class)->delete($this->author, Post::query()->sole());
    expect(rmtLines())->toBe([]);

    app(ClosesModerationCases::class)->closeGone(dryRun: true);
    expect(rmtLines())->toBe([]);

    app(ClosesModerationCases::class)->closeGone();
    expect(rmtLines())->toBe([[$this->reporter->id, 'report_result']])
        ->and($case->refresh()->status->value)->toBe('gone');
    rmtList($this->reporter)->assertJsonPath('data.0.message', 'Your report on a post in Notes was handled: no longer there');
});

test('a case that nobody decided on tells each reporter (#1480)', function () {
    $case = rmtCase();
    Report::factory()->on($case)->by($this->c['admin'])->create();
    ModerationCase::query()->whereKey($case->id)->update(['created_at' => now()->subDays(400)]);

    app(ClosesModerationCases::class)->closeNotDecided();

    expect(rmtLines())->toBe([[$this->reporter->id, 'report_result'], [$this->c['admin']->id, 'report_result']]);
    rmtList($this->reporter)->assertJsonPath('data.0.message', 'Your report on a post in Notes was handled: not decided');
});

test('a withdrawn report gets no result: before the decision, and on a case that the operator holds (#1480)', function () {
    $case = rmtCase();
    $second = Report::factory()->on($case)->by($this->c['admin'])->create();
    app(WithdrawsReports::class)->withdraw($this->c['admin'], $this->community, $second);
    $held = ModerationCase::factory()->onPost(Post::factory()->inSpace($this->space)->create(['author_id' => $this->author->id]))->held()->create();
    $kept = Report::factory()->on($held)->by($this->c['admin'])->create(['withdrawn_at' => now()]);
    Report::factory()->on($held)->by($this->reporter)->create();

    rmtDecide($case, RMT_REMOVE);
    rmtDecide($held, ['content_action' => 'kept']);

    expect(Report::query()->withoutGlobalScope(Report::NOT_WITHDRAWN)->whereKey($kept->id)->exists())->toBeTrue()
        ->and(rmtLines())->toBe([[$this->author->id, 'moderation_decision'], [$this->reporter->id, 'report_result'], [$this->reporter->id, 'report_result']]);
});

test('the person who decides knows the result of their own report: no line, and "Your reports" holds it (#1480)', function () {
    $case = rmtCase($this->c['moderator']);
    Report::factory()->on($case)->by($this->reporter)->create();

    rmtDecide($case, RMT_REMOVE, $this->c['moderator']);

    expect(rmtLines())->toBe([[$this->author->id, 'moderation_decision'], [$this->reporter->id, 'report_result']]);
    Sanctum::actingAs($this->c['moderator'], ['reports:read']);
    $this->getJson(ApiRoutes::path(ApiRoutes::USER_REPORTS))->assertOk()
        ->assertJsonPath('data.0.result', 'removed')
        ->assertJsonPath('data.0.result_text', ModerationStatement::DECIDED_BY_A_PERSON.' '.ModerationStatement::howToContest());
});

test('a decider who is also the author of the decision about them reads it: one person can have both roles (#1480)', function () {
    // The author reported the item themself, as the former host of an event can
    $case = ModerationCase::factory()->onPost(Post::factory()->inSpace($this->space)->create(['author_id' => $this->author->id]))->decided(KnowiiModerationContentAction::Removed, $this->c['owner'])->create();
    Report::factory()->on($case)->by($this->author)->create();

    app(Notifies::class)->notifyModeration([$case->id]);

    expect(rmtLines())->toBe([[$this->author->id, 'moderation_decision'], [$this->author->id, 'report_result']]);
});

test('an open case and a deleted account get nothing (#1480)', function () {
    $open = rmtCase();
    app(Notifies::class)->notifyModeration([$open->id]);
    expect(rmtLines())->toBe([]);

    $case = ModerationCase::factory()->onPost(Post::factory()->inSpace($this->space)->create(['author_id' => $this->author->id]))->decided(KnowiiModerationContentAction::Removed)->create(['author_id' => null]);
    Report::factory()->on($case)->create(['reporter_id' => null]);
    app(Notifies::class)->notifyModeration([$case->id]);
    expect(rmtLines())->toBe([]);
});

// Written once, and never for a decision that did not happen

test('a second run writes nothing twice, and the database holds the rule (#1480)', function () {
    Event::fake([NotificationsChanged::class]);
    $case = rmtDecide(rmtCase(), RMT_REMOVE);
    $mails = MailDelivery::query()->count();
    app(Notifies::class)->notifyModeration([$case->id]);

    expect(rmtLines())->toHaveCount(2)
        ->and(MailDelivery::query()->count())->toBe($mails)
        ->and($mails)->toBe(2);
    Event::assertDispatchedTimes(NotificationsChanged::class, 2);

    expect(fn () => DB::transaction(fn () => Notification::factory()->forCase($case, $this->reporter)->create()))->toThrow(QueryException::class, 'notifications_moderation_case_unique');
});

test('these lines wait for no notification email: they have an email of their own (#1480, #1393)', function () {
    rmtDecide(rmtCase(), RMT_REMOVE);

    expect(Notification::query()->whereIn('kind', ['moderation_decision', 'report_result'])->pluck('unseen_since')->all())->toBe([null, null])
        ->and(DB::table('notification_mail_waits')->count())->toBe(0);
});

test('two reporters of one item: each line opens the own report (#1480)', function () {
    $case = rmtCase();
    $second = Report::factory()->on($case)->by($this->c['admin'])->create();
    $first = Report::query()->where('reporter_id', $this->reporter->id)->sole();
    rmtDecide($case, RMT_REMOVE);

    expect(rmtList($this->reporter)->json('data.0.target.report_cuid'))->toBe($first->cuid)
        ->and(rmtList($this->c['admin'])->json('data.0.target.report_cuid'))->toBe($second->cuid);
});

test('the job waits for the commit of the decision, and holds 50 cases at most (#1480)', function () {
    Queue::fake();
    app(Notifies::class)->notifyModeration(range(1, 120));

    $jobs = Queue::pushed(TellAboutModerationCases::class);
    expect($jobs->map(static fn (TellAboutModerationCases $job): int => count($job->caseIds))->all())->toBe([50, 50, 20])
        ->and($jobs->every(static fn (TellAboutModerationCases $job): bool => $job->afterCommit === true && $job->queue === 'notifications'))->toBeTrue();
});

test('a token reads the kinds that need no other ability, and the others with the ability of each (#1480)', function (array $abilities, array $hidden) {
    Sanctum::actingAs($this->author, $abilities);
    $kinds = array_filter(KnowiiNotificationKind::cases(), static fn (KnowiiNotificationKind $kind): bool => ! in_array($kind, $hidden, true));
    $query = Notification::query()->readableWith($this->author);

    // An allow list: a kind that nobody named is not readable
    expect($query->getBindings())->toBe(array_column($kinds, 'value'))
        ->and($query->toSql())->toContain('"kind" in (')->not->toContain('not in');
})->with([
    'no other ability' => [['notifications:read'], [KnowiiNotificationKind::ModerationDecision, KnowiiNotificationKind::ReportResult, KnowiiNotificationKind::ReportNew, KnowiiNotificationKind::Storage, KnowiiNotificationKind::MemberPlaces, KnowiiNotificationKind::OwnershipUnanswered, KnowiiNotificationKind::OwnershipReceived, KnowiiNotificationKind::CohortPlace, KnowiiNotificationKind::CohortHost, KnowiiNotificationKind::CohortTakenOut]],
    'reports:read' => [['notifications:read', 'reports:read'], [KnowiiNotificationKind::ReportNew, KnowiiNotificationKind::Storage, KnowiiNotificationKind::MemberPlaces, KnowiiNotificationKind::OwnershipUnanswered, KnowiiNotificationKind::OwnershipReceived, KnowiiNotificationKind::CohortPlace, KnowiiNotificationKind::CohortHost, KnowiiNotificationKind::CohortTakenOut]],
    'moderation:read' => [['notifications:read', 'moderation:read'], [KnowiiNotificationKind::ModerationDecision, KnowiiNotificationKind::ReportResult, KnowiiNotificationKind::Storage, KnowiiNotificationKind::MemberPlaces, KnowiiNotificationKind::OwnershipUnanswered, KnowiiNotificationKind::OwnershipReceived, KnowiiNotificationKind::CohortPlace, KnowiiNotificationKind::CohortHost, KnowiiNotificationKind::CohortTakenOut]],
    'communities:read' => [['notifications:read', 'communities:read'], [KnowiiNotificationKind::ModerationDecision, KnowiiNotificationKind::ReportResult, KnowiiNotificationKind::ReportNew, KnowiiNotificationKind::CohortPlace, KnowiiNotificationKind::CohortHost, KnowiiNotificationKind::CohortTakenOut]],
    'all' => [['notifications:read', 'reports:read', 'moderation:read', 'communities:read', 'programs:read'], []],
]);

test('a decision that is rolled back tells nobody (#1480)', function () {
    $case = rmtCase();
    try {
        DB::transaction(function () use ($case): void {
            rmtDecide($case, RMT_REMOVE);
            throw new LogicException('stop');
        });
    } catch (LogicException) {
        // The rollback is the test
    }

    expect($case->refresh()->isOpen())->toBeTrue()
        ->and(Notification::query()->count())->toBe(0)
        ->and(MailDelivery::query()->count())->toBe(0);
});

test('a line has exactly one item, and a case is one of them (#1480)', function () {
    $case = rmtDecide(rmtCase(), RMT_REMOVE);
    $comment = Comment::factory()->onPost(Post::factory()->inSpace($this->space)->create())->create();

    expect(fn () => DB::transaction(fn () => Notification::factory()->forCase($case, $this->c['admin'])->create(['comment_id' => $comment->id])))->toThrow(QueryException::class, 'notifications_one_item')
        ->and(fn () => DB::transaction(fn () => Notification::factory()->forCase($case, $this->c['admin'])->create(['moderation_case_id' => null])))->toThrow(QueryException::class, 'notifications_one_item');
});

// Who reads the line

test('a removed member, and a member who left the private community, read the message and its statement; nobody else does (#1480)', function () {
    app(LeavesCommunities::class)->leave($this->reporter, $this->community);
    $case = rmtDecide(rmtCase(), ['content_action' => 'removed', 'remove_member' => true, 'ground' => 'policy_spam']);
    foreach ([$this->author, $this->reporter] as $person) {
        expect($this->community->refresh()->users()->whereKey($person->id)->exists())->toBeFalse();
    }

    // The author: the line, its count and the statement
    rmtList($this->author)->assertJsonCount(1, 'data')->assertJsonPath('data.0.message', 'Your post in Notes was removed, and you were removed from the community');
    $this->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS_COUNT))->assertOk()->assertJsonPath('data.count', 1);
    $this->getJson(ApiRoutes::path(ApiRoutes::USER_MODERATION_DECISIONS))->assertOk()->assertJsonPath('data.0.cuid', $case->cuid)
        ->assertJsonPath('data.0.statement.effect', 'Your post is removed everywhere on the platform, for good. The removal stops you from joining the community again by yourself, until the team lets you back.');
    // The reporter who left: the line and the result
    rmtList($this->reporter)->assertJsonCount(1, 'data')->assertJsonPath('data.0.message', 'Your report on a post in Notes was handled: removed');
    $this->getJson(ApiRoutes::path(ApiRoutes::USER_REPORTS))->assertOk()->assertJsonPath('data.0.result_label', 'Removed');

    foreach ([$this->c['owner'], $this->c['admin'], $this->c['moderator'], $this->c['outsider']] as $other) {
        rmtList($other)->assertJsonCount(0, 'data');
        $this->getJson(ApiRoutes::path(ApiRoutes::USER_MODERATION_DECISIONS))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(ApiRoutes::path(ApiRoutes::USER_REPORTS))->assertOk()->assertJsonCount(0, 'data');
    }
});

test('a leave after the message keeps it, and every read of the list keeps it (#1480)', function () {
    rmtDecide(rmtCase(), RMT_REMOVE);
    foreach ([$this->author, $this->reporter] as $person) {
        app(LeavesCommunities::class)->leave($person->fresh(), $this->community);
        rmtList($person)->assertJsonCount(1, 'data');
        rmtList($person)->assertJsonCount(1, 'data');
    }
});

test('a mute of the space and a block change nothing (#1480)', function () {
    app(BlocksMembers::class)->block($this->reporter, $this->author);
    app(BlocksMembers::class)->block($this->author, $this->reporter);
    rmtDecide(rmtCase(), RMT_REMOVE);

    expect(rmtLines())->toHaveCount(2);
    rmtList($this->reporter)->assertJsonCount(1, 'data');
    rmtList($this->author)->assertJsonCount(1, 'data');
});

test('a line goes when its person has no role in the case: another author, or a withdrawn report (#1480)', function () {
    $case = rmtDecide(rmtCase(), RMT_REMOVE);
    ModerationCase::query()->whereKey($case->id)->update(['author_id' => $this->c['admin']->id]);
    Report::query()->update(['withdrawn_at' => now()]);

    rmtList($this->author)->assertJsonCount(0, 'data');
    rmtList($this->reporter)->assertJsonCount(0, 'data');
    expect(rmtLines())->toBe([]);
});

test('the reader opens the line and marks it done; another person finds nothing (#1480)', function () {
    rmtDecide(rmtCase(), RMT_REMOVE);
    app(LeavesCommunities::class)->leave($this->reporter, $this->community);
    $line = Notification::query()->where('user_id', $this->reporter->id)->sole();
    $read = ApiRoutes::path(ApiRoutes::NOTIFICATION_READ, [ApiRoutes::PARAM_NOTIFICATION => $line->cuid]);

    Sanctum::actingAs($this->author, ['*']);
    $this->putJson($read)->assertNotFound();
    Sanctum::actingAs($this->reporter->fresh(), ['*']);
    $this->putJson($read)->assertOk()->assertJsonPath('data.target.report_cuid', Report::query()->sole()->cuid);
    expect($line->refresh()->read_at)->not->toBeNull();
    $this->postJson(ApiRoutes::path(ApiRoutes::NOTIFICATION_UNREAD, [ApiRoutes::PARAM_NOTIFICATION => $line->cuid]))->assertOk();
    expect($line->refresh()->read_at)->toBeNull();
});

test('a token without reports:read gets these lines nowhere, and the other lines as before (#1480)', function () {
    rmtDecide(rmtCase(), RMT_REMOVE);
    $post = Post::factory()->inSpace($this->space)->create(['author_id' => $this->reporter->id]);
    $comment = Comment::factory()->onPost($post)->create(['author_id' => $this->c['admin']->id]);
    Notification::factory()->forComment($comment, $this->reporter)->create(['kind' => KnowiiNotificationKind::PostComment]);
    $line = Notification::query()->where('user_id', $this->reporter->id)->where('kind', 'report_result')->sole();
    $read = ApiRoutes::path(ApiRoutes::NOTIFICATION_READ, [ApiRoutes::PARAM_NOTIFICATION => $line->cuid]);
    $abilities = ['notifications:read', 'notifications:write', 'communities:read'];

    rmtList($this->reporter, $abilities)->assertJsonCount(1, 'data')->assertJsonPath('data.0.kind', 'post_comment')->assertJsonPath('data.0.message', null);
    $this->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS_COUNT))->assertOk()->assertJsonPath('data.count', 1);
    $this->putJson($read)->assertNotFound();
    $this->postJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS_SEEN), ['notification_cuids' => [$line->cuid]])->assertOk();
    expect($line->refresh()->seen_at)->toBeNull();
    $catchUp = ApiRoutes::path(ApiRoutes::COMMUNITY_CATCH_UP, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]).'?since='.now()->subDay()->toDateString();
    expect(array_column($this->getJson($catchUp)->assertOk()->json('data.lines'), 'message'))->not->toContain('Your report on a post in Notes was handled: removed');

    // The same token with the ability
    rmtList($this->reporter, [...$abilities, 'reports:read'])->assertJsonCount(2, 'data');
    $this->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS_COUNT))->assertOk()->assertJsonPath('data.count', 2);
    expect(array_column($this->getJson($catchUp)->assertOk()->json('data.lines'), 'message'))->toContain('Your report on a post in Notes was handled: removed');
    $this->postJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS_SEEN), ['notification_cuids' => [$line->cuid]])->assertOk();
    expect($line->refresh()->seen_at)->not->toBeNull();
});

// What a line never says

test('the author never reads who reported or decided, and the reporter reads nothing about the item or its author (#1480)', function () {
    $case = rmtDecide(rmtCase(), RMT_REMOVE);
    $owner = $this->c['owner'];

    $author = rmtList($this->author)->getContent();
    foreach ([$this->reporter->name, $this->reporter->username, $this->reporter->cuid, Report::query()->sole()->cuid, $owner->cuid, $owner->username] as $hidden) {
        expect($author)->not->toContain($hidden);
    }
    $reporter = rmtList($this->reporter)->getContent();
    foreach ([$this->author->name, $this->author->username, $this->author->cuid, 'Qxtitle', 'Qxbody', 'Qxnote', 'Spam', $case->cuid, $owner->cuid, $owner->username] as $hidden) {
        expect($reporter)->not->toContain($hidden);
    }
});

test('the words of the result: who decided, why nobody did, and how to contest, the same for every result (#1480)', function (string $result, ?string $first) {
    config()->set('legal.contact_email', 'operator@example.com');
    $case = ModerationCase::factory()->onPost(Post::factory()->inSpace($this->space)->create());
    $case = match ($result) {
        'open' => $case->create(),
        'gone' => $case->gone()->create(),
        'not_decided' => $case->gone()->create(['status' => 'not_decided']),
        'removed' => $case->decided(KnowiiModerationContentAction::Removed)->create(),
        'kept' => $case->kept()->create(),
        'kept_member_removed' => $case->kept()->create(['member_removed' => true, 'ground' => 'policy_spam']),
    };
    Report::factory()->on($case)->by($this->reporter)->create();
    Sanctum::actingAs($this->reporter, ['reports:read']);

    $this->getJson(ApiRoutes::path(ApiRoutes::USER_REPORTS))->assertOk()->assertJsonPath('data.0.result', $result)
        ->assertJsonPath('data.0.result_text', $first === null ? null : $first.' If you think this is wrong, write to operator@example.com within six months. You can also go to a court.');
})->with([
    ['open', null],
    ['gone', 'The post went before the team decided.'],
    ['not_decided', 'The team did not decide.'],
    ['removed', 'A person of the team decided. No automated tool was used.'],
    ['kept', 'A person of the team decided. No automated tool was used.'],
    ['kept_member_removed', 'A person of the team decided. No automated tool was used.'],
]);

// The end of a line

test('the lines go with their case, their community and their account (#1480)', function () {
    $case = rmtDecide(rmtCase(), RMT_REMOVE);
    $other = rmtDecide(rmtCase(), RMT_REMOVE);
    $case->delete();
    expect(Notification::query()->pluck('moderation_case_id')->unique()->all())->toBe([$other->id]);

    $this->reporter->delete();
    expect(rmtLines())->toBe([[$this->author->id, 'moderation_decision']]);

    Community::query()->whereKey($this->community->id)->delete();
    expect(rmtLines())->toBe([]);
});
