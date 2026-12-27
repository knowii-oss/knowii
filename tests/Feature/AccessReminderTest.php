<?php

use App\Constants;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Enums\KnowiiAccessReasonKind;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiMailKind;
use App\Events\Notifications\NotificationsChanged;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\InviteLink;
use App\Models\MailDelivery;
use App\Models\Notification;
use App\Models\NotificationEmailCommunityStop;
use App\Models\NotificationEmailSetting;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\AccessLength;
use App\Support\AccessReason;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;

/*
 * The reminder before the end of an access, and the line when the end came (#1452, ADR 0088, design 4.4): when each one goes,
 * what it says, and every change that stops it. A reminder is a line and an email, the end is a line only.
 */

beforeEach(function () {
    $this->travelTo('2027-01-04T10:00:00Z');
    config()->set(['queue.default' => 'database', 'mail.default' => 'array', 'mail.queue' => 'mail', 'mail.rate_limit_per_second' => 0, 'mail.from.address' => 'hello@knowii.test', 'app.timezone' => 'UTC']);
    Mail::purge('array');
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['name' => 'The Note Garden']);
    $this->group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxremind Club']);
    $this->person = $this->c['member'];
    $this->person->forceFill(['time_zone' => 'Europe/Brussels', 'email' => 'remind@example.com'])->save();
});

/**
 * @param  array<string, ?string>  $choices
 */
function armChoose(array $choices): void
{
    NotificationEmailSetting::query()->updateOrCreate(['user_id' => test()->person->id], $choices);
}

function armClub(?string $end, ?AccessGroup $group = null, ?User $to = null): AccessGroupGrant
{
    AccessGroupMemberships::give($group ?? test()->group, $to ?? test()->person, AccessReason::manual(test()->c['owner']->id)->until($end === null ? null : CarbonImmutable::parse($end)));

    return AccessGroupGrant::query()->where('kind', KnowiiAccessReasonKind::Manual)->latest('id')->firstOrFail();
}

/**
 * The scheduler at this moment, then the mail worker
 */
function armRun(string $moment): void
{
    test()->travelTo($moment);
    foreach (['access:settle', 'access:remind'] as $command) {
        test()->artisan($command)->assertSuccessful();
    }
    armWork();
}

function armWork(): void
{
    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--memory' => 0, '--queue' => 'mail', '--sleep' => 0, '--tries' => 3]);
}

/**
 * @return list<string>
 */
function armLines(?User $of = null): array
{
    return Notification::query()->where('user_id', ($of ?? test()->person)->id)->whereNotNull('access_group_grant_id')->orderBy('id')->get()
        ->map(static fn (Notification $line): string => $line->kind->value)->all();
}

/**
 * @return list<Email>
 */
function armMails(): array
{
    $transport = Mail::mailer('array')->getSymfonyTransport();

    return $transport instanceof ArrayTransport ? array_values(array_map(static fn ($message) => $message->getOriginalMessage(), $transport->messages()->all())) : [];
}

/**
 * @return list<string>
 */
function armSubjects(): array
{
    return array_map(static fn (Email $email): string => (string) $email->getSubject(), armMails());
}

// ---------------------------------------------------------------------------------------------------------------------
// When
// ---------------------------------------------------------------------------------------------------------------------

