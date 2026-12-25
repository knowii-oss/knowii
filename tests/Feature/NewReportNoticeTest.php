<?php

use App\Contracts\AccessGroups\RemovesAccessGroupMembers;
use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Contracts\Communities\UpdatesModeratorPermissions;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\Events\UpdatesEvents;
use App\Contracts\Notifications\ListsNotifications;
use App\Contracts\Notifications\PrunesNotifications;
use App\Contracts\Reports\ClosesModerationCases;
use App\Contracts\Reports\DecidesModerationCases;
use App\Contracts\Reports\WithdrawsReports;
use App\Contracts\Spaces\UpdatesSpaces;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\CommunityMembers\CommunityMembersChanged;
use App\Events\Notifications\NotificationsChanged;
use App\Jobs\PruneUnviewableNotifications;
use App\Models\AccessGroup;
use App\Models\Event as EventModel;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\Post;
use App\Models\Report;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\ModerationCases;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/*
 * The line about a new report for the people who decide on it (#1480, ADR 0081): who gets it, its words, who keeps it and
 * when it goes. The emails are in NewReportMailTest.
 *
 * The queue is "sync" in the tests: the jobs run when the caller commits.
 */

beforeEach(function () {
    config()->set('mail.rate_limit_per_second', 0);
    Mail::fake();
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['name' => 'Notes']);
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $this->space = Space::factory()->inGroup($this->group)->create(['name' => 'Open discussion']);
    $this->author = $this->c['member'];
    $this->author->update(['name' => 'Aurelia Authorname', 'username' => 'aurelia-u']);
    $this->reporter = User::factory()->withUserProfile()->create(['name' => 'Rupert Reportername', 'username' => 'rupert-u']);
    $this->community->users()->attach($this->reporter, ['role' => KnowiiCommunityMemberRole::Member]);
});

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
