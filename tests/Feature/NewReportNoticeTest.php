<?php

use App\Actions\Notifications\Notify;
use App\ApiRoutes;
use App\Contracts\AccessGroups\RemovesAccessGroupMembers;
use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Contracts\Communities\UpdatesModeratorPermissions;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\Events\UpdatesEvents;
use App\Contracts\Notifications\ListsNotifications;
use App\Contracts\Notifications\Notifies;
use App\Contracts\Notifications\PrunesNotifications;
use App\Contracts\Reports\ClosesModerationCases;
use App\Contracts\Reports\DecidesModerationCases;
use App\Contracts\Reports\ReportsContent;
use App\Contracts\Reports\WithdrawsReports;
use App\Contracts\Spaces\DeletesSpaces;
use App\Contracts\Spaces\UpdatesSpaces;
use App\Contracts\Users\BlocksMembers;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiSpaceNotificationLevel;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\CommunityMembers\CommunityMembersChanged;
use App\Events\Notifications\NotificationsChanged;
use App\Jobs\PruneUnviewableNotifications;
use App\Jobs\TellAboutNewReport;
use App\Models\AccessGroup;
use App\Models\Event as EventModel;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\NotificationSpaceLevel;
use App\Models\Post;
use App\Models\Report;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\ModerationCases;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The line about a new report for the people who decide on it (#1480, ADR 0081): who gets it, its words, who keeps it and
 * when it goes. The emails are in NewReportMailTest.
 *
 * The queue is "sync" in the tests: the jobs run when the caller commits.
 */

beforeEach(function () {
    config()->set('mail.rate_limit_per_second', 0);
    Mail::fake();
    nrnStart();
});

function nrnStart(): void
{
    $t = test();
    $t->c = communityWithMembers();
    $t->community = $t->c['community'];
    $t->community->update(['name' => 'Notes']);
    $t->group = SpaceGroup::factory()->create(['community_id' => $t->community->id]);
    $t->space = Space::factory()->inGroup($t->group)->create(['name' => 'Open discussion']);
    $t->author = $t->c['member'];
    $t->author->update(['name' => 'Aurelia Authorname', 'username' => 'aurelia-u']);
    $t->reporter = User::factory()->withUserProfile()->create(['name' => 'Rupert Reportername', 'username' => 'rupert-u']);
    $t->community->users()->attach($t->reporter, ['role' => KnowiiCommunityMemberRole::Member]);
}

/**
 * Runs the change one time, just before the job takes the lock of the case: after the job listed the people
 */
function nrnBeforeTheLock(Closure $change): void
{
    $isDone = false;
    DB::beforeExecuting(static function (string $query) use ($change, &$isDone): void {
        if (! $isDone && str_starts_with($query, 'select * from "moderation_cases"') && str_ends_with($query, 'for no key update')) {
            $isDone = true;
            $change();
        }
    });
}

/**
 * An open case on a post of the author, reported by the reporter, and written without the messages
 *
 * @param  array<string, mixed>  $state
 */
function nrnCase(?Space $space = null, array $state = [], ?User $reporter = null): ModerationCase
{
    $post = Post::factory()->inSpace($space ?? test()->space)->create(['author_id' => test()->author->id, 'title' => 'Qxtitle offer', 'body' => 'Qxbody words']);
    $case = ModerationCase::factory()->onPost($post)->create($state);
    Report::factory()->on($case)->by($reporter ?? test()->reporter)->create();

    return $case;
}

/**
 * A line about a new report on the case, for each of these people of communityWithMembers()
 */
function nrnLines(ModerationCase $case, string ...$names): void
{
    foreach ($names as $name) {
        Notification::factory()->forCase($case, test()->c[$name], KnowiiNotificationKind::ReportNew)->create(['dedupe_key' => 'report_new:'.$case->id]);
    }
}

/**
 * The people of communityWithMembers() who have a line about a new report in the database, in the order of their role
 *
 * @return list<string>
 */
function nrnHolders(?ModerationCase $case = null): array
{
    $ids = Notification::query()->where('kind', 'report_new')->when($case !== null, fn ($query) => $query->where('moderation_case_id', $case?->id))->pluck('user_id')->all();

    return array_values(array_filter(['owner', 'admin', 'moderator', 'member', 'outsider'], static fn (string $name): bool => in_array(test()->c[$name]->id, $ids, true)));
}

/**
 * The number in the bell of the person: the read deletes the lines that no longer stand
 */
function nrnRead(User $user): int
{
    return app(ListsNotifications::class)->unseenCount(User::query()->findOrFail($user->id));
}

/**
 * The reporter (or another member) reports a new post of the author, through the action
 */
function nrnReport(string $reason = 'spam', ?User $by = null, ?Post $post = null): Report
{
    $post ??= Post::factory()->inSpace(test()->space)->create(['author_id' => test()->author->id, 'title' => 'Qxtitle offer', 'body' => 'Qxbody words']);

    return app(ReportsContent::class)->report(User::query()->findOrFail(($by ?? test()->reporter)->id), test()->community, [
        'item_kind' => 'post', 'item_cuid' => $post->cuid, 'reason' => $reason, 'text' => 'Qxtext of the report', 'good_faith' => true,
    ]);
}

/**
 * @param  list<string>  $abilities
 */
function nrnList(User $user, array $abilities = ['notifications:read', 'moderation:read'], string $query = ''): TestResponse
{
    Sanctum::actingAs(User::query()->findOrFail($user->id), $abilities);

    return test()->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS).$query)->assertOk();
}

