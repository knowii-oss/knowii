<?php

use App\ApiRoutes;
use App\Constants;
use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Contracts\CommunityMembers\JoinsCommunities;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\InviteLinks\JoinsCommunitiesThroughInviteLinks;
use App\Contracts\Notifications\PrunesNotifications;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationKind;
use App\Events\Notifications\NotificationsChanged;
use App\Exceptions\PlanRefusalException;
use App\Jobs\TellAboutMembers;
use App\Mail\MemberPlaces;
use App\Models\Community;
use App\Models\InviteLink;
use App\Models\MailDelivery;
use App\Models\MemberAlert;
use App\Models\Notification;
use App\Models\NotificationEmailChoice;
use App\Models\NotificationEmailCommunityStop;
use App\Models\NotificationEmailSetting;
use App\Models\User;
use App\Support\CommunityPlan;
use App\Support\CommunityUse;
use App\Support\MemberAlertMessages;
use App\Support\NotificationMailGate;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Mime\Email;

/*
 * The managers of a community hear that it is nearly full, and that it is full, one time for each number of its plan (#1910, ADR 0090): a
 * line and an email. Birch has 10 places here, and the community starts with four people: its owner, an admin, a moderator and a member.
 */

beforeEach(function () {
    $this->travelTo('2027-02-01T10:00:00Z');
    config()->set(['queue.default' => 'sync', 'mail.default' => 'array', 'mail.queue' => 'mail', 'mail.rate_limit_per_second' => 0, 'mail.from.address' => 'hello@knowii.test', 'app.timezone' => 'UTC']);
    Mail::purge('array');
    plansConfigured();
    $this->c = communityWithMembers(KnowiiCommunityVisibility::Public);
    $this->community = $this->c['community'];
    $this->community->forceFill(['name' => 'Writers Club', 'join_policy' => KnowiiCommunityJoinPolicy::Open])->save();
    $this->owner = $this->c['owner'];
    memberPlaces(10);
});

/**
 * The community has this number of places
 */
function memberPlaces(?int $most, string $plan = 'birch'): void
{
    config()->set('plans.plans.'.['acorn' => 0, 'birch' => 1, 'oak' => 2, 'forest' => 3][$plan].'.limits.members', $most);
    DB::table('communities')->where('id', test()->community->id)->update(['plan_key' => $plan]);
}

/**
 * More people come by themselves, until the community has so many
 *
 * @return list<User>
 */
function membersUntil(int $count): array
{
    $new = User::factory()->withUserProfile()->count(max(0, $count - CommunityUse::members(test()->community)))->create()->all();
    foreach ($new as $user) {
        app(JoinsCommunities::class)->join($user, test()->community->fresh());
    }

    return array_values($new);
}

function someoneTries(): string
{
    try {
        app(JoinsCommunities::class)->join(User::factory()->withUserProfile()->create(), test()->community->fresh());
    } catch (PlanRefusalException $refusal) {
        return $refusal->getMessage();
    }

    return 'in';
}

/**
 * The words of the lines about the members in the list of the person, the newest one first
 *
 * @return list<string>
 */
function memberLines(User $user): array
{
    $list = test()->actingAs($user)->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->assertOk()->json('data');

    return array_values(array_map(static fn (array $line): string => $line['message'], array_filter($list, static fn (array $line): bool => $line['kind'] === 'member_places')));
}

/**
 * The emails that went
 *
 * @return list<string> "<address>: <subject>"
 */
function memberMails(): array
{
    $transport = Mail::mailer('array')->getSymfonyTransport();
    $emails = $transport instanceof ArrayTransport ? $transport->messages()->map(static fn ($message) => $message->getOriginalMessage())->whereInstanceOf(Email::class) : collect();

    return array_values($emails->map(static fn (Email $email): string => $email->getTo()[0]->getAddress().': '.$email->getSubject())->filter(static fn (string $line): bool => str_contains($line, 'Writers Club'))->all());
}

/**
 * Everything that waits in the queues, at this moment
 */
function memberWork(?string $moment = null): void
{
    $moment === null || test()->travelTo($moment);
    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--memory' => 0, '--queue' => 'notifications,mail,default', '--sleep' => 0, '--tries' => 3]);
}

const NEARLY_FULL_LINE = 'Writers Club has 8 of 10 members. Nothing changes until the last place is taken.';
const FULL_LINE = 'Writers Club is full: all 10 places are in use. Nobody new can join, and everybody who is in stays.';

// ---------------------------------------------------------------------------------------------------------------------
// When, and to whom
// ---------------------------------------------------------------------------------------------------------------------

test('the owner and the admins are told at 80 % and at the last place, and nobody else', function () {
    membersUntil(7);
    expect(MemberAlert::query()->count())->toBe(0)->and(memberMails())->toBe([]);

    membersUntil(8);
    foreach (['owner', 'admin'] as $who) {
        expect(memberLines($this->c[$who]))->toBe([NEARLY_FULL_LINE]);
    }
    expect(memberMails())->toEqualCanonicalizing([$this->owner->email.': Writers Club has 8 of 10 members', $this->c['admin']->email.': Writers Club has 8 of 10 members']);

    membersUntil(9);
    expect(memberMails())->toHaveCount(2);

    $last = membersUntil(10)[0];
    foreach (['owner', 'admin'] as $who) {
        expect(memberLines($this->c[$who]))->toBe([FULL_LINE]);
    }
    foreach ([$this->c['moderator'], $this->c['member'], $this->c['outsider'], $last] as $person) {
        expect(memberLines($person))->toBe([])->and(Notification::query()->where('user_id', $person->id)->whereNotNull('member_alert_id')->count())->toBe(0);
    }
    expect(array_slice(memberMails(), 2))->toEqualCanonicalizing([$this->owner->email.': Writers Club is full: all 10 places are in use', $this->c['admin']->email.': Writers Club is full: all 10 places are in use']);
});