test('the moment of the reminder: in the morning for the person, 7 or 2 days before the last day', function (string $since, string $end, string $zone, ?string $moment) {
    expect(AccessLength::remindAt(CarbonImmutable::parse($since), CarbonImmutable::parse($end), $zone)?->toIso8601ZuluString())->toBe($moment);
})->with([
    '14 days' => ['2027-01-04T10:00:00Z', '2027-01-18T22:59:59Z', 'Europe/Brussels', '2027-01-11T07:00:00Z'],
    '13 days' => ['2027-01-04T10:00:00Z', '2027-01-17T22:59:59Z', 'Europe/Brussels', '2027-01-15T07:00:00Z'],
    '3 days' => ['2027-01-04T10:00:00Z', '2027-01-07T22:59:59Z', 'Europe/Brussels', '2027-01-05T07:00:00Z'],
    '2 days' => ['2027-01-04T10:00:00Z', '2027-01-06T22:59:59Z', 'Europe/Brussels', null],
    'the days of the calendar, from the last minutes of a day' => ['2027-01-04T22:50:00Z', '2027-01-18T22:59:59Z', 'Europe/Brussels', '2027-01-11T07:00:00Z'],
    'over the change to summer time' => ['2027-03-20T22:50:00Z', '2027-04-03T21:59:59Z', 'Europe/Brussels', '2027-03-27T07:00:00Z'],
    'the change is between the reminder and the end' => ['2027-03-01T10:00:00Z', '2027-03-31T21:59:59Z', 'Europe/Brussels', '2027-03-24T07:00:00Z'],
    'another zone' => ['2027-01-04T10:00:00Z', '2027-02-04T04:59:59Z', 'America/New_York', '2027-01-27T13:00:00Z'],
]);

test('a reminder goes once, with a line and an email, then the end has a line and no email', function () {
    armClub('2027-02-03T22:59:59Z');
    armRun('2027-01-27T06:55:00Z');
    expect(armLines())->toBe([])->and(armSubjects())->toBe([]);

    armRun('2027-01-27T07:00:00Z');
    expect(armLines())->toBe(['access_ends_soon'])->and(armSubjects())->toBe(['Your access to Qxremind Club ends on 3 February 2027']);
    foreach (['2027-01-27T07:05:00Z', '2027-01-29T07:00:00Z', '2027-02-03T22:55:00Z'] as $later) {
        armRun($later);
    }
    expect(armLines())->toBe(['access_ends_soon'])->and(armSubjects())->toHaveCount(1);

    armRun('2027-02-03T23:00:00Z');
    armRun('2027-02-03T23:05:00Z');
    expect(armLines())->toBe(['access_ended'])->and(armSubjects())->toHaveCount(1);
});

test('two runs that meet write one reminder', function () {
    $grant = armClub('2027-02-03T22:59:59Z');
    $this->travelTo('2027-01-27T07:00:00Z');

    // Both read the reason before one of them writes
    $first = AccessGroupGrant::query()->findOrFail($grant->id);
    $second = AccessGroupGrant::query()->findOrFail($grant->id);

    expect(AccessGroupMemberships::claimReminder($first))->toBeTrue()->and(AccessGroupMemberships::claimReminder($second))->toBeFalse();
});

test('a run that meets a change of its people reminds nobody of an end that is not near', function (string $change) {
    armClub('2027-02-03T22:59:59Z');
    $this->travelTo('2027-01-27T07:00:00Z');
    $isChanged = false;
    // The change comes after the read of the list and before the locks
    DB::listen(function ($query) use (&$isChanged, $change): void {
        if (! $isChanged && str_contains($query->sql, 'as "in_since"')) {
            $isChanged = true;
            $change === 'the end moves'
                ? DB::table('access_group_grants')->update(['ends_at' => '2027-06-01T10:00:00Z'])
                : DB::table('users')->where('id', $this->person->id)->delete();
        }
    });

    $this->artisan('access:remind')->expectsOutput('People reminded of the end of an access: 0')->assertSuccessful();

    expect($isChanged)->toBeTrue()->and(armLines())->toBe([]);
})->with(['the end moves', 'the account goes']);