/**
 * Another member who can report
 */
function nrnMember(): User
{
    $user = User::factory()->withUserProfile()->create();
    test()->community->users()->attach($user, ['role' => KnowiiCommunityMemberRole::Member]);

    return $user;
}

// A new report tells the people who may decide on it

test('a new report tells each person who may decide, and nobody else (#1480)', function () {
    $report = nrnReport('harassment');

    expect(nrnHolders())->toBe(['owner', 'admin', 'moderator'])->and(Notification::query()->count())->toBe(3);
    $line = nrnList($this->c['moderator'])->assertJsonCount(1, 'data')->json('data.0');
    expect($line['kind'])->toBe('report_new')
        ->and($line['level'])->toBe(1)
        ->and($line['reason'])->toBe('moderates_community')
        ->and($line['message'])->toBe('Report: Harassment or hate in Open discussion')
        ->and($line['target']['moderation_case_cuid'])->toBe($report->moderationCase->cuid)
        ->and($line['target']['decision_cuid'])->toBeNull()
        ->and($line['target']['report_cuid'])->toBeNull()
        ->and([$line['actor'], $line['actors'], $line['others_count'], $line['title'], $line['excerpt'], $line['space']])->toBe([null, [], 0, null, '', null]);
});

test('the people follow the rank of the author and the right of the moderators (#1480)', function (Closure $given, array $told) {
    $given();
    nrnReport();

    expect(nrnHolders())->toBe($told);
})->with([
    'the author is a moderator' => [fn () => test()->community->users()->updateExistingPivot(test()->author->id, ['role' => 'moderator']), ['owner', 'admin']],
    'the author is an admin' => [fn () => test()->community->users()->updateExistingPivot(test()->author->id, ['role' => 'admin']), ['owner']],
    'the moderators do not delete content' => [fn () => test()->community->update(['moderator_permissions' => [...test()->community->moderatorPermissions(), 'delete_content' => false]]), ['owner', 'admin']],
]);

test('a person of the team who reports gets no line about their own report, and gets one when another person reports the item too (#1480)', function () {
    $report = nrnReport(by: $this->c['moderator']);
    expect(nrnHolders())->toBe(['owner', 'admin']);

    nrnReport('harassment', post: Post::query()->sole());

    expect(nrnHolders())->toBe(['owner', 'admin', 'moderator']);
    // Each one reads the reasons of the others only
    nrnList($this->c['moderator'])->assertJsonPath('data.0.message', 'Report: Harassment or hate in Open discussion');
    nrnList($this->c['admin'])->assertJsonPath('data.0.message', 'Report: Spam, Harassment or hate in Open discussion');
    expect(Notification::query()->count())->toBe(3)->and($report->moderationCase->reports()->count())->toBe(2);
});

test('the own second report of a person of the team does not make their line new again (#1480)', function () {
    nrnReport();
    Notification::query()->update(['seen_at' => now(), 'updated_at' => now()->subHour()]);
    nrnReport('harassment', $this->c['moderator'], Post::query()->sole());

    $seen = Notification::query()->pluck('seen_at', 'user_id');
    expect($seen[$this->c['moderator']->id])->not->toBeNull()->and($seen[$this->c['owner']->id])->toBeNull();
});

test('the words of the place: a direct message, a profile, and a space that is gone (#1480)', function (Closure $case, string $message) {
    $case = $case();
    $report = Report::factory()->on($case)->by($this->reporter)->create();
    app(Notifies::class)->notifyReport($report);

    nrnList($this->c['owner'])->assertJsonPath('data.0.message', $message);
})->with([
    'a direct message' => [fn () => ModerationCase::factory()->onProfile(test()->author, test()->community)->create(['item_kind' => 'direct_message', 'profile_user_id' => null]), 'Report: Spam in a direct message'],
    'a profile' => [fn () => ModerationCase::factory()->onProfile(test()->author, test()->community)->create(), 'Report: Spam on a profile'],
    'a space that is gone' => [fn () => ModerationCase::factory()->onPost(Post::factory()->inSpace(test()->space)->create())->create(['post_id' => null, 'space_id' => null]), 'Report: Spam in Notes'],
]);