test('no message comes a second time while people leave and others come', function () {
    $people = membersUntil(10);
    $mails = memberMails();
    expect($mails)->toHaveCount(4);
    $rows = MemberAlert::query()->orderBy('percent')->pluck('cuid')->all();

    foreach ([5, 2, 1] as $count) {
        foreach (array_splice($people, 0, $count) as $person) {
            app(LeavesCommunities::class)->leave($person, $this->community->fresh());
        }
        $people = [...$people, ...membersUntil(10)];
        expect(someoneTries())->toContain('is full');
    }

    expect(memberMails())->toBe($mails)
        ->and(MemberAlert::query()->orderBy('percent')->pluck('cuid')->all())->toBe($rows)
        ->and(memberLines($this->owner))->toBe([FULL_LINE]);
});

test('a message that everybody got starts no work any more while people leave and others come', function (Closure $before) {
    $people = membersUntil(10);
    $before->call($this);
    Queue::fake([TellAboutMembers::class]);

    app(LeavesCommunities::class)->leave($people[0], $this->community->fresh());
    membersUntil(10);
    someoneTries();

    Queue::assertNothingPushed();
})->with([
    'the emails went' => [fn () => null],
    'an email had nothing to say, and the person saw the line' => [function (): void {
        MailDelivery::query()->update(['status' => KnowiiMailDeliveryStatus::Skipped]);
        Notification::query()->whereNotNull('member_alert_id')->update(['seen_at' => now()]);
    }],
    'an email of another community had nothing to say' => [function (): void {
        $first = $this->community;
        $this->community = Community::factory()->create(['owner_id' => $this->owner->id, 'visibility' => KnowiiCommunityVisibility::Public, 'join_policy' => KnowiiCommunityJoinPolicy::Open]);
        memberPlaces(5, 'oak');
        membersUntil(4);
        MailDelivery::query()->latest('id')->first()?->update(['status' => KnowiiMailDeliveryStatus::Skipped]);
        $this->community = $first;
    }],
]);

test('another number of the plan is a new start: the old lines go, and each message can come one time more', function () {
    membersUntil(10);
    expect(memberMails())->toHaveCount(4);

    memberPlaces(20, 'oak');
    // Nobody reads the old number any more, also before the next person comes
    expect(memberLines($this->owner))->toBe([])->and(memberLines($this->c['admin']))->toBe([]);

    membersUntil(16);
    expect(memberLines($this->owner))->toBe(['Writers Club has 16 of 20 members. Nothing changes until the last place is taken.'])
        ->and(MemberAlert::query()->get(['percent', 'most'])->map->only(['percent', 'most'])->all())->toBe([['percent' => 80, 'most' => 20]])
        ->and(Notification::query()->whereNotNull('member_alert_id')->count())->toBe(2)
        ->and(memberMails())->toHaveCount(6);

    // The number of before is a new start too
    memberPlaces(10);
    expect(someoneTries())->toContain('is full')
        ->and(memberLines($this->owner))->toBe(['Writers Club is full: it has 16 members, and the most is 10 now. Nobody new can join, and everybody who is in stays.'])
        ->and(memberMails())->toHaveCount(8)
        // A smaller number takes the messages about the larger one away, as a larger one does
        ->and(MemberAlert::query()->orderBy('percent')->pluck('most', 'percent')->all())->toBe([80 => 10, 100 => 10]);
});

test('the lines of the number of before go from the open pages too, and are no news', function () {
    membersUntil(10);
    memberPlaces(20, 'oak');
    Event::fake([NotificationsChanged::class]);
    membersUntil(11);

    expect(MemberAlert::query()->count())->toBe(0)->and(Notification::query()->whereNotNull('member_alert_id')->count())->toBe(0);
    foreach ([$this->owner, $this->c['admin']] as $manager) {
        Event::assertDispatched(NotificationsChanged::class, static fn (NotificationsChanged $event): bool => $event->userCuid === $manager->cuid && $event->notificationCuid === null);
    }
    Event::assertDispatchedTimes(NotificationsChanged::class, 2);
});