test('a claim fails when the end moved, or when another reason came since the read', function (Closure $change) {
    $grant = armClub('2027-02-03T22:59:59Z');
    $this->travelTo('2027-01-27T07:00:00Z');
    $read = AccessGroupGrant::query()->findOrFail($grant->id);

    $change->call($this, $grant);

    expect(AccessGroupMemberships::claimReminder($read))->toBeFalse()->and($grant->refresh()->reminded_at)->toBeNull();
})->with([
    'another end' => [fn (AccessGroupGrant $grant) => AccessGroupMemberships::changeEnd($grant, CarbonImmutable::parse('2027-02-04T22:59:59Z'), $this->c['owner'])],
    'no end' => [fn (AccessGroupGrant $grant) => AccessGroupMemberships::changeEnd($grant, null, $this->c['owner'])],
    'a rule' => [fn () => AccessGroupMemberships::give($this->group, $this->person, AccessReason::rule())],
    'a removal' => [fn () => AccessGroupMemberships::takeAway($this->group, $this->person, $this->c['owner'])],
]);

test('a scheduler that stopped for some days sends the reminder late, and none for an end that passed', function () {
    armClub('2027-02-03T22:59:59Z');
    armRun('2027-02-02T15:00:00Z');
    expect(armLines())->toBe(['access_ends_soon'])->and(armSubjects())->toHaveCount(1);

    $second = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxremind Second']);
    armClub('2027-03-03T22:59:59Z', $second);
    $this->travelTo('2027-03-05T10:00:00Z');
    // The reminder comes before the task of the end
    foreach (['access:remind', 'access:settle', 'access:remind'] as $command) {
        $this->artisan($command)->assertSuccessful();
    }
    armWork();

    expect(armLines())->toBe(['access_ended', 'access_ended'])->and(armSubjects())->toHaveCount(1);
});

test('a new end after the moment waits for some minutes, then goes at once', function () {
    $grant = armClub('2027-06-01T10:00:00Z');
    $this->travelTo('2027-02-10T15:00:00Z');
    AccessGroupMemberships::changeEnd($grant, CarbonImmutable::parse('2027-02-12T22:59:59Z'), $this->c['owner']);

    armRun('2027-02-10T15:05:00Z');
    expect(armLines())->toBe([]);
    armRun('2027-02-10T15:10:00Z');
    expect(armLines())->toBe(['access_ends_soon'])->and(armSubjects())->toBe(['Your access to Qxremind Club ends on 12 February 2027']);
});

test('a short end given now by hand waits for some minutes too, for a new reason and for the same one again', function (bool $isThere) {
    if ($isThere) {
        armClub(null);
    }
    // The person is in the group for a long time: the moment of the reminder of this end passed
    AccessGroupMemberships::give($this->group, $this->person, AccessReason::rule());
    $this->travelTo('2027-02-10T15:00:00Z');
    armClub('2027-02-12T22:59:59Z');
    AccessGroupMemberships::releaseRule($this->group->id, $this->person->id);

    armRun('2027-02-10T15:05:00Z');
    expect(armLines())->toBe([]);
    armRun('2027-02-10T15:10:00Z');
    expect(armLines())->toBe(['access_ends_soon']);
})->with(['a new reason' => [false], 'the same one again' => [true]]);

test('a moved end takes the old reminder away, and the new end has its own', function () {
    $grant = armClub('2027-02-03T22:59:59Z');
    armRun('2027-01-27T07:00:00Z');
    Event::fake([NotificationsChanged::class]);

    AccessGroupMemberships::changeEnd($grant, CarbonImmutable::parse('2027-03-03T22:59:59Z'), $this->c['owner']);

    expect(armLines())->toBe([]);
    Event::assertDispatched(NotificationsChanged::class, 1);
    armRun('2027-02-23T07:00:00Z');
    expect(armLines())->toBe([]);
    armRun('2027-02-24T07:00:00Z');
    expect(armLines())->toBe(['access_ends_soon'])->and(armSubjects())->toBe(['Your access to Qxremind Club ends on 3 February 2027', 'Your access to Qxremind Club ends on 3 March 2027']);
});

// ---------------------------------------------------------------------------------------------------------------------
// Who gets none
// ---------------------------------------------------------------------------------------------------------------------