test('a withdrawn report leaves the words (#1480)', function () {
    $report = nrnReport('illegal');
    nrnReport('spam', nrnMember(), Post::query()->sole());
    nrnList($this->c['owner'])->assertJsonPath('data.0.message', 'Report: Spam, Against the law in Open discussion');

    app(WithdrawsReports::class)->withdraw($this->reporter, $this->community, $report);

    nrnList($this->c['owner'])->assertJsonPath('data.0.message', 'Report: Spam in Open discussion');
});

test('the reason of a reporter whose account is deleted stays in the words (#1480)', function () {
    $report = nrnReport('illegal');
    Report::factory()->on($report->moderationCase)->create(['reporter_id' => null, 'reason' => 'spam']);

    nrnList($this->c['owner'])->assertJsonPath('data.0.message', 'Report: Spam, Against the law in Open discussion');
});

test('a mute of the space and a block of the reporter do not stop the line (#1480)', function () {
    NotificationSpaceLevel::query()->create(['user_id' => $this->c['moderator']->id, 'space_id' => $this->space->id, 'level' => KnowiiSpaceNotificationLevel::None]);
    app(BlocksMembers::class)->block($this->c['moderator'], $this->reporter);

    nrnReport();

    expect(nrnHolders())->toContain('moderator');
    nrnList($this->c['moderator'])->assertJsonCount(1, 'data');
});

// One line per case until it is read

test('the next report makes the line new again when it is not read, and moves it up (#1480)', function () {
    $this->travelTo(now()->subHours(2)->startOfSecond());
    nrnReport();
    Notification::query()->update(['seen_at' => now()]);
    $first = Notification::query()->orderBy('id')->pluck('id')->all();
    $this->travel(1)->hours();
    Event::fake([NotificationsChanged::class]);

    nrnReport('harassment', nrnMember(), Post::query()->sole());

    $lines = Notification::query()->orderBy('id')->get();
    expect($lines->modelKeys())->toBe($first)
        ->and($lines->every(fn (Notification $line): bool => $line->seen_at === null && $line->updated_at->eq(now()) && $line->unseen_since?->eq(now()) === true))->toBeTrue();
    Event::assertDispatchedTimes(NotificationsChanged::class, 3);
});

test('a line that nobody saw keeps the date of its first report (#1480)', function () {
    $this->travelTo(now()->subHours(2)->startOfSecond());
    $start = now()->toImmutable();
    nrnReport();
    $this->travel(1)->hours();
    nrnReport('harassment', nrnMember(), Post::query()->sole());

    expect(Notification::query()->where('user_id', $this->c['owner']->id)->sole()->unseen_since?->eq($start))->toBeTrue();
});

test('after a read line, the next report gives a new line, and the read one stays read (#1480)', function () {
    $this->travelTo(now()->subHours(2)->startOfSecond());
    nrnReport();
    $read = Notification::query()->where('user_id', $this->c['owner']->id)->sole();
    $read->forceFill(['seen_at' => now(), 'read_at' => now()])->save();
    $this->travel(1)->hours();
    nrnReport('harassment', nrnMember(), Post::query()->sole());

    expect(Notification::query()->where('user_id', $this->c['owner']->id)->count())->toBe(2)
        ->and($read->refresh()->read_at)->not->toBeNull()
        ->and(Notification::query()->where('user_id', $this->c['admin']->id)->count())->toBe(1);
    // Both go with the case
    app(DecidesModerationCases::class)->decide($this->c['admin'], $this->community, ModerationCase::query()->sole(), ['content_action' => 'kept']);
    expect(nrnHolders())->toBe([]);
});

test('a second run of the job writes nothing, also after the person read the line (#1480)', function () {
    $report = nrnReport();
    $this->travel(5)->minutes();
    Notification::query()->where('user_id', $this->c['owner']->id)->update(['seen_at' => now(), 'read_at' => now()]);
    $before = DB::table('notifications')->orderBy('id')->get()->all();
    Event::fake([NotificationsChanged::class]);

    app(Notifies::class)->notifyReport($report);

    expect(DB::table('notifications')->orderBy('id')->get()->all())->toEqual($before);
    Event::assertNotDispatched(NotificationsChanged::class);
});