test('each community has its own messages, also with one owner', function () {
    membersUntil(10);
    $first = MemberAlert::query()->orderBy('percent')->pluck('cuid')->all();
    $second = Community::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Second Writers Club', 'visibility' => KnowiiCommunityVisibility::Public, 'join_policy' => KnowiiCommunityJoinPolicy::Open]);
    $this->community = $second;
    memberPlaces(5, 'oak');
    membersUntil(4);

    expect(memberLines($this->owner))->toEqualCanonicalizing([FULL_LINE, 'Second Writers Club has 4 of 5 members. Nothing changes until the last place is taken.'])
        // The admin of the first one does not manage the second one
        ->and(memberLines($this->c['admin']))->toBe([FULL_LINE])
        ->and(array_slice(memberMails(), 4))->toBe([$this->owner->email.': Second Writers Club has 4 of 5 members']);

    // Another number of the second one leaves the messages of the first one
    memberPlaces(6, 'oak');
    membersUntil(5);
    expect(memberLines($this->owner))->toEqualCanonicalizing([FULL_LINE, 'Second Writers Club has 5 of 6 members. Nothing changes until the last place is taken.'])
        ->and(MemberAlert::query()->where('community_id', '<>', $second->id)->orderBy('percent')->pluck('cuid')->all())->toBe($first);

    // The second one is full: the "nearly full" of the first one stays, also when nobody read it
    $this->community = $this->c['community'];
    memberPlaces(12);
    membersUntil(11);
    $this->community = $second;
    membersUntil(6);
    expect(memberLines($this->owner))->toEqualCanonicalizing([
        'Writers Club has 11 of 12 members. Nothing changes until the last place is taken.',
        'Second Writers Club is full: all 6 places are in use. Nobody new can join, and everybody who is in stays.',
    ]);
});

test('a person who finds no place is a message to the managers one time, and reads the same answer', function (string $way) {
    $answers = [];
    memberPlaces(4);
    foreach (User::factory()->withUserProfile()->count(3)->create() as $user) {
        try {
            match ($way) {
                'by themselves' => app(JoinsCommunities::class)->join($user, $this->community->fresh()),
                'an invitation' => app(AcceptsCommunityInvitations::class)->accept($user, $this->community->communityInvitations()->create(['email' => $user->email, 'role' => KnowiiCommunityMemberRole::Member])),
                'a link' => app(JoinsCommunitiesThroughInviteLinks::class)->join($user, InviteLink::factory()->create(['community_id' => $this->community->id])->token),
            };
        } catch (PlanRefusalException $refusal) {
            $answers[] = $refusal->getMessage();
        }
    }

    expect($answers)->toHaveCount(3)
        ->and(preg_grep('/is full at the moment\./', $answers))->toHaveCount(3)
        ->and($this->community->users()->count())->toBe(3)
        // "Nearly full" has its row too, so it never comes after this one
        ->and(MemberAlert::query()->orderBy('percent')->pluck('percent')->all())->toBe([80, 100])
        ->and(memberLines($this->owner))->toBe(['Writers Club is full: all 4 places are in use. Nobody new can join, and everybody who is in stays.'])
        ->and(Notification::query()->whereNotNull('member_alert_id')->count())->toBe(2)
        ->and(memberMails())->toHaveCount(2);
    // A refused invitation and a refused link are not used up
    expect($this->community->communityInvitations()->count())->toBe($way === 'an invitation' ? 3 : 0)
        ->and((int) InviteLink::query()->sum('uses_count'))->toBe(0);
})->with(['by themselves', 'an invitation', 'a link']);

test('each way in is counted: an invitation and a link tell the managers too', function (string $way) {
    membersUntil(7);
    $user = User::factory()->withUserProfile()->create();
    $way === 'a link'
        ? app(JoinsCommunitiesThroughInviteLinks::class)->join($user, InviteLink::factory()->create(['community_id' => $this->community->id])->token)
        : app(AcceptsCommunityInvitations::class)->accept($user, $this->community->communityInvitations()->create(['email' => $user->email, 'role' => KnowiiCommunityMemberRole::Member]));

    expect(memberLines($this->owner))->toBe([NEARLY_FULL_LINE]);
})->with(['an invitation', 'a link']);

test('"nearly full" leaves one place at least, and a community of one has no message', function (int $most, array $percents) {
    memberPlaces($most);
    for ($count = 5; $count <= $most; $count++) {
        membersUntil($count);
    }
    someoneTries();

    expect(MemberAlert::query()->orderBy('percent')->pluck('used', 'percent')->all())->toBe($percents);
})->with([
    '1 place: the owner alone fills it' => [1, []],
    '2 places' => [2, [80 => 4, 100 => 4]],
    // 80 % of 4 places is the last one
    '4 places' => [4, [80 => 4, 100 => 4]],
    '5 places' => [5, [80 => 5, 100 => 5]],
    '6 places' => [6, [80 => 5, 100 => 6]],
    '9 places' => [9, [80 => 8, 100 => 9]],
]);

test('a number that comes back is a new start, also when the larger one had no message', function (Closure $between) {
    membersUntil(10);
    $first = MemberAlert::query()->where('percent', 100)->sole()->cuid;
    memberPlaces(20, 'oak');
    $between->call($this);
    memberPlaces(10);

    expect(someoneTries())->toContain('is full')
        ->and(MemberAlert::query()->where('percent', 100)->sole()->cuid)->not->toBe($first)
        ->and(memberLines($this->owner))->toBe(['Writers Club is full: it has 15 members, and the most is 10 now. Nobody new can join, and everybody who is in stays.'])
        ->and(memberMails())->toHaveCount(6);
})->with([
    '15 of 20 members' => fn () => membersUntil(15),
    'a plan without a number' => function (): void {
        memberPlaces(null, 'forest');
        membersUntil(15);
    },
]);