test('nobody is told while another reason keeps the person', function (string $end, bool $endLine) {
    armClub('2027-02-03T22:59:59Z');
    AccessGroupMemberships::give($this->group, $this->person, $end === 'none' ? AccessReason::rule() : AccessReason::invitation($this->c['owner']->id)->until(CarbonImmutable::parse($end)));

    armRun('2027-01-27T07:00:00Z');
    armRun('2027-02-03T23:00:00Z');

    expect(armLines())->toBe($endLine ? ['access_ends_soon'] : [])->and($this->person->accessGroups()->count())->toBe(1);
})->with([
    'without an end' => ['none', false],
    'with a later end' => ['2027-06-01T10:00:00Z', false],
    // The later of the two ends is the end of the access: its reminder is due on 28 January
    'with an end one day later' => ['2027-02-04T22:59:59Z', true],
]);

test('another reason without an end takes the reminder away', function () {
    armClub('2027-02-03T22:59:59Z');
    armRun('2027-01-27T07:00:00Z');

    AccessGroupMemberships::give($this->group, $this->person, AccessReason::rule());

    expect(armLines())->toBe([]);
});

test('a reason that starts after the end does not keep the person: the reminder goes', function () {
    armClub('2027-02-03T22:59:59Z');
    AccessGroupMemberships::give($this->group, $this->person, AccessReason::invitation($this->c['owner']->id)->startingAt(CarbonImmutable::parse('2027-03-01T10:00:00Z')));

    armRun('2027-01-27T07:00:00Z');

    expect(armLines())->toBe(['access_ends_soon']);
});

test('two reasons with the same end are one reminder', function () {
    armClub('2027-02-03T22:59:59Z');
    AccessGroupMemberships::give($this->group, $this->person, AccessReason::invitation($this->c['owner']->id)->until(CarbonImmutable::parse('2027-02-03T22:59:59Z')));

    armRun('2027-01-27T07:00:00Z');

    expect(armLines())->toBe(['access_ends_soon'])->and(armMails())->toHaveCount(1);
});

test('the line of an end is about the last end, also when the scheduler stopped over both', function (bool $byTheTask) {
    AccessGroupMemberships::give($this->group, $this->person, AccessReason::invitation($this->c['owner']->id)->until(CarbonImmutable::parse('2027-01-20T22:59:59Z')));
    $last = armClub('2027-01-21T22:59:59Z');
    AccessGroupMemberships::give($this->group, $this->person, AccessReason::inviteLink(InviteLink::factory()->create(['community_id' => $this->community->id])->id)->until(CarbonImmutable::parse('2027-01-19T22:59:59Z')));
    $this->travelTo('2027-01-22T10:00:00Z');
    Event::fake([NotificationsChanged::class]);

    $byTheTask ? $this->artisan('access:settle')->assertSuccessful() : AccessGroupMemberships::takeAway($this->group, $this->person, $this->c['owner']);

    expect(Notification::query()->where('user_id', $this->person->id)->sole()->access_group_grant_id)->toBe($last->id);
    Event::assertDispatched(NotificationsChanged::class, 1);
})->with(['the task' => [true], 'a removal' => [false]]);

test('the owner and an admin get no line: they read every space', function (string $who) {
    $person = $this->c[$who];
    armClub('2027-02-03T22:59:59Z', to: $person);

    armRun('2027-01-27T07:00:00Z');
    armRun('2027-02-03T23:00:00Z');

    expect(armLines($person))->toBe([])->and($person->accessGroups()->count())->toBe(0);
})->with(['owner', 'admin']);