test('the same report sent again by the same person tells nobody again (#1480)', function () {
    nrnReport();
    Notification::query()->update(['seen_at' => now()]);
    $this->travel(5)->minutes();
    nrnReport('harassment', post: Post::query()->sole());

    expect(Notification::query()->whereNull('seen_at')->count())->toBe(0);
});

// When it is written

test('the job goes after the commit, on the queue of the notifications, and holds the id only (#1480)', function () {
    Queue::fake();
    $report = nrnReport();

    $job = Queue::pushed(TellAboutNewReport::class)->sole();
    expect($job->afterCommit)->toBeTrue()->and($job->queue)->toBe('notifications')->and($job->reportId)->toBe($report->id);
});

test('nobody is told about a report that is rolled back, and inside Notify::silenced() (#1480)', function () {
    try {
        DB::transaction(function (): void {
            nrnReport();
            throw new RuntimeException('stop');
        });
    } catch (RuntimeException) {
    }
    expect(Report::query()->count())->toBe(0)->and(Notification::query()->count())->toBe(0);

    Notify::silenced(fn () => nrnReport());
    expect(Report::query()->count())->toBe(1)->and(Notification::query()->count())->toBe(0);
});

test('a report that was withdrawn, or whose case is closed, before the job ran tells nobody (#1480)', function () {
    $case = nrnCase(state: ['held_at' => now()]);
    $report = Report::query()->sole();
    $report->forceFill(['withdrawn_at' => now()])->save();
    app(Notifies::class)->deliverReport($report->id);

    $report->forceFill(['withdrawn_at' => null])->save();
    $case->forceFill(['status' => 'decided', 'content_action' => 'kept', 'decided_at' => now(), 'closed_at' => now()])->save();
    app(Notifies::class)->deliverReport($report->id);
    app(Notifies::class)->deliverReport($report->id + 1000);

    expect(Notification::query()->count())->toBe(0);
});

test('what changed after the job listed the people keeps the line away (#1480)', function (Closure $change, array $kept) {
    // The report of another person stands on the case, so only this report can be missing
    $case = nrnCase();
    $second = Report::factory()->on($case)->by(nrnMember())->create();
    nrnBeforeTheLock(static fn () => $change($case, $second));

    app(Notifies::class)->deliverReport($second->id);

    expect(nrnHolders())->toBe($kept);
})->with([
    'the report is withdrawn' => [fn (ModerationCase $case, Report $report) => Report::query()->whereKey($report->id)->delete(), []],
    'the case is closed' => [fn (ModerationCase $case) => ModerationCase::query()->whereKey($case->id)->update(['status' => 'gone', 'content_title' => null, 'content_copy' => null, 'closed_at' => now()]), []],
    'the moderators lose the right' => [fn () => test()->community->update(['moderator_permissions' => [...test()->community->moderatorPermissions(), KnowiiModeratorPermission::DeleteContent->value => false]]), ['owner', 'admin']],
]);

test('the job locks the account, then the case, then the last line of the person (#1480)', function () {
    $case = nrnCase();
    nrnLines($case, 'owner');
    $this->travel(1)->minutes();
    $report = Report::factory()->on($case)->by(nrnMember())->create();
    $this->community->users()->detach([$this->c['admin']->id, $this->c['moderator']->id]);
    $locks = [];
    DB::listen(static function ($query) use (&$locks): void {
        if (preg_match('/^select .* from "(\w+)" .*(for (?:no key )?update)$/', $query->sql, $found) === 1) {
            $locks[] = $found[1].' '.$found[2];
        }
    });

    app(Notifies::class)->deliverReport($report->id);

    expect(array_slice($locks, 0, 3))->toBe(['users for no key update', 'moderation_cases for no key update', 'notifications for update']);
});

test('a failure of the message never changes the answer of the reporter, and the log names no person (#1480)', function () {
    $this->mock(Notifies::class)->shouldReceive('notifyReport')->andThrow(new RuntimeException('Qxerror'));
    Log::spy();

    $report = nrnReport();

    expect($report->exists)->toBeTrue();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => $message === 'The team was not told about a new report'
        && $context === ['community' => $this->community->cuid, 'case' => $report->moderationCase->cuid, 'error' => RuntimeException::class])->once();
});

// What a line never says, and who reads it

test('no line, live update or export says who reported, who wrote the item, or its words (#1480)', function () {
    Event::fake([NotificationsChanged::class]);
    $report = nrnReport('illegal');
    $hidden = [$this->reporter->name, $this->reporter->username, $this->reporter->cuid, $report->cuid, $this->author->name, $this->author->username, $this->author->cuid, 'Qx'];

    $texts = [(string) nrnList($this->c['moderator'])->getContent()];
    Event::assertDispatched(NotificationsChanged::class, function (NotificationsChanged $event) use (&$texts): bool {
        $texts[] = (string) json_encode($event->broadcastWith());

        return true;
    });
    foreach ($texts as $text) {
        foreach ($hidden as $word) {
            expect($text)->not->toContain($word);
        }
    }
});