test('a manager who comes after the message gets none, also when the email of another one goes later', function () {
    config()->set('queue.default', 'database');
    NotificationEmailSetting::factory()->quiet('09:00', '11:30')->create(['user_id' => $this->owner->id]);
    $people = membersUntil(8);
    memberWork();
    $this->community->users()->updateExistingPivot($this->c['member']->id, ['role' => KnowiiCommunityMemberRole::Admin]);

    // The email of the owner has nothing to say at its moment, and goes when the last person is back
    app(LeavesCommunities::class)->leave($people[0], $this->community->fresh());
    memberWork('2027-02-01T11:30:00Z');
    membersUntil(8);
    memberWork();

    expect(Notification::query()->whereNotNull('member_alert_id')->pluck('user_id')->all())->toEqualCanonicalizing([$this->owner->id, $this->c['admin']->id])
        ->and(memberMails())->toEqualCanonicalizing([$this->c['admin']->email.': Writers Club has 8 of 10 members', $this->owner->email.': Writers Club has 8 of 10 members']);
    // They read the message about the next step, as the others
    membersUntil(10);
    memberWork();
    expect(memberLines($this->c['member']))->toBe([FULL_LINE]);
});

test('a community without a number has no message, and an exempt one neither', function (Closure $free) {
    $free->call($this);
    membersUntil(12);

    expect(MemberAlert::query()->count())->toBe(0)->and(memberMails())->toBe([])->and(memberLines($this->owner))->toBe([]);
})->with([
    'no number on the plan' => [fn () => memberPlaces(null, 'forest')],
    'an exempt community' => [function () {
        plansConfigured([['community' => $this->community->cuid, 'reason' => 'Our own community', 'until' => '2027-12-31']]);
        config()->set('plans.plans.1.limits.members', 10);
        CommunityPlan::settle($this->community->fresh());
    }],
]);

test('the database holds one row for each message of a community', function () {
    membersUntil(10);

    // PlanPlacesTest has the people who come at the same moment
    expect(MemberAlert::query()->orderBy('percent')->pluck('used', 'percent')->all())->toBe([80 => 8, 100 => 10])
        // Each attempt has a transaction of its own: the one of the test goes on
        ->and(fn () => DB::transaction(fn () => MemberAlert::query()->create(['community_id' => $this->community->id, 'percent' => 100, 'used' => 10, 'most' => 10])))->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => DB::transaction(fn () => MemberAlert::query()->create(['community_id' => $this->community->id, 'percent' => 90, 'used' => 9, 'most' => 10])))->toThrow(QueryException::class, 'member_alerts_percent_check');
    $line = Notification::query()->where('user_id', $this->owner->id)->whereNotNull('member_alert_id')->firstOrFail();
    expect(fn () => DB::transaction(fn () => $line->replicate(['cuid'])->forceFill(['dedupe_key' => 'another'])->save()))->toThrow(UniqueConstraintViolationException::class, 'notifications_member_alert_unique');
});

test('a join that fails after the message leaves no message', function () {
    membersUntil(7);
    config()->set('queue.default', 'database');
    try {
        DB::transaction(function (): void {
            membersUntil(8);
            throw new RuntimeException('The end of the test');
        });
    } catch (RuntimeException) {
    }

    expect(MemberAlert::query()->count())->toBe(0)
        ->and(DB::table('jobs')->where('payload', 'like', '%TellAboutMembers%')->count())->toBe(0);
});

// ---------------------------------------------------------------------------------------------------------------------
// The line
// ---------------------------------------------------------------------------------------------------------------------

test('a line names its community and the page that it opens, and nobody', function () {
    membersUntil(8);

    $line = $this->actingAs($this->owner)->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->json('data.0');
    expect($line)->toMatchArray(['kind' => 'member_places', 'level' => 1, 'reason' => 'manages_community', 'message' => NEARLY_FULL_LINE, 'actor' => null, 'actors' => [], 'space' => null, 'title' => null, 'excerpt' => ''])
        ->and($line['community']['cuid'])->toBe($this->community->cuid)
        ->and($line['target']['member_alert_cuid'])->toBe(MemberAlert::query()->sole()->cuid)
        // The numbers of the rows are for the server alone
        ->and(array_keys(MemberAlert::query()->sole()->toArray()))->not->toContain('id')->not->toContain('community_id')
        ->and(array_keys(Notification::query()->whereNotNull('member_alert_id')->firstOrFail()->toArray()))->not->toContain('member_alert_id')
        // Its email goes at once: no email about the lines that wait takes it a second time
        ->and(KnowiiNotificationKind::MemberPlaces->emailGroup())->toBeNull();
});

test('the numbers have the form of the page "Plan"', function (int $percent, int $used, string $words) {
    expect(MemberAlertMessages::title(new MemberAlert(['percent' => $percent, 'used' => $used, 'most' => 1500]), 'Writers Club'))->toBe($words);
})->with([
    'nearly full' => [80, 1200, 'Writers Club has 1,200 of 1,500 members'],
    'full' => [100, 1500, 'Writers Club is full: all 1,500 places are in use'],
    'over its number' => [100, 2500, 'Writers Club is full: it has 2,500 members, and the most is 1,500 now'],
]);

test('the "Catch up" card says the same words', function () {
    membersUntil(8);
    $lines = $this->actingAs($this->owner)
        ->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_CATCH_UP, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]).'?since='.now()->subDays(2)->toDateString())->assertOk()->json('data.lines');

    expect(collect($lines)->firstWhere('message', NEARLY_FULL_LINE))->toMatchArray(['kind' => 'needs_you', 'title' => null, 'author' => null]);
});