test('a removal has no line, also of a reason with an end, and a leave takes the lines away', function () {
    $grant = armClub('2027-02-03T22:59:59Z');
    AccessGroupMemberships::endReason($grant, $this->c['owner']);
    armRun('2027-02-03T23:00:00Z');
    expect(armLines())->toBe([]);

    armClub('2027-02-28T22:59:59Z');
    armRun('2027-02-21T07:00:00Z');
    expect(armLines())->toBe(['access_ends_soon']);
    app(LeavesCommunities::class)->leave(User::query()->findOrFail($this->person->id), $this->community->refresh());
    armRun('2027-02-28T23:00:00Z');
    expect(armLines())->toBe([]);
});

test('a change in the minute after the end writes the line of the end, when it does not keep the person', function (Closure $change, array $lines) {
    armClub('2027-02-03T22:59:59Z');
    $this->travelTo('2027-02-03T23:00:10Z');

    $change->call($this);

    expect(armLines())->toBe($lines);
    armRun('2027-02-03T23:01:00Z');
    expect(armLines())->toBe($lines);
})->with([
    'removed' => [fn () => AccessGroupMemberships::takeAway($this->group, $this->person, $this->c['owner']), ['access_ended']],
    'given again' => [fn () => armClub('2027-04-01T10:00:00Z'), []],
    'given again for later' => [fn () => AccessGroupMemberships::give($this->group, $this->person, AccessReason::manual($this->c['owner']->id)->startingAt(CarbonImmutable::parse('2027-03-01T10:00:00Z'))), ['access_ended']],
]);

test('an access that started and ended while the scheduler did not run says nothing', function () {
    AccessGroupMemberships::give($this->group, $this->person, AccessReason::manual($this->c['owner']->id)->until(CarbonImmutable::parse('2027-01-20T10:00:00Z'))->startingAt(CarbonImmutable::parse('2027-01-10T10:00:00Z')));

    armRun('2027-01-25T10:00:00Z');

    expect(armLines())->toBe([])->and(AccessGroupGrant::query()->sole()->ended_at)->not->toBeNull();
});

test('a change after an access that nobody had says nothing of its end', function () {
    AccessGroupMemberships::give($this->group, $this->person, AccessReason::manual($this->c['owner']->id)->until(CarbonImmutable::parse('2027-01-20T10:00:00Z'))->startingAt(CarbonImmutable::parse('2027-01-10T10:00:00Z')));
    $this->travelTo('2027-01-25T10:00:00Z');

    AccessGroupMemberships::give($this->group, $this->person, AccessReason::manual($this->c['owner']->id)->startingAt(CarbonImmutable::parse('2027-03-01T10:00:00Z')));

    expect(armLines())->toBe([]);
});

// ---------------------------------------------------------------------------------------------------------------------
// The email
// ---------------------------------------------------------------------------------------------------------------------

test('the email says the end in the zone of the person, what stays and whom to ask, and it has no stop link', function () {
    armClub('2027-02-03T22:59:59Z');
    armRun('2027-01-27T07:00:00Z');

    $email = armMails()[0];
    $url = route('communities.about', ['communitySlug' => $this->community->slug]).'#your-access-title';
    expect((string) $email->getTextBody())->toContain("Your access to Qxremind Club ends on 3 February 2027\nYou have Qxremind Club until the end of that day. What you wrote and what you did stays.\n\nDo you want to stay? Ask the team of The Note Garden.\nSee your access: {$url}\n\nYou got this email because you have an access to The Note Garden that ends.\n")
        ->toContain('This email has no switch of its own.')
        ->and((string) $email->getHtmlBody())->toContain('<a class="button" href="'.e($url).'">See your access</a>')
        ->and($email->getFrom()[0]->getName())->toBe('The Note Garden')
        ->and($email->getTo()[0]->getAddress())->toBe('remind@example.com')
        ->and($email->getHeaders()->has('List-Unsubscribe'))->toBeFalse()
        ->and(MailDelivery::query()->sole()->kind)->toBe(KnowiiMailKind::AccessEndsSoon);
});