test('a token without moderation:read gets the line nowhere (#1480)', function () {
    nrnReport();
    $line = Notification::query()->where('user_id', $this->c['owner']->id)->sole();
    $read = ApiRoutes::path(ApiRoutes::NOTIFICATION_READ, [ApiRoutes::PARAM_NOTIFICATION => $line->cuid]);
    $abilities = ['notifications:read', 'notifications:write', 'reports:read', 'communities:read'];

    nrnList($this->c['owner'], $abilities)->assertJsonCount(0, 'data');
    $this->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS_COUNT))->assertOk()->assertJsonPath('data.count', 0);
    $this->putJson($read)->assertNotFound();

    nrnList($this->c['owner'], [...$abilities, 'moderation:read'])->assertJsonCount(1, 'data');
    $this->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS_COUNT))->assertOk()->assertJsonPath('data.count', 1);
    $this->putJson($read)->assertOk()->assertJsonPath('data.message', 'Report: Spam in Open discussion');
});

test('the card "Catch up" shows the line with its case (#1480)', function () {
    $report = nrnReport();
    Sanctum::actingAs(User::query()->findOrFail($this->c['admin']->id), ['*']);
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_CATCH_UP, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]).'?since='.now()->subDay()->toDateString();

    $line = collect($this->getJson($path)->assertOk()->json('data.lines'))->firstWhere('kind', 'needs_you');
    expect($line['message'])->toBe('Report: Spam in Open discussion')->and($line['target']['moderation_case_cuid'])->toBe($report->moderationCase->cuid);
});

test('a page of these lines runs a fixed number of queries (#1480)', function () {
    $queries = function (int $reports): int {
        for ($i = 0; $i < $reports; $i++) {
            app(Notifies::class)->notifyReport(Report::query()->where('moderation_case_id', nrnCase()->id)->sole());
        }
        Sanctum::actingAs(User::query()->findOrFail($this->c['owner']->id), ['*']);
        DB::enableQueryLog();
        $this->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();

        return $count;
    };

    expect($queries(1))->toBe($queries(15));
});

// Whom an open case waits for: the rule of ModerationCasePolicy::view, and a report of another person

test('an open case waits for each person who may decide on it, the owner first (#1480)', function () {
    $case = nrnCase();
    $second = nrnCase();

    expect(ModerationCases::awaitedDeciders([$case->id, $second->id]))->toBe([
        $case->id => [$this->c['owner']->id, $this->c['admin']->id, $this->c['moderator']->id],
        $second->id => [$this->c['owner']->id, $this->c['admin']->id, $this->c['moderator']->id],
    ])->and(ModerationCases::awaitedDeciders([$case->id], [$this->c['admin']->id, $this->author->id]))->toBe([$case->id => [$this->c['admin']->id]])
        ->and(ModerationCases::awaitedDeciders([]))->toBe([]);
});

test('a case waits for nobody once it is closed, and not for the person who is its only reporter (#1480)', function () {
    $own = nrnCase(reporter: $this->c['admin']);
    expect(ModerationCases::awaitedDeciders([$own->id])[$own->id])->toBe([$this->c['owner']->id, $this->c['moderator']->id]);

    // Another person reported it too, and deleted the account later
    $second = Report::factory()->on($own)->by($this->reporter)->create();
    expect(ModerationCases::awaitedDeciders([$own->id])[$own->id])->toContain($this->c['admin']->id);
    $second->forceFill(['reporter_id' => null])->save();
    expect(ModerationCases::awaitedDeciders([$own->id])[$own->id])->toContain($this->c['admin']->id);
    // A withdrawn report of a case that the operator holds waits for nobody
    $second->forceFill(['withdrawn_at' => now()])->save();
    expect(ModerationCases::awaitedDeciders([$own->id])[$own->id])->not->toContain($this->c['admin']->id);

    foreach (['kept', 'gone'] as $closed) {
        $case = ModerationCase::factory()->onPost(Post::factory()->inSpace($this->space)->create(['author_id' => $this->author->id]))->{$closed}()->create();
        Report::factory()->on($case)->by($this->reporter)->create();
        expect(ModerationCases::awaitedDeciders([$case->id]))->toBe([]);
    }
});

// The line goes with the right to decide: when it is read, and with the job of each change