test('"full" takes the place of a "nearly full" that the person did not read', function () {
    membersUntil(8);
    $lineOf = static fn (User $user): Notification => Notification::query()->where('user_id', $user->id)->whereNotNull('member_alert_id')->orderBy('id')->firstOrFail();
    $lineOf($this->c['admin'])->forceFill(['read_at' => now()])->save();
    $first = $lineOf($this->owner);
    membersUntil(9);
    Event::fake([NotificationsChanged::class]);
    membersUntil(10);

    $line = Notification::query()->where('user_id', $this->owner->id)->whereNotNull('member_alert_id')->sole();
    $alerts = MemberAlert::query()->orderBy('percent')->pluck('id')->all();
    expect($line->id)->not->toBe($first->id)
        ->and($line->member_alert_id)->toBe($alerts[1])
        ->and(Notification::query()->where('user_id', $this->c['admin']->id)->whereNotNull('member_alert_id')->orderBy('id')->pluck('member_alert_id')->all())->toBe($alerts);
    Event::assertDispatched(NotificationsChanged::class, static fn (NotificationsChanged $event): bool => $event->notificationCuid === $line->cuid);
});

test('a "nearly full" whose job runs after "full" tells nobody, and a second run of a job tells nobody twice', function () {
    Queue::fake([TellAboutMembers::class]);
    membersUntil(10);
    $jobs = Queue::pushed(TellAboutMembers::class);
    expect($jobs)->toHaveCount(2);
    Queue::assertPushedOn('notifications', TellAboutMembers::class, static fn (TellAboutMembers $job): bool => $job->afterCommit === true);

    [$nearly, $full] = $jobs->all();
    foreach ([$full, $nearly, $full] as $job) {
        $job->handle();
    }
    expect(memberLines($this->owner))->toBe([FULL_LINE])->and(memberMails())->toHaveCount(2);

    MemberAlert::query()->delete();
    $full->handle();
    expect(memberLines($this->owner))->toBe([])->and(memberMails())->toHaveCount(2);
});

test('a plan that changes before the job runs: the message about the number of before writes no line', function () {
    Queue::fake([TellAboutMembers::class]);
    membersUntil(8);
    memberPlaces(20, 'oak');
    Queue::pushed(TellAboutMembers::class)->sole()->handle();

    expect(Notification::query()->whereNotNull('member_alert_id')->count())->toBe(0)->and(memberMails())->toBe([]);
});

test('a line stands while the person manages the community', function (Closure $change) {
    membersUntil(8);
    $change->call($this);

    expect(memberLines($this->c['admin']))->toBe([])->and(memberLines($this->owner))->toBe([NEARLY_FULL_LINE]);
})->with([
    'a moderator now' => [fn () => $this->community->users()->updateExistingPivot($this->c['admin']->id, ['role' => KnowiiCommunityMemberRole::Moderator])],
    'left' => [fn () => app(LeavesCommunities::class)->leave($this->c['admin'], $this->community->fresh())],
]);

test('a change of who has access takes the row of a person who does not manage the community any more', function () {
    membersUntil(8);
    $this->community->users()->updateExistingPivot($this->c['admin']->id, ['role' => KnowiiCommunityMemberRole::Moderator]);

    // In the table: the list of the person looks at it by itself
    expect(app(PrunesNotifications::class)->forAccess($this->community->fresh()))->toBe(1)
        ->and(Notification::query()->whereNotNull('member_alert_id')->pluck('user_id')->all())->toBe([$this->owner->id]);
});

test('a token reads the lines with the ability of the communities only', function (array $abilities, int $count) {
    membersUntil(8);
    Sanctum::actingAs($this->owner, $abilities);

    expect($this->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->assertOk()->json('data'))->toHaveCount($count);
})->with(['without it' => [['notifications:read'], 0], 'with it' => [['notifications:read', 'communities:read'], 1]]);

// ---------------------------------------------------------------------------------------------------------------------
// The email and its switch
// ---------------------------------------------------------------------------------------------------------------------

test('the email says what happens, with one button, and its own stop link', function () {
    membersUntil(8);
    $transport = Mail::mailer('array')->getSymfonyTransport();
    assert($transport instanceof ArrayTransport);
    $email = $transport->messages()->map(static fn ($message) => $message->getOriginalMessage())->first(fn ($email): bool => $email instanceof Email && $email->getTo()[0]->getAddress() === $this->owner->email);
    assert($email instanceof Email);

    foreach ([(string) $email->getTextBody(), html_entity_decode(strip_tags((string) $email->getHtmlBody()))] as $body) {
        expect($body)->toContain('Writers Club has 8 of 10 members.')
            ->toContain('Nothing changes until the last place is taken.')
            ->toContain('See the plans')
            ->toContain('You got this email because you are the owner or an admin of Writers Club. You get it one time for this number of places.')
            ->toContain('Stop emails like this');
    }
    expect((string) $email->getHtmlBody())->toContain('href="'.route('communities.plan', ['communitySlug' => $this->community->slug]).'"')
        ->and((string) $email->getTextBody())->toContain('See the plans: '.route('communities.plan', ['communitySlug' => $this->community->slug]))
        ->and($email->getHeaders()->has('List-Unsubscribe'))->toBeTrue()
        ->and($email->getFrom()[0]->getName())->toBe('Writers Club')
        ->and(MailDelivery::query()->where('user_id', $this->owner->id)->sole()->only(['kind', 'status']))->toBe(['kind' => KnowiiMailKind::MemberPlaces, 'status' => KnowiiMailDeliveryStatus::Sent])
        ->and(MailDelivery::query()->where('user_id', $this->owner->id)->sole()->items()->pluck('notification_id')->all())->toBe(Notification::query()->where('user_id', $this->owner->id)->pluck('id')->all());
});