test('an end that is not the end of a day has its time', function () {
    armClub('2027-02-03T10:30:00Z');
    armRun('2027-01-27T07:00:00Z');

    expect(armSubjects())->toBe(['Your access to Qxremind Club ends on 3 February 2027, 11:30'])
        ->and((string) armMails()[0]->getTextBody())->toContain('You have Qxremind Club until that time.');
});

test('two groups that end on the same day are two lines and one email', function () {
    armClub('2027-02-03T22:59:59Z');
    armClub('2027-02-03T22:59:59Z', AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxremind Library']));

    armRun('2027-01-27T07:00:00Z');

    expect(armLines())->toBe(['access_ends_soon', 'access_ends_soon'])->and(armSubjects())->toBe(['Your access to 2 groups ends soon']);
    $text = (string) armMails()[0]->getTextBody();
    expect(substr_count($text, 'ends on 3 February 2027'))->toBe(2)->and(substr_count($text, 'See your access'))->toBe(1);
});

test('a second email names only the group that the first one did not', function () {
    armClub('2027-02-03T22:59:59Z');
    armClub('2027-02-05T22:59:59Z', AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxremind Library']));

    armRun('2027-01-27T07:00:00Z');
    armRun('2027-01-29T07:00:00Z');

    expect(armSubjects())->toBe(['Your access to Qxremind Club ends on 3 February 2027', 'Your access to Qxremind Library ends on 5 February 2027']);
});

test('names of people are text in both parts and one line in the subject', function () {
    $this->group->update(['name' => "Qx<b>Club</b>\nBcc: x@example.com"]);
    armClub('2027-02-03T22:59:59Z');
    armRun('2027-01-27T07:00:00Z');

    $email = armMails()[0];
    expect((string) $email->getHtmlBody())->not->toContain('<b>Club</b>')->and((string) $email->getSubject())->not->toContain("\n")->and($email->getBcc())->toBe([]);
});

test('the email follows the choices of the person: the line comes at once in every case', function (Closure $choose, ?string $sentAt) {
    $choose->call($this);
    armClub('2027-02-03T22:59:59Z');
    armRun('2027-01-27T07:00:00Z');
    expect(armLines())->toBe(['access_ends_soon'])->and(armSubjects())->toBe([]);

    if ($sentAt !== null) {
        $this->travelTo(CarbonImmutable::parse($sentAt)->subMinute());
        armWork();
        expect(armSubjects())->toBe([]);
        $this->travelTo($sentAt);
        armWork();
        expect(armSubjects())->toHaveCount(1);
    }
    armRun('2027-02-03T22:50:00Z');
    expect(armSubjects())->toHaveCount($sentAt === null ? 0 : 1);
})->with([
    'the quiet hours' => [fn () => armChoose(['quiet_from' => '22:00', 'quiet_until' => '09:30']), '2027-01-27T08:30:00Z'],
    'a pause that ends' => [fn () => armChoose(['paused_until' => '2027-01-30T10:00:00Z']), '2027-01-30T10:00:00Z'],
    'a pause that ends after the access' => [fn () => armChoose(['paused_until' => '2027-02-20T10:00:00Z']), null],
    'the community is stopped' => [fn () => NotificationEmailCommunityStop::query()->create(['user_id' => $this->person->id, 'community_id' => $this->community->id]), null],
    'the address is not checked' => [fn () => $this->person->forceFill(['email_verified_at' => null])->save(), null],
]);

test('a full week moves the email to the first place, and another email of the week counts it', function () {
    // One place of the week waits for the weekly summary
    for ($at = 1; $at < Constants::NOTIFICATION_MAILS_PER_WEEK; $at++) {
        MailDelivery::query()->create(['kind' => KnowiiMailKind::RepliesAndMentions, 'user_id' => $this->person->id, 'channel' => 'email', 'status' => KnowiiMailDeliveryStatus::Sent, 'claimed_at' => CarbonImmutable::parse('2027-01-21T11:00:00Z')->addHours($at), 'sent_at' => now()]);
    }
    armClub('2027-02-03T22:59:59Z');
    armRun('2027-01-27T07:00:00Z');
    expect(armSubjects())->toBe([]);

    $this->travelTo('2027-01-28T12:00:01Z');
    armWork();
    expect(armSubjects())->toHaveCount(1);
});

test('an email that waited does not go when it is not true any more', function (Closure $change) {
    armChoose(['paused_until' => '2027-01-30T10:00:00Z']);
    $grant = armClub('2027-02-03T22:59:59Z');
    armRun('2027-01-27T07:00:00Z');

    $change->call($this, $grant);
    $this->travelTo('2027-01-30T10:00:00Z');
    armWork();

    expect(armSubjects())->toBe([])->and(MailDelivery::query()->sole()->status)->toBe(KnowiiMailDeliveryStatus::Skipped);
})->with([
    'the end moved' => [fn (AccessGroupGrant $grant) => AccessGroupMemberships::changeEnd($grant, CarbonImmutable::parse('2027-05-03T22:59:59Z'), $this->c['owner'])],
    'another reason' => [fn () => AccessGroupMemberships::give($this->group, $this->person, AccessReason::rule())],
    'removed' => [fn () => AccessGroupMemberships::takeAway($this->group, $this->person, $this->c['owner'])],
    'the line was seen' => [fn () => Notification::query()->whereNotNull('access_group_grant_id')->update(['seen_at' => now()])],
    'an admin now' => [fn () => $this->community->users()->updateExistingPivot($this->person->id, ['role' => KnowiiCommunityMemberRole::Admin])],
]);

// ---------------------------------------------------------------------------------------------------------------------
// What the person reads, and the time table
// ---------------------------------------------------------------------------------------------------------------------

test('the list and the "Catch up" card give the group and the end, and no words', function () {
    armClub('2027-02-03T22:59:59Z');
    armRun('2027-01-27T07:00:00Z');
    $access = ['group' => ['cuid' => $this->group->cuid, 'name' => 'Qxremind Club'], 'ends_at' => '2027-02-03T22:59:59+00:00'];

    $this->actingAs(User::query()->findOrFail($this->person->id))->getJson('/api/v1/notifications')->assertOk()
        ->assertJsonPath('data.0.kind', 'access_ends_soon')->assertJsonPath('data.0.level', 1)->assertJsonPath('data.0.reason', 'has_access')
        ->assertJsonPath('data.0.access', $access)->assertJsonPath('data.0.target.access_group_cuid', $this->group->cuid)->assertJsonPath('data.0.message', null)->assertJsonPath('data.0.space', null);
    $line = collect($this->getJson("/api/v1/communities/{$this->community->cuid}/catch-up?since=2027-01-20")->assertOk()->json('data.lines'))->firstWhere('notification_kind', 'access_ends_soon');
    expect($line['access'])->toBe($access);
});

test('a reminder costs the same number of queries for each person', function () {
    $count = function (int $people): int {
        foreach (User::factory()->count($people)->create() as $user) {
            $this->community->users()->attach($user, ['role' => 'member']);
            armClub('2027-02-03T22:59:59Z', to: $user);
        }
        $this->travelTo('2027-01-27T07:00:00Z');
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->artisan('access:remind')->assertSuccessful();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->travelTo('2027-01-04T10:00:00Z');

        return $queries;
    };
    $empty = $count(0);
    $one = $count(1) - $empty;

    expect($count(4) - $empty)->toBeLessThanOrEqual(4 * $one);
});

test('the reminder runs every 5 minutes, and a killed run stops it for 4 minutes at most', function () {
    $task = collect(app(Schedule::class)->events())->sole(static fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'access:remind'));

    expect($task->expression)->toBe('*/5 * * * *')->and($task->withoutOverlapping)->toBeTrue()->and($task->expiresAt)->toBe(4)->and($task->onOneServer)->toBeTrue();
});