/**
 * The changes that end the right of somebody: what the change is in the database, and the people who keep their line
 */
dataset('new report: the changes', [
    'the moderators lose "delete content"' => [
        fn () => test()->community->update(['moderator_permissions' => [...test()->community->moderatorPermissions(), KnowiiModeratorPermission::DeleteContent->value => false]]),
        ['owner', 'admin'],
    ],
    'an admin becomes a member' => [fn () => test()->community->users()->updateExistingPivot(test()->c['admin']->id, ['role' => 'member']), ['owner', 'moderator']],
    'the author becomes a moderator' => [fn () => test()->community->users()->updateExistingPivot(test()->author->id, ['role' => 'moderator']), ['owner', 'admin']],
    'the author becomes an admin' => [fn () => test()->community->users()->updateExistingPivot(test()->author->id, ['role' => 'admin']), ['owner']],
    'the space goes to the groups' => [fn () => test()->space->update(['visibility' => KnowiiSpaceVisibility::Groups]), ['owner', 'admin']],
]);

test('a line that no longer stands is not read, also before any job ran (#1480)', function (Closure $change, array $kept) {
    $case = nrnCase();
    nrnLines($case, 'owner', 'admin', 'moderator');
    $change();

    foreach (['owner', 'admin', 'moderator'] as $name) {
        expect(nrnRead($this->c[$name]))->toBe(in_array($name, $kept, true) ? 1 : 0, $name);
    }
})->with('new report: the changes');

test('the job after a change of access deletes the lines that no longer stand, and tells the people (#1480)', function (Closure $change, array $kept) {
    $case = nrnCase();
    nrnLines($case, 'owner', 'admin', 'moderator');
    $change();
    Event::fake([NotificationsChanged::class]);

    PruneUnviewableNotifications::dispatch($this->community);

    expect(nrnHolders())->toBe($kept);
    Event::assertDispatchedTimes(NotificationsChanged::class, 3 - count($kept));
})->with('new report: the changes');

test('the switch of "delete content" starts the job; another right does not (#1480)', function () {
    nrnLines(nrnCase(), 'owner', 'admin', 'moderator');
    $switch = fn (array $rights) => app(UpdatesModeratorPermissions::class)->update($this->c['owner'], $this->community->refresh(), $rights);
    Queue::fake([PruneUnviewableNotifications::class]);

    $switch([KnowiiModeratorPermission::DeleteContent->value => true]);
    $other = collect(KnowiiModeratorPermission::cases())->first(fn (KnowiiModeratorPermission $right): bool => $right !== KnowiiModeratorPermission::DeleteContent && $this->community->moderatorsCan($right));
    if ($other !== null) {
        $switch([$other->value => false]);
    }
    Queue::assertNotPushed(PruneUnviewableNotifications::class);

    $switch([KnowiiModeratorPermission::DeleteContent->value => false]);
    Queue::assertPushedTimes(PruneUnviewableNotifications::class, 1);
});

test('the lines go with the actions themselves: the right, then a role (#1480)', function () {
    $case = nrnCase();
    nrnLines($case, 'owner', 'admin', 'moderator');

    app(UpdatesModeratorPermissions::class)->update($this->c['owner'], $this->community, [KnowiiModeratorPermission::DeleteContent->value => false]);
    expect(nrnHolders())->toBe(['owner', 'admin']);

    $this->community->users()->updateExistingPivot($this->c['admin']->id, ['role' => 'member']);
    event(new CommunityMembersChanged($this->community->cuid));
    expect(nrnHolders())->toBe(['owner']);
});

test('a transfer of the community: the former owner is an admin, and loses the line of a case about an admin (#1480)', function () {
    $this->community->users()->updateExistingPivot($this->author->id, ['role' => 'admin']);
    $aboutAdmin = nrnCase();
    $aboutMember = nrnCase();
    $aboutMember->forceFill(['author_id' => $this->c['outsider']->id])->save();
    nrnLines($aboutAdmin, 'owner');
    nrnLines($aboutMember, 'owner');

    app(TransfersCommunityOwnership::class)->transfer($this->c['owner'], $this->community, ['member' => $this->c['admin']->cuid, 'password' => 'password']);

    expect(nrnHolders($aboutAdmin))->toBe([])->and(nrnHolders($aboutMember))->toBe(['owner']);
});