test('the email follows the choices of the person, and the line comes in every case', function (Closure $choose, ?string $goesAt) {
    config()->set('queue.default', 'database');
    $choose->call($this);
    membersUntil(8);
    memberWork();
    $mine = fn (): array => array_values(array_filter(memberMails(), fn (string $mail): bool => str_starts_with($mail, $this->owner->email.':')));

    expect(Notification::query()->where('user_id', $this->owner->id)->whereNotNull('member_alert_id')->count())->toBe(1)->and($mine())->toBe([]);
    if ($goesAt === null) {
        // Not one that waits and is refused at the end: an email that nobody can get has no row in the log of the emails
        expect(MailDelivery::query()->where('user_id', $this->owner->id)->count())->toBe(0);
        memberWork('2027-02-20T10:00:00Z');
        expect($mine())->toBe([]);

        return;
    }
    memberWork(CarbonImmutable::parse($goesAt)->subSecond()->toIso8601ZuluString());
    expect($mine())->toBe([]);
    memberWork($goesAt);
    expect($mine())->toHaveCount(1);
})->with([
    'the group is off' => [fn () => NotificationEmailChoice::query()->create(['user_id' => $this->owner->id, 'group' => KnowiiNotificationEmailGroup::MemberPlaces, 'state' => NotificationEmailChoice::STATE_OFF]), null],
    'the community is stopped' => [fn () => NotificationEmailCommunityStop::query()->create(['user_id' => $this->owner->id, 'community_id' => $this->community->id]), null],
    'the address is not checked' => [fn () => $this->owner->forceFill(['email_verified_at' => null])->save(), null],
    'the quiet hours' => [fn () => NotificationEmailSetting::factory()->quiet('09:00', '11:30')->create(['user_id' => $this->owner->id]), '2027-02-01T11:30:00Z'],
    'a pause' => [fn () => NotificationEmailSetting::factory()->pausedUntil(now()->addDays(2))->create(['user_id' => $this->owner->id]), '2027-02-03T10:00:00Z'],
    // One place of the week waits for the weekly summary. The first email of the six is six days old
    'a full week' => [fn () => array_map(fn (int $days) => MailDelivery::query()->create(['kind' => KnowiiMailKind::RepliesAndMentions, 'user_id' => $this->owner->id, 'channel' => 'email', 'status' => KnowiiMailDeliveryStatus::Sent, 'claimed_at' => now()->subDays($days), 'sent_at' => now()->subDays($days)]), range(1, Constants::NOTIFICATION_MAILS_PER_WEEK - 1)), '2027-02-02T10:00:00Z'],
]);

test('on a queue that does not wait, an email that is refused for its moment does not go, and does not call itself again', function () {
    NotificationEmailSetting::factory()->quiet('09:00', '11:30')->create(['user_id' => $this->owner->id]);
    membersUntil(8);

    expect(MailDelivery::query()->where('user_id', $this->owner->id)->pluck('status')->all())->toBe([KnowiiMailDeliveryStatus::Skipped])
        ->and(memberMails())->toBe([$this->c['admin']->email.': Writers Club has 8 of 10 members']);
});

test('a pause that starts while the email waits moves it, and "nearly full" is not said when it is not true any more', function (Closure $change, array $subjects, bool $isMoved = false) {
    config()->set('queue.default', 'database');
    NotificationEmailSetting::factory()->quiet('09:00', '11:30')->create(['user_id' => $this->owner->id]);
    $people = membersUntil(8);
    memberWork();

    $mine = fn (): array => array_values(array_filter(memberMails(), fn (string $mail): bool => str_starts_with($mail, $this->owner->email.':')));
    $expected = array_map(fn (string $subject): string => $this->owner->email.': '.$subject, $subjects);

    $change->call($this, $people);
    memberWork('2027-02-01T11:30:00Z');
    expect($mine())->toBe($isMoved ? [] : $expected);
    memberWork('2027-02-03T12:00:00Z');
    expect($mine())->toBe($expected);
})->with([
    'nothing' => [fn () => null, ['Writers Club has 8 of 10 members']],
    'a pause' => [fn () => NotificationEmailSetting::query()->where('user_id', $this->owner->id)->update(['paused_until' => '2027-02-03T10:00:00Z']), ['Writers Club has 8 of 10 members'], true],
    'the group is off now' => [fn () => NotificationEmailChoice::query()->create(['user_id' => $this->owner->id, 'group' => KnowiiNotificationEmailGroup::MemberPlaces, 'state' => NotificationEmailChoice::STATE_OFF]), []],
    'the line was seen' => [fn () => Notification::query()->whereNotNull('member_alert_id')->update(['seen_at' => now()]), []],
    'the line was read' => [fn () => Notification::query()->whereNotNull('member_alert_id')->update(['read_at' => now()]), []],
    'people left' => [fn (array $people) => app(LeavesCommunities::class)->leave($people[0], $this->community->fresh()), []],
    'full now: one email, about that' => [fn () => membersUntil(10), ['Writers Club is full: all 10 places are in use']],
    'another number' => [fn () => memberPlaces(20, 'oak'), []],
    'the owner gave the community away and is a member' => [function (): void {
        DB::table('communities')->where('id', $this->community->id)->update(['owner_id' => $this->c['admin']->id]);
        $this->community->users()->detach($this->c['admin']->id);
        $this->community->users()->attach($this->owner->id, ['role' => KnowiiCommunityMemberRole::Member]);
    }, []],
]);

test('the settings have the switch for a person who manages a community, and for nobody else', function () {
    $url = ApiRoutes::path(ApiRoutes::NOTIFICATIONS_EMAIL_SETTINGS);
    $status = ApiRoutes::path(ApiRoutes::NOTIFICATIONS_EMAIL_STATUS);
    foreach (['owner', 'admin'] as $who) {
        $this->actingAs($this->c[$who]);
        expect($this->getJson($url)->assertOk()->json('data.groups.member_places'))->toBeTrue()
            ->and($this->patchJson($url, ['groups' => ['member_places' => false]])->assertOk()->json('data.groups.member_places'))->toBeFalse()
            ->and(collect($this->getJson($status)->assertOk()->json('data.email_choices'))->firstWhere('group', 'member_places'))->toBe(['group' => 'member_places', 'state' => 'off']);
    }
    $private = Community::factory()->create(['owner_id' => $this->c['member']->id, 'visibility' => KnowiiCommunityVisibility::Personal]);
    expect($private->visibility)->toBe(KnowiiCommunityVisibility::Personal);
    foreach (['moderator', 'member', 'outsider'] as $who) {
        $this->actingAs($this->c[$who]);
        expect(array_keys($this->getJson($url)->assertOk()->json('data.groups')))->toBe(['replies_and_mentions', 'direct_messages'])
            ->and(array_column($this->getJson($status)->assertOk()->json('data.email_choices'), 'group'))->not->toContain('member_places');
        $this->patchJson($url, ['groups' => ['member_places' => false]])->assertStatus(400);
    }

    membersUntil(8);
    // The switch is about the email: the line comes
    expect(memberMails())->toBe([])->and(memberLines($this->owner))->toBe([NEARLY_FULL_LINE]);
});

test('an email that can be in the mailbox already has no second one, whatever its next try says', function (string $status) {
    config()->set('queue.default', 'database');
    membersUntil(8);
    memberWork();
    $mine = MailDelivery::query()->where('user_id', $this->owner->id);
    expect(memberMails())->toHaveCount(2);

    // The provider gave no answer, or the worker stopped: the same email comes back in the quiet hours, one time or two times
    $mine->clone()->update(['status' => $status]);
    NotificationEmailSetting::factory()->quiet('09:00', '11:30')->create(['user_id' => $this->owner->id]);
    foreach ([1, 2] as $_) {
        $mail = new MemberPlaces($this->owner, MemberAlert::query()->sole());
        $mail->deliveryCuid = $mine->clone()->sole()->cuid;
        $mail->skip(NotificationMailGate::QUIET_HOURS);
    }
    memberWork('2027-02-01T12:00:00Z');

    expect($mine->clone()->count())->toBe(1)->and(memberMails())->toHaveCount(2);
})->with(['sending', 'unsure', 'sent']);

test('an email that waits is moved one time, also when its job runs two times', function () {
    config()->set('queue.default', 'database');
    NotificationEmailSetting::factory()->quiet('09:00', '11:30')->create(['user_id' => $this->owner->id]);
    membersUntil(8);
    memberWork();
    $mine = MailDelivery::query()->where('user_id', $this->owner->id);
    $mail = new MemberPlaces($this->owner, MemberAlert::query()->sole());
    $mail->deliveryCuid = $mine->clone()->sole()->cuid;
    foreach ([1, 2] as $_) {
        $mail->skip(NotificationMailGate::QUIET_HOURS);
    }

    expect($mine->clone()->orderBy('id')->pluck('status')->all())->toBe([KnowiiMailDeliveryStatus::Skipped, KnowiiMailDeliveryStatus::Queued]);
    memberWork('2027-02-01T11:30:00Z');
    expect(array_values(array_filter(memberMails(), fn (string $line): bool => str_starts_with($line, $this->owner->email.':'))))->toHaveCount(1);
});