test('a moderator who leaves the access group of the space loses the line, and the admins keep theirs (#1480)', function () {
    $space = Space::factory()->inGroup($this->group)->create(['visibility' => KnowiiSpaceVisibility::Groups]);
    $buyers = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Buyers']);
    $space->accessGroups()->attach($buyers);
    $buyers->members()->attach($this->c['moderator']);
    $case = nrnCase($space);
    nrnLines($case, 'owner', 'admin', 'moderator');
    expect(nrnRead($this->c['moderator']))->toBe(1);

    app(RemovesAccessGroupMembers::class)->remove($this->c['owner'], $buyers, $this->c['moderator']->cuid);

    expect(nrnHolders())->toBe(['owner', 'admin']);
});

test('a space that goes to the groups takes the line of a moderator who does not read it (#1480)', function () {
    nrnLines(nrnCase(), 'owner', 'admin', 'moderator');

    $buyers = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Buyers']);
    app(UpdatesSpaces::class)->update($this->c['owner'], $this->space, ['visibility' => 'groups', 'access_groups' => [$buyers->cuid]]);

    expect(nrnHolders())->toBe(['owner', 'admin']);
});

test('a person who leaves loses the line about a new report, and keeps the line about their own report (#1480)', function () {
    $case = nrnCase();
    nrnLines($case, 'owner', 'moderator');
    $decided = ModerationCase::factory()->onPost(Post::factory()->inSpace($this->space)->create(['author_id' => $this->author->id]))->kept($this->c['owner'])->create();
    Report::factory()->on($decided)->by($this->c['moderator'])->create();
    Notification::factory()->forCase($decided, $this->c['moderator'])->create();

    app(LeavesCommunities::class)->leave($this->c['moderator'], $this->community);

    expect(nrnHolders())->toBe(['owner'])
        ->and(Notification::query()->where('user_id', $this->c['moderator']->id)->sole()->kind)->toBe(KnowiiNotificationKind::ReportResult);
});

test('another host of the event: the people who no longer rank above the host lose the line (#1480)', function () {
    $events = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Events]);
    $event = EventModel::factory()->inSpace($events)->hostedBy($this->author)->create();
    $case = ModerationCase::factory()->onEvent($event)->create();
    Report::factory()->on($case)->by($this->reporter)->create();
    nrnLines($case, 'owner', 'admin', 'moderator');

    app(UpdatesEvents::class)->update($this->c['owner'], $event, ['title' => 'Another title']);
    expect(nrnHolders())->toBe(['owner', 'admin', 'moderator']);

    app(UpdatesEvents::class)->update($this->c['owner'], $event->refresh(), ['host_cuid' => $this->c['admin']->cuid]);
    expect(nrnHolders())->toBe(['owner']);
});

// A closed case waits for nobody

test('a decision takes the line of every person who could decide, read or not, and tells them (#1480)', function () {
    $case = nrnCase();
    $other = nrnCase();
    nrnLines($case, 'owner', 'admin', 'moderator');
    nrnLines($other, 'admin');
    Notification::query()->where('user_id', $this->c['admin']->id)->where('moderation_case_id', $case->id)->update(['seen_at' => now(), 'read_at' => now()]);
    Event::fake([NotificationsChanged::class]);

    app(DecidesModerationCases::class)->decide($this->c['moderator'], $this->community, $case, ['content_action' => 'kept']);

    expect(nrnHolders($case))->toBe([])->and(nrnHolders($other))->toBe(['admin']);
    // The three people of the team, and the reporter about the result
    foreach (['owner', 'admin', 'moderator'] as $name) {
        Event::assertDispatched(NotificationsChanged::class, fn (NotificationsChanged $event): bool => $event->userCuid === $this->c[$name]->cuid);
    }
    Event::assertDispatchedTimes(NotificationsChanged::class, 4);
});

test('a decision leaves no line that is read, before its job ran (#1480)', function () {
    $case = nrnCase();
    nrnLines($case, 'owner', 'admin');
    ModerationCase::query()->whereKey($case->id)->update(['status' => 'decided', 'content_action' => 'kept', 'decided_at' => now(), 'closed_at' => now()]);

    expect(nrnRead($this->c['owner']))->toBe(0)->and(nrnRead($this->c['admin']))->toBe(0);
});

test('the night takes the lines of the cases that it closes (#1480)', function () {
    $gone = nrnCase();
    $old = nrnCase(state: ['created_at' => now()->subDays(400)]);
    nrnLines($gone, 'owner', 'moderator');
    nrnLines($old, 'owner', 'moderator');
    Post::query()->whereKey($gone->post_id)->delete();

    app(ClosesModerationCases::class)->closeGone();
    expect(nrnHolders($gone))->toBe([])->and(nrnHolders($old))->toBe(['owner', 'moderator']);

    app(ClosesModerationCases::class)->closeNotDecided();
    expect(nrnHolders($old))->toBe([]);
});

test('a withdrawn report takes the lines with it when no report of another person is left, and the people are told (#1480)', function () {
    $case = nrnCase();
    $ofAdmin = Report::factory()->on($case)->by($this->c['admin'])->create();
    nrnLines($case, 'owner', 'admin', 'moderator');
    Event::fake([NotificationsChanged::class]);

    // The report of the admin stays: it waits for the others, not for the admin
    app(WithdrawsReports::class)->withdraw($this->reporter, $this->community, Report::query()->where('reporter_id', $this->reporter->id)->sole());
    expect(nrnHolders())->toBe(['owner', 'moderator']);
    Event::assertDispatchedTimes(NotificationsChanged::class, 1);

    app(WithdrawsReports::class)->withdraw($this->c['admin'], $this->community, $ofAdmin);
    expect(nrnHolders())->toBe([])->and(ModerationCase::query()->whereKey($case->id)->exists())->toBeFalse();
    Event::assertDispatchedTimes(NotificationsChanged::class, 3);
});

test('a withdraw runs again after a deadlock, and the lines go (#1480)', function () {
    withoutTestTransaction(function (): void {
        nrnStart();
        $case = nrnCase();
        nrnLines($case, 'owner', 'moderator');
        $ended = deadlockOnce('delete from "notifications"');

        app(WithdrawsReports::class)->withdraw($this->reporter, $this->community, Report::query()->sole());

        expect($ended)->toHaveCount(1)
            ->and(nrnHolders())->toBe([])
            ->and(ModerationCase::query()->whereKey($case->id)->exists())->toBeFalse();
    });
});

test('the deletion of a space takes the line of the people who may not decide any more, and tells them (#1480)', function () {
    $case = nrnCase();
    nrnLines($case, 'owner', 'admin', 'moderator');
    Event::fake([NotificationsChanged::class]);

    app(DeletesSpaces::class)->delete($this->c['owner'], $this->space);

    expect(nrnHolders())->toBe(['owner', 'admin']);
    Event::assertDispatchedTimes(NotificationsChanged::class, 1);
});

test('the lines that go are locked in the order of their ids (#1480)', function () {
    $case = nrnCase();
    nrnLines($case, 'owner', 'admin', 'moderator');
    $case->forceFill(['status' => 'gone', 'content_title' => null, 'content_copy' => null, 'closed_at' => now()])->save();
    $deletes = [];
    DB::listen(static function ($query) use (&$deletes): void {
        if (str_starts_with($query->sql, 'delete from "notifications"')) {
            $deletes[] = $query->sql;
        }
    });

    expect(app(PrunesNotifications::class)->forModerationCases([$case->id]))->toBe(3)
        ->and(nrnHolders($case))->toBe([])
        ->and($deletes)->toHaveCount(1)
        ->and($deletes[0])->toContain('order by "id" asc for update');
});

test('a withdrawn report of a case that the operator holds takes the lines too (#1480)', function () {
    $case = nrnCase(state: ['held_at' => now()]);
    nrnLines($case, 'owner', 'moderator');

    app(WithdrawsReports::class)->withdraw($this->reporter, $this->community, Report::query()->sole());

    expect(nrnHolders())->toBe([])->and(ModerationCase::query()->whereKey($case->id)->exists())->toBeTrue();
});

test('the check of many lines runs a fixed number of queries (#1480)', function () {
    $queries = static function (int $cases): int {
        for ($i = 0; $i < $cases; $i++) {
            nrnLines(nrnCase(), 'owner', 'admin', 'moderator');
        }
        $ids = ModerationCase::query()->pluck('id')->map(fn ($id): int => (int) $id)->all();
        DB::enableQueryLog();
        app(PrunesNotifications::class)->forModerationCases(array_values($ids));
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();

        return $count;
    };

    expect($queries(1))->toBe($queries(9));
});

// The database

test('the database keeps one line per decision, and one line about new reports that is not read (#1480)', function () {
    $case = nrnCase();
    $line = fn () => Notification::factory()->forCase($case, $this->c['owner'], KnowiiNotificationKind::ReportNew)->create(['dedupe_key' => 'report_new:'.$case->id]);
    $first = $line();
    expect(fn () => DB::transaction($line))->toThrow(QueryException::class, 'notifications_open_dedupe_unique');

    $first->forceFill(['seen_at' => now(), 'read_at' => now()])->save();
    $line();
    expect(Notification::query()->where('kind', 'report_new')->count())->toBe(2);

    Notification::factory()->forCase($case, $this->reporter)->read()->create();
    expect(fn () => DB::transaction(fn () => Notification::factory()->forCase($case, $this->reporter)->create()))->toThrow(QueryException::class, 'notifications_moderation_case_unique');
});