test('a message whose email had nothing to say at its moment goes when it is true again, one time', function (?Closure $meanwhile, int $count) {
    config()->set('queue.default', 'database');
    NotificationEmailSetting::factory()->quiet('09:00', '11:30')->create(['user_id' => $this->owner->id]);
    $people = membersUntil(10);
    memberWork();
    app(LeavesCommunities::class)->leave($people[0], $this->community->fresh());
    memberWork('2027-02-01T11:30:00Z');
    $mine = fn (): array => array_values(array_filter(memberMails(), fn (string $mail): bool => str_starts_with($mail, $this->owner->email.':')));
    expect($mine())->toBe([]);
    $meanwhile?->call($this);

    // The last place is taken again, then people leave and come, and somebody finds no place
    foreach ([1, 2] as $_) {
        [$person] = membersUntil(10);
        memberWork();
        someoneTries();
        memberWork();
        app(LeavesCommunities::class)->leave($person, $this->community->fresh());
    }

    expect($mine())->toBe(array_fill(0, $count, $this->owner->email.': Writers Club is full: all 10 places are in use'))
        ->and(Notification::query()->where('user_id', $this->owner->id)->whereNotNull('member_alert_id')->count())->toBe(1)
        // The admin read theirs at the first time
        ->and(array_filter(memberMails(), fn (string $mail): bool => str_starts_with($mail, $this->c['admin']->email.':')))->toHaveCount(1);
})->with([
    'nobody saw the line' => [null, 1],
    'the person saw the line' => [fn () => Notification::query()->whereNotNull('member_alert_id')->update(['seen_at' => now()]), 0],
    'the group is off now' => [fn () => NotificationEmailChoice::query()->create(['user_id' => $this->owner->id, 'group' => KnowiiNotificationEmailGroup::MemberPlaces, 'state' => NotificationEmailChoice::STATE_OFF]), 0],
]);

test('an instance that takes its plans away has no line, no email and no switch any more', function () {
    config()->set('queue.default', 'database');
    NotificationEmailSetting::factory()->quiet('09:00', '11:30')->create(['user_id' => $this->owner->id]);
    membersUntil(8);
    memberWork();
    config()->set('plans.plans', null);
    memberWork('2027-02-01T11:30:00Z');

    expect(memberLines($this->owner))->toBe([])
        ->and(array_filter(memberMails(), fn (string $mail): bool => str_starts_with($mail, $this->owner->email.':')))->toBe([])
        ->and(array_keys($this->actingAs($this->owner)->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS_EMAIL_SETTINGS))->json('data.groups')))->toBe(['replies_and_mentions', 'direct_messages']);
});

test('the message goes with its community, and its line with it', function () {
    membersUntil(8);
    $this->community->purge();

    expect(MemberAlert::query()->count())->toBe(0)->and(Notification::query()->count())->toBe(0);
});

// ---------------------------------------------------------------------------------------------------------------------
// The tables
// ---------------------------------------------------------------------------------------------------------------------

test('the way back and the way forward give the same tables, and a second run changes nothing', function () {
    membersUntil(8);
    $migration = require database_path('migrations/2027_01_10_100000_tell_the_managers_about_the_members.php');
    // The ones after it, which add an item to the lines
    $next = require database_path('migrations/2027_01_14_100000_tell_the_owner_about_a_question_without_an_answer.php');
    $last = require database_path('migrations/2027_01_25_100000_tell_the_people_of_a_cohort.php');
    $shape = static fn (): array => [
        ...DB::table('information_schema.columns')->whereIn('table_name', ['member_alerts', 'notifications'])->orderBy('table_name')->orderBy('column_name')->get()
            ->map(static fn (object $column): string => "$column->table_name.$column->column_name $column->data_type $column->is_nullable $column->column_default")->all(),
        ...DB::table('pg_indexes')->whereIn('tablename', ['member_alerts', 'notifications'])->orderBy('indexname')->pluck('indexdef')->all(),
        ...DB::table('pg_constraint')->whereRaw("conrelid::regclass::text IN ('member_alerts', 'notifications')")->orderBy('conname')->selectRaw("conname || ' ' || convalidated::text || ' ' || pg_get_constraintdef(oid) as definition")->pluck('definition')->all(),
    ];
    $before = $shape();
    foreach ([KnowiiNotificationEmailGroup::MemberPlaces, KnowiiNotificationEmailGroup::DirectMessages] as $group) {
        NotificationEmailChoice::query()->create(['user_id' => $this->owner->id, 'group' => $group, 'state' => NotificationEmailChoice::STATE_OFF]);
    }
    // An email and a line of another kind stay
    MailDelivery::query()->firstOrFail()->replicate(['cuid'])->forceFill(['cuid' => 'another-email', 'kind' => KnowiiMailKind::Storage])->save();
    $line = Notification::factory()->create(['user_id' => $this->owner->id]);
    expect(MailDelivery::query()->count())->toBe(3);

    $last->down();
    $next->down();
    $migration->down();
    expect(Schema::hasTable('member_alerts'))->toBeFalse()->and(Schema::hasColumn('notifications', 'member_alert_id'))->toBeFalse()
        // The code of before cannot read a kind, an email and a switch that it does not know
        ->and(DB::table('notifications')->where('kind', 'member_places')->count())->toBe(0)
        ->and(DB::table('mail_deliveries')->pluck('kind')->all())->toBe(['storage'])
        ->and(DB::table('notifications')->pluck('id')->all())->toBe([$line->id])
        ->and(DB::table('notification_email_choices')->pluck('group')->all())->toBe(['direct_messages']);
    expect(DB::table('pg_constraint')->where('conname', 'notifications_one_item')->value('convalidated'))->toBeTrue();
    $migration->up();
    $next->up();
    $last->up();
    expect($shape())->toBe($before);
    $migration->up();
    $next->up();
    $last->up();
    expect($shape())->toBe($before)->and(implode("\n", $before))->not->toContain('NOT VALID')
        // The lines of the other kinds are not in this index
        ->and((string) DB::table('pg_indexes')->where('indexname', 'notifications_member_alert_unique')->value('indexdef'))->toEndWith('WHERE (member_alert_id IS NOT NULL)');
});
