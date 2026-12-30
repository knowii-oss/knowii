<?php

use App\Contracts\Notifications\Notifies;
use App\Contracts\Reports\DecidesModerationCases;
use App\Contracts\Reports\ReportsContent;
use App\Contracts\Reports\WithdrawsReports;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiEmailSuppressionReason;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationEmailRhythm;
use App\Mail\NewReports;
use App\Models\Community;
use App\Models\EmailSuppression;
use App\Models\MailDelivery;
use App\Models\MailDeliveryItem;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\NotificationEmailChoice;
use App\Models\NotificationEmailCommunityStop;
use App\Models\NotificationEmailSetting;
use App\Models\Post;
use App\Models\Report;
use App\Models\Space;
use App\Models\User;
use App\Support\NewReportMails;
use App\Support\NewReportMailWords;
use App\Support\NotificationMailGate;
use App\Support\NotificationMailHistory;
use App\Support\ResendClient;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Mail\Transport\ResendTransport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;

/*
 * The email about new reports for the people who may decide on them (#1480, ADR 0081): when it goes, what it holds, its
 * limits, and every change between the queue and the send that keeps a report out of it. The lines are in NewReportNoticeTest.
 */

beforeEach(function () {
    Carbon::setTestNow(CarbonImmutable::parse('2026-12-01T10:00:00Z'));
    config()->set(['queue.default' => 'database', 'mail.default' => 'array', 'mail.queue' => 'mail', 'mail.rate_limit_per_second' => 0, 'mail.from.address' => 'hello@knowii.test', 'app.name' => 'Knowii', 'app.timezone' => 'UTC', 'legal.contact_email' => '']);
    Mail::purge('array');
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['name' => 'Notes']);
    $this->space = Space::factory()->create(['community_id' => $this->community->id, 'name' => 'Open discussion']);
    $this->author = $this->c['member'];
    $this->author->update(['name' => 'Aurelia Authorname', 'username' => 'aurelia-u', 'email' => 'aurelia@example.com']);
    $this->reporter = User::factory()->withUserProfile()->create(['name' => 'Rupert Reportername', 'username' => 'rupert-u', 'email' => 'rupert@example.com']);
    $this->community->users()->attach($this->reporter, ['role' => KnowiiCommunityMemberRole::Member]);
    // Only the owner decides, except where a test says more: one account to follow
    $this->community->users()->detach([$this->c['admin']->id, $this->c['moderator']->id]);
    $this->owner = $this->c['owner'];
    $this->owner->update(['email' => 'owner@example.com']);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * A member reports a new post of the author, or the given one, and the job of the lines runs. The emails stay in the queue
 */
function nrmReport(?Post $post = null, ?User $by = null, string $reason = 'spam'): Report
{
    $post ??= Post::factory()->inSpace(test()->space)->create(['author_id' => test()->author->id, 'title' => 'Qxtitle offer', 'body' => 'Qxbody words']);
    $report = app(ReportsContent::class)->report(User::query()->findOrFail(($by ?? test()->reporter)->id), $post->community, [
        'item_kind' => 'post', 'item_cuid' => $post->cuid, 'reason' => $reason, 'text' => 'Qxtext of the report', 'good_faith' => true,
    ]);
    nrmWork('notifications');

    return $report;
}

function nrmWork(string $queue = 'mail'): void
{
    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--memory' => 0, '--queue' => $queue, '--sleep' => 0, '--tries' => 3]);
}

/**
 * @return list<Email>
 */
function nrmSent(): array
{
    $transport = Mail::mailer('array')->getSymfonyTransport();
    $messages = $transport instanceof ArrayTransport ? $transport->messages()->all() : [];

    return array_values(array_map(static fn ($message) => $message->getOriginalMessage(), $messages));
}

/**
 * @return list<string>
 */
function nrmSubjects(): array
{
    return array_map(static fn (Email $email): string => (string) $email->getSubject(), nrmSent());
}

/**
 * @return list<string> the state of each email about new reports, in the order of the queue
 */
function nrmRows(): array
{
    return array_values(MailDelivery::query()->where('kind', 'report_new')->orderBy('id')->get()->map(static fn (MailDelivery $row): string => $row->status->value)->all());
}

function nrmAt(string $moment): void
{
    Carbon::setTestNow(CarbonImmutable::parse($moment));
}

/**
 * When the emails that wait in the queue are due
 *
 * @return list<string>
 */
function nrmDue(): array
{
    return array_values(DB::table('jobs')->where('queue', 'mail')->orderBy('id')->pluck('available_at')->map(static fn ($at): string => CarbonImmutable::createFromTimestampUTC((int) $at)->format('Y-m-d H:i'))->all());
}

/**
 * The mail provider gives these answers, one after the other
 *
 * @param  list<Response|ConnectException>  $answers
 * @return ArrayObject<int, array{request: Request}> the requests that it got
 */
function nrmResend(array $answers): ArrayObject
{
    config(['mail.default' => 'resend', 'services.resend.key' => 're_test_key']);
    $requests = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler($answers));
    $stack->push(Middleware::history($requests));
    Mail::extend('resend', static fn () => new ResendTransport(ResendClient::withKey('re_test_key', $stack)));
    Mail::purge('resend');

    return $requests;
}

function nrmAccepted(string $id): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], '{"id":"'.$id.'"}');
}

/**
 * The mail worker at each of these moments
 */
function nrmWorkAt(string ...$moments): void
{
    foreach ($moments as $moment) {
        nrmAt($moment);
        nrmWork();
    }
}

/**
 * A notification mail of another kind that the owner got
 */
function nrmOther(string $claimedAt, KnowiiMailKind $kind = KnowiiMailKind::RepliesAndMentions): void
{
    MailDelivery::query()->create(['kind' => $kind, 'user_id' => test()->owner->id, 'channel' => 'email', 'status' => KnowiiMailDeliveryStatus::Sent, 'claimed_at' => CarbonImmutable::parse($claimedAt), 'sent_at' => CarbonImmutable::parse($claimedAt)]);
}

// What it holds

test('one report: the subject, the place, the button to the case and why the person got it (#1480)', function () {
    $case = nrmReport(reason: 'harassment')->moderationCase;
    nrmWork();

    expect(nrmSent())->toHaveCount(1);
    $email = nrmSent()[0];
    $url = route('moderation-cases.show', ['communitySlug' => $this->community->slug, 'moderationCase' => $case->cuid]);
    expect($email->getSubject())->toBe('Report: Harassment or hate in Open discussion')
        ->and($email->getFrom()[0]->getName())->toBe('Notes')
        ->and($email->getFrom()[0]->getAddress())->toBe('hello@knowii.test')
        ->and($email->getTo()[0]->getAddress())->toBe('owner@example.com')
        ->and([$email->getCc(), $email->getBcc(), $email->getReplyTo()])->toBe([[], [], []])
        ->and((string) $email->getTextBody())->toContain("Report: Harassment or hate in Open discussion\nA post in Notes, reported on December 1, 2026 at 10:00 (UTC)\nOpen the report: {$url}\n\nYou got this email because you moderate Notes.\n")
        ->and((string) $email->getHtmlBody())->toContain('<a class="button" href="'.e($url).'">Open the report</a>')->toContain('A post in Notes, reported on');
});

test('the footer says that the pause and the stop of a community apply, gives the settings, and has no stop link (#1480)', function () {
    nrmReport();
    nrmWork();

    $email = nrmSent()[0];
    $note = 'This email has no switch of its own. The pause of your emails and the stop of the emails of one community, in your notification settings, apply to it.';
    expect((string) $email->getTextBody())->toContain($note."\nSettings: ".route('profile.notifications'))
        ->and((string) $email->getHtmlBody())->toContain('<p>'.$note.'</p>')->toContain('href="'.route('profile.notifications').'"')
        ->and($email->getHeaders()->has('List-Unsubscribe'))->toBeFalse()
        ->and($email->getHeaders()->has('List-Unsubscribe-Post'))->toBeFalse();
    foreach ([(string) $email->getTextBody(), (string) $email->getHtmlBody()] as $part) {
        expect($part)->not->toContain('/stop')->not->toContain('Stop emails');
    }
});

test('neither part, nor the subject, nor the queued job says who reported, who wrote the item, or its words (#1480)', function () {
    $report = nrmReport(reason: 'illegal');
    $payload = json_decode((string) DB::table('jobs')->where('queue', 'mail')->sole()->payload, true);
    $command = (string) app('encrypter')->decrypt($payload['data']['command']);
    expect($command)->not->toContain($report->cuid)->not->toContain($report->moderationCase->cuid)->not->toContain('Report:')->not->toContain('Qx');
    nrmWork();

    $email = nrmSent()[0];
    foreach ([(string) $email->getSubject(), (string) $email->getTextBody(), (string) $email->getHtmlBody(), $email->getHeaders()->toString()] as $part) {
        foreach (['Qx', $this->reporter->name, $this->reporter->username, $this->reporter->cuid, 'rupert', $report->cuid, $this->author->name, $this->author->username, $this->author->cuid, 'aurelia'] as $hidden) {
            expect($part)->not->toContain($hidden);
        }
    }
});

test('a value of a person is text in both parts and one line in the subject (#1480)', function () {
    $this->community->update(['name' => '<b>Notes</b> [x](https://evil.example)']);
    $this->space->update(['name' => "Talk <script>alert(1)</script>\nBcc: x@example.com"]);
    nrmReport();
    nrmWork();

    $email = nrmSent()[0];
    expect((string) $email->getHtmlBody())->not->toContain('<script>')->not->toContain('<b>Notes</b>')->not->toContain('href="https://evil.example"')
        ->and((string) $email->getSubject())->not->toContain("\n")
        ->and($email->getBcc())->toBe([])
        ->and((string) $email->getTextBody())->toContain('<script>alert(1)</script>');
});

test('the owner reports: the other people of the team get the email, and the owner none (#1480)', function () {
    $this->community->users()->attach($this->c['moderator'], ['role' => KnowiiCommunityMemberRole::Moderator]);
    $this->c['moderator']->update(['email' => 'moderator@example.com']);
    nrmReport(by: $this->owner);
    nrmWork();

    expect(array_map(static fn (Email $email): string => $email->getTo()[0]->getAddress(), nrmSent()))->toBe(['moderator@example.com']);
});

test('several reports in one email: the subject, one block for each, 20 at most and the link to the queue (#1480)', function () {
    nrmAt('2026-12-01T23:00:00Z');
    foreach (range(1, 22) as $number) {
        $post = Post::factory()->inSpace($this->space)->create(['author_id' => $this->author->id]);
        $case = ModerationCase::factory()->onPost($post)->create();
        $report = Report::factory()->on($case)->by($this->reporter)->create();
        app(Notifies::class)->notifyReport($report);
    }
    nrmWork('notifications');
    nrmAt('2026-12-02T08:00:00Z');
    nrmWork();

    expect(nrmSubjects())->toBe(['22 reports in Notes']);
    $text = (string) nrmSent()[0]->getTextBody();
    expect(substr_count($text, 'Open the report: '))->toBe(20)
        ->and($text)->toContain('and 2 more reports in Notes: '.route('moderation-cases.index', ['communitySlug' => $this->community->slug]))
        ->and(MailDeliveryItem::query()->count())->toBe(22);
});

test('reports of two communities: one email from the instance, with the name of each community (#1480)', function () {
    nrmAt('2026-12-01T23:00:00Z');
    nrmReport();
    $garden = Community::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Garden']);
    $garden->users()->attach($this->reporter, ['role' => KnowiiCommunityMemberRole::Member]);
    nrmReport(Post::factory()->inSpace(Space::factory()->create(['community_id' => $garden->id, 'name' => 'Plants']))->create(['author_id' => $this->author->id]));
    nrmAt('2026-12-02T08:00:00Z');
    nrmWork();

    $email = nrmSent()[0];
    expect(nrmSubjects())->toBe(['2 reports'])
        ->and($email->getFrom()[0]->getName())->toBe('Knowii')
        ->and((string) $email->getTextBody())->toContain("Report: Spam in Open discussion\nA post in Notes, reported on ")->toContain("Report: Spam in Plants\nA post in Garden, reported on ")
        ->toContain('You got this email because you moderate Notes and Garden.')
        // The name of each button tells the reports apart
        ->and((string) $email->getHtmlBody())->toContain('>Open the report: Spam in Open discussion, December 1, 2026 at 23:00</a>')->toContain('>Open the report: Spam in Plants, December 1, 2026 at 23:00</a>');
});

test('the time tells two reports with the same reason and space apart, in the zone of the reader (#1480)', function () {
    $this->owner->forceFill(['time_zone' => 'Europe/Brussels'])->save();
    nrmAt('2026-12-01T23:10:00Z');
    nrmReport();
    nrmAt('2026-12-02T00:40:00Z');
    nrmReport();
    nrmAt('2026-12-02T08:00:00Z');
    nrmWork();

    expect(nrmSubjects())->toBe(['2 reports in Notes']);
    $email = nrmSent()[0];
    foreach (['December 2, 2026 at 00:10', 'December 2, 2026 at 01:40'] as $time) {
        expect((string) $email->getTextBody())->toContain("Report: Spam in Open discussion\nA post in Notes, reported on {$time} (Europe/Brussels)\n")
            ->and((string) $email->getHtmlBody())->toContain(">Open the report: Spam in Open discussion, {$time}</a>");
    }
});

test('the time is the one of the last report on the item (#1480)', function () {
    $this->owner->forceFill(['time_zone' => 'Europe/Brussels'])->save();
    $second = User::factory()->withUserProfile()->create();
    $this->community->users()->attach($second, ['role' => KnowiiCommunityMemberRole::Member]);
    nrmAt('2026-12-01T23:10:00Z');
    $post = Post::factory()->inSpace($this->space)->create(['author_id' => $this->author->id]);
    nrmReport($post);
    nrmAt('2026-12-02T00:10:00Z');
    nrmReport($post, $second);
    nrmAt('2026-12-02T08:00:00Z');
    nrmWork();

    expect(nrmSubjects())->toHaveCount(1)
        ->and((string) nrmSent()[0]->getTextBody())->toContain('reported on December 2, 2026 at 01:10 (Europe/Brussels)')->not->toContain('at 00:10');
});

test('in the hour that comes twice in the zone of the reader, the time has its offset, and only then (#1480)', function (string $at, string $time) {
    $this->owner->forceFill(['time_zone' => 'Europe/Brussels'])->save();
    $line = new Notification;
    $line->updated_at = Carbon::parse($at);

    expect(NewReportMailWords::time($line, $this->owner))->toBe($time);
})->with([
    'before' => ['2026-10-24T23:59:00Z', 'October 25, 2026 at 01:59'],
    'the first one' => ['2026-10-25T00:30:00Z', 'October 25, 2026 at 02:30 UTC+02:00'],
    'the second one' => ['2026-10-25T01:30:00Z', 'October 25, 2026 at 02:30 UTC+01:00'],
    'after' => ['2026-10-25T02:00:00Z', 'October 25, 2026 at 03:00'],
    'the hour that does not exist in March' => ['2026-03-29T01:00:00Z', 'March 29, 2026 at 03:00'],
]);

// When it goes

test('it goes at once, whatever the rhythm and the groups of the other emails (#1480)', function () {
    NotificationEmailSetting::factory()->rhythm(KnowiiNotificationEmailRhythm::Never)->create(['user_id' => $this->owner->id]);
    foreach (KnowiiNotificationEmailGroup::cases() as $group) {
        NotificationEmailChoice::query()->create(['user_id' => $this->owner->id, 'group' => $group, 'state' => NotificationEmailChoice::STATE_OFF]);
    }
    // The two emails a day are for the replies, the mentions and the messages
    nrmOther('2026-12-01T08:00:00Z');
    nrmOther('2026-12-01T09:00:00Z', KnowiiMailKind::DirectMessages);
    nrmReport();
    expect(nrmDue())->toBe(['2026-12-01 10:00']);
    nrmWork();

    expect(nrmRows())->toBe(['sent']);
});

test('the quiet hours hold it: one email at their end for every report that waits (#1480)', function () {
    foreach (['22:30', '23:15', '23:50'] as $time) {
        nrmAt("2026-12-01T{$time}:00Z");
        nrmReport();
    }
    expect(nrmDue())->toBe(array_fill(0, 3, '2026-12-02 08:00'));
    nrmWork();
    expect(nrmSent())->toBe([]);

    nrmAt('2026-12-02T08:00:00Z');
    nrmWork();

    expect(nrmSubjects())->toBe(['3 reports in Notes'])
        ->and(nrmRows())->toBe(['sent', 'skipped', 'skipped'])
        ->and(DB::table('jobs')->where('queue', 'mail')->count())->toBe(0);
});

test('a pause of some hours moves it, and a pause of days leaves the line only (#1480)', function () {
    $settings = NotificationEmailSetting::factory()->pausedUntil(now()->addHours(3))->create(['user_id' => $this->owner->id]);
    nrmReport();
    expect(nrmDue())->toBe(['2026-12-01 13:00']);

    $settings->forceFill(['paused_until' => now()->addDays(2)])->save();
    nrmReport();
    expect(nrmDue())->toHaveCount(1)->and(Notification::query()->count())->toBe(2);

    // The pause is longer now: the first email does not go either
    nrmAt('2026-12-01T13:00:00Z');
    nrmWork();
    expect(nrmSent())->toBe([])->and(nrmRows())->toBe(['skipped']);
});

test('a full week moves it to the next free place, or leaves the line only when it is more than a day away (#1480)', function (string $first, array $due) {
    nrmOther($first);
    foreach (range(1, 5) as $hour) {
        nrmOther("2026-11-29T0{$hour}:00:00Z");
    }
    nrmReport();

    expect(nrmDue())->toBe($due)->and(Notification::query()->count())->toBe(1);
})->with([
    'a place this afternoon' => ['2026-11-24T15:00:00Z', ['2026-12-01 15:00']],
    'no place for two days' => ['2026-11-26T15:00:00Z', []],
]);

test('it counts in the weekly budget of the other notification emails, and account mail does not (#1480)', function () {
    nrmReport();
    nrmWork();

    $history = NotificationMailHistory::of($this->owner->id, CarbonImmutable::now());
    expect($history->reports)->toHaveCount(1)
        ->and($history->rhythm)->toBe([])
        ->and(MailDelivery::query()->sole()->claimed_at?->eq(now()))->toBeTrue();
    foreach (range(1, 5) as $hour) {
        nrmOther("2026-11-30T0{$hour}:00:00Z");
    }
    // 6 in the week: the last place is the one of the weekly summary
    expect(NotificationMailHistory::of($this->owner->id, CarbonImmutable::now())->budgetFrom(CarbonImmutable::now(), false)->greaterThan(now()))->toBeTrue();
});

test('at most one of these emails in 60 minutes: the next one holds every report of that hour (#1480)', function () {
    nrmReport();
    nrmWork();
    foreach (['10:05', '10:20', '10:40'] as $time) {
        nrmAt("2026-12-01T{$time}:00Z");
        nrmReport();
    }
    expect(nrmDue())->toBe(array_fill(0, 3, '2026-12-01 11:00'));
    nrmAt('2026-12-01T11:00:00Z');
    nrmWork();

    expect(nrmSubjects())->toBe(['Report: Spam in Open discussion', '3 reports in Notes']);
});

test('at most three of these emails in 7 days: the lines go on, and the other emails keep their places (#1480)', function () {
    foreach (['10:00', '12:00', '14:00', '16:00'] as $time) {
        nrmAt("2026-12-01T{$time}:00Z");
        nrmReport();
        nrmWork();
    }
    expect(nrmSent())->toHaveCount(3)->and(Notification::query()->count())->toBe(4)
        ->and(NotificationMailHistory::of($this->owner->id, CarbonImmutable::now())->budgetFrom(CarbonImmutable::now(), false)->equalTo(now()))->toBeTrue();

    // The day when the first one leaves the 7 days
    nrmAt('2026-12-08T09:00:00Z');
    nrmReport();
    expect(nrmDue())->toBe(['2026-12-08 10:00']);
    nrmAt('2026-12-08T10:00:00Z');
    nrmWork();
    // The report of the first day is too old for an email
    expect(nrmSubjects()[3])->toBe('Report: Spam in Open discussion')->and(MailDeliveryItem::query()->count())->toBe(4);
});

test('60 minutes that end in the quiet hours: the email goes at their end (#1480)', function () {
    nrmAt('2026-12-01T21:30:00Z');
    nrmReport();
    nrmWork();
    nrmAt('2026-12-01T21:45:00Z');
    nrmReport();

    expect(nrmDue())->toBe(['2026-12-02 08:00']);
});

test('the planner of the other emails keeps the ones about reports in the week (#1480)', function () {
    $moment = CarbonImmutable::parse('2026-12-01T10:00:00Z');
    $history = (new NotificationMailHistory(reports: array_fill(0, 5, $moment->subDay())))->withRhythmMail($moment);

    expect($history->reports)->toHaveCount(5)->and($history->budgetFrom($moment, false)->greaterThan($moment))->toBeTrue();
});

test('the moment of the limits, without a database (#1480)', function (array $sent, string $expected) {
    $history = new NotificationMailHistory(reports: array_map(CarbonImmutable::parse(...), $sent));

    expect(NewReportMails::withinLimits(CarbonImmutable::parse('2026-12-08T10:00:00Z'), $history)->toIso8601ZuluString())->toBe($expected);
})->with([
    'none before' => [[], '2026-12-08T10:00:00Z'],
    '59 minutes ago' => [['2026-12-08T09:01:00Z'], '2026-12-08T10:01:00Z'],
    '60 minutes ago' => [['2026-12-08T09:00:00Z'], '2026-12-08T10:00:00Z'],
    'two in the week' => [['2026-12-02T09:00:00Z', '2026-12-03T09:00:00Z'], '2026-12-08T10:00:00Z'],
    'three in the week' => [['2026-12-03T09:00:00Z', '2026-12-02T09:00:00Z', '2026-12-04T09:00:00Z'], '2026-12-09T09:00:00Z'],
    'the first of three leaves now' => [['2026-12-01T10:00:00Z', '2026-12-03T09:00:00Z', '2026-12-04T09:00:00Z'], '2026-12-08T10:00:00Z'],
]);

// One line, one email, until the person sees it

test('a second report on a line that went by email sends nothing more until the person sees it (#1480)', function () {
    $post = Post::query()->findOrFail(nrmReport()->moderationCase->post_id);
    nrmWork();
    $member = function (): User {
        $user = User::factory()->withUserProfile()->create();
        $this->community->users()->attach($user, ['role' => KnowiiCommunityMemberRole::Member]);

        return $user;
    };

    nrmAt('2026-12-01T12:00:00Z');
    nrmReport($post, $member(), 'harassment');
    expect(DB::table('jobs')->where('queue', 'mail')->count())->toBe(0);

    // Seen, then a new report makes the line new again: an email goes, with the reasons that stand
    Notification::query()->update(['seen_at' => now()]);
    nrmAt('2026-12-01T14:00:00Z');
    nrmReport($post, $member(), 'rules');
    nrmWork();

    expect(nrmSubjects())->toBe(['Report: Spam in Open discussion', 'Report: Spam, Harassment or hate, Against the rules of this community in Open discussion']);
});

test('after a line that was read, the new line of the next report goes by email (#1480)', function () {
    $post = Post::query()->findOrFail(nrmReport()->moderationCase->post_id);
    nrmWork();
    Notification::query()->update(['seen_at' => now(), 'read_at' => now()]);
    $user = User::factory()->withUserProfile()->create();
    $this->community->users()->attach($user, ['role' => KnowiiCommunityMemberRole::Member]);
    nrmAt('2026-12-01T14:00:00Z');
    nrmReport($post, $user);
    nrmWork();

    expect(nrmSent())->toHaveCount(2)->and(Notification::query()->count())->toBe(2);
});

// Between the queue and the send

test('what changed after the email was queued keeps the report out of it (#1480)', function (Closure $change, string $reason) {
    $report = nrmReport();
    expect(nrmRows())->toBe(['queued']);
    Log::spy();
    $change($report);
    nrmWork();

    expect(nrmSent())->toBe([])->and(nrmRows()[0])->toBe('skipped')->and(DB::table('failed_jobs')->count())->toBe(0);
    Log::shouldHaveReceived('info')->withArgs(static fn (string $message, array $context = []): bool => $message === 'A notification mail is not sent' && $context['reason'] === $reason && $context['kind'] === 'report_new')->once();
})->with([
    'the person saw the line' => [fn () => Notification::query()->update(['seen_at' => now()]), NotificationMailGate::NOTHING_WAITS],
    'the case is decided' => [fn (Report $report) => app(DecidesModerationCases::class)->decide(test()->owner, test()->community, $report->moderationCase, ['content_action' => 'kept']), NotificationMailGate::NOTHING_WAITS],
    'the report is withdrawn' => [fn (Report $report) => app(WithdrawsReports::class)->withdraw(test()->reporter, test()->community, $report), NotificationMailGate::NOTHING_WAITS],
    'the person is not the owner any more' => [fn () => test()->community->forceFill(['owner_id' => test()->author->id])->save(), NotificationMailGate::NOTHING_WAITS],
    'the community is stopped' => [fn () => NotificationEmailCommunityStop::query()->create(['user_id' => test()->owner->id, 'community_id' => test()->community->id]), NotificationMailGate::NOTHING_WAITS],
    'a pause' => [fn () => NotificationEmailSetting::factory()->pausedUntil(now()->addHour())->create(['user_id' => test()->owner->id]), NotificationMailGate::PAUSED],
    'the address is suppressed' => [fn () => EmailSuppression::query()->create(['user_id' => test()->owner->id, 'email' => 'owner@example.com', 'reason' => KnowiiEmailSuppressionReason::HardBounce, 'suppressed_at' => now(), 'last_event_at' => now()]), NotificationMailGate::ADDRESS_SUPPRESSED],
    'another email of the kind went' => [fn () => nrmOther('2026-12-01T09:30:00Z', KnowiiMailKind::NewReport), NotificationMailGate::REPORT_LIMIT],
]);

test('one of two cases is decided: the email holds the other one (#1480)', function () {
    nrmAt('2026-12-01T23:00:00Z');
    $first = nrmReport();
    nrmReport(reason: 'harassment');
    app(DecidesModerationCases::class)->decide($this->owner, $this->community, $first->moderationCase, ['content_action' => 'kept']);
    nrmAt('2026-12-02T08:00:00Z');
    nrmWork();

    expect(nrmSubjects())->toBe(['Report: Harassment or hate in Open discussion']);
});

test('no email is queued for an address that is not verified or suppressed, or for a stopped community, and the line stays (#1480)', function (Closure $given) {
    $given();
    nrmReport();

    expect(MailDelivery::query()->count())->toBe(0)->and(DB::table('jobs')->where('queue', 'mail')->count())->toBe(0)->and(Notification::query()->count())->toBe(1);
})->with([
    'not verified' => [fn () => test()->owner->forceFill(['email_verified_at' => null])->save()],
    'suppressed' => [fn () => EmailSuppression::query()->create(['user_id' => test()->owner->id, 'email' => 'owner@example.com', 'reason' => KnowiiEmailSuppressionReason::HardBounce, 'suppressed_at' => now(), 'last_event_at' => now()])],
    'a stopped community' => [fn () => NotificationEmailCommunityStop::query()->create(['user_id' => test()->owner->id, 'community_id' => test()->community->id])],
]);

test('the same job twice, or two jobs, send one email (#1480)', function () {
    nrmReport();
    nrmReport();
    $jobs = DB::table('jobs')->where('queue', 'mail')->get()->map(static fn (stdClass $job): array => (array) $job)->all();
    expect($jobs)->toHaveCount(2);
    nrmWork();
    DB::table('jobs')->insert($jobs);
    nrmWork();

    expect(nrmSubjects())->toBe(['2 reports in Notes'])->and(nrmRows())->toBe(['sent', 'skipped'])->and(DB::table('failed_jobs')->count())->toBe(0);
});

test('after a lost answer, the next try has the key and the content of the first one, also when a new report waits (#1480)', function () {
    $requests = nrmResend([new ConnectException('No answer', new Request('POST', '/emails')), nrmAccepted('mail-1')]);
    nrmReport();
    nrmWork();
    expect(nrmRows())->toBe(['unsure']);
    nrmAt('2026-12-01T10:10:00Z');
    nrmReport(reason: 'harassment');
    nrmWork();

    expect($requests)->toHaveCount(2)
        ->and((string) $requests[1]['request']->getBody())->toBe((string) $requests[0]['request']->getBody())
        ->and($requests[1]['request']->getHeaderLine('Idempotency-Key'))->toBe($requests[0]['request']->getHeaderLine('Idempotency-Key'))
        ->and(nrmRows())->toBe(['sent', 'queued']);
});

test('an email that fails clearly is tried again with its line, recorded once (#1480)', function () {
    $requests = nrmResend([new Response(422, ['Content-Type' => 'application/json'], '{"name":"validation_error","statusCode":422,"message":"no"}'), nrmAccepted('mail-1')]);
    nrmReport();
    nrmWork();
    expect(nrmRows())->toBe(['failed']);

    nrmWorkAt('2026-12-01T10:02:00Z');

    expect($requests)->toHaveCount(2)->and(nrmRows())->toBe(['sent'])->and(MailDeliveryItem::query()->count())->toBe(1);
});

// Refused for its moment at the send: planned again

test('a lost answer moves the 60 minutes: the report that came in between still goes by email (#1480)', function () {
    nrmResend([new ConnectException('No answer', new Request('POST', '/emails')), nrmAccepted('mail-1'), nrmAccepted('mail-2')]);
    nrmReport();
    nrmWork();
    nrmAt('2026-12-01T10:00:30Z');
    nrmReport(reason: 'harassment');
    nrmWorkAt('2026-12-01T10:01:30Z', '2026-12-01T11:00:00Z', '2026-12-01T11:00:30Z');
    expect(nrmRows())->toBe(['sent', 'skipped', 'queued']);

    nrmWorkAt('2026-12-01T11:01:30Z');

    expect(nrmRows())->toBe(['sent', 'skipped', 'sent'])->and(DB::table('jobs')->where('queue', 'mail')->count())->toBe(0);
});

test('another email took the last place of the week: the report goes at the next free place (#1480)', function () {
    nrmOther('2026-11-25T09:30:00Z');
    foreach (range(1, 4) as $hour) {
        nrmOther("2026-11-29T0{$hour}:00:00Z");
    }
    nrmAt('2026-12-01T23:00:00Z');
    nrmReport();
    expect(nrmDue())->toBe(['2026-12-02 08:00']);
    nrmOther('2026-12-02T08:00:00Z');

    nrmWorkAt('2026-12-02T08:00:00Z');
    expect(nrmDue())->toBe(['2026-12-02 09:30'])->and(nrmSent())->toBe([]);
    nrmWorkAt('2026-12-02T09:30:00Z');

    expect(nrmRows())->toBe(['skipped', 'sent']);
});

test('a pause that starts after the report moves its email to the end of the pause (#1480)', function () {
    nrmReport();
    NotificationEmailSetting::factory()->pausedUntil(now()->addHour())->create(['user_id' => $this->owner->id]);

    nrmWork();
    expect(nrmDue())->toBe(['2026-12-01 11:00']);
    nrmWorkAt('2026-12-01T11:00:00Z');

    expect(nrmRows())->toBe(['skipped', 'sent']);
});

test('many emails that are refused give one new email, and a report of more than 24 hours gives none (#1480)', function () {
    nrmAt('2026-12-01T22:30:00Z');
    foreach (range(1, 8) as $ignored) {
        nrmReport();
    }
    $settings = NotificationEmailSetting::factory()->pausedUntil(CarbonImmutable::parse('2026-12-02T09:00:00Z'))->create(['user_id' => $this->owner->id]);
    nrmWorkAt('2026-12-02T08:00:00Z');
    expect(nrmDue())->toBe(['2026-12-02 09:00'])->and(MailDelivery::query()->count())->toBe(9);

    // The new email is refused too, and the next moment is more than 24 hours after the reports
    $settings->forceFill(['paused_until' => CarbonImmutable::parse('2026-12-02T22:30:00Z')])->save();
    nrmWorkAt('2026-12-02T09:00:00Z');

    expect(nrmDue())->toBe([])->and(array_unique(nrmRows()))->toBe(['skipped'])->and(Notification::query()->count())->toBe(8);
});

test('on a queue that does not wait, an email that is refused for its moment ends (#1480)', function () {
    config()->set('queue.default', 'sync');
    nrmAt('2026-12-01T23:00:00Z');
    nrmReport();

    expect(nrmRows())->toBe(['skipped'])->and(nrmSent())->toBe([])->and(Notification::query()->count())->toBe(1);

    // Due now, and refused by a pause that started: one new email, which does not wait either
    nrmAt('2026-12-02T10:00:00Z');
    $line = Notification::query()->sole();
    $line->forceFill(['updated_at' => now()])->save();
    NotificationEmailSetting::factory()->pausedUntil(now()->addHour())->create(['user_id' => $this->owner->id]);
    Mail::to($this->owner)->queue(new NewReports($this->owner));

    expect(nrmRows())->toBe(['skipped', 'skipped', 'skipped'])->and(nrmSent())->toBe([]);
});

test('the new email is for the reports of the communities that are not stopped (#1480)', function () {
    nrmReport();
    $garden = Community::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Garden']);
    $garden->users()->attach($this->reporter, ['role' => KnowiiCommunityMemberRole::Member]);
    nrmAt('2026-12-01T10:01:00Z');
    nrmReport(Post::factory()->inSpace(Space::factory()->create(['community_id' => $garden->id, 'name' => 'Plants']))->create(['author_id' => $this->author->id]));
    NotificationEmailCommunityStop::query()->create(['user_id' => $this->owner->id, 'community_id' => $garden->id]);
    NotificationEmailSetting::factory()->pausedUntil(now()->addHour())->create(['user_id' => $this->owner->id]);

    nrmWorkAt('2026-12-01T10:01:00Z', '2026-12-01T11:01:00Z');

    expect(nrmSubjects())->toBe(['Report: Spam in Open discussion']);
});

test('while the mail budget holds mail, the email is held and the line stays (#1480)', function () {
    DB::table('mail_usage_months')->insert(['cuid' => 'mailbudgetrowfortestsaac', 'month' => '2026-12-01', 'sent_count' => 0, 'held_until' => '2027-01-01 00:00:00', 'created_at' => now(), 'updated_at' => now()]);
    nrmReport();
    nrmWork();

    expect(nrmSent())->toBe([])->and(nrmRows())->toBe(['held'])->and(Notification::query()->count())->toBe(1);
});

test('the claim takes the lock of the account before it reads the lines (#1480)', function () {
    nrmReport();
    $queries = [];
    DB::listen(static function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    nrmWork();

    $lock = array_search(true, array_map(static fn (string $sql): bool => str_contains($sql, 'from "users"') && str_contains($sql, 'for no key update'), $queries), true);
    $read = array_search(true, array_map(static fn (string $sql): bool => str_starts_with($sql, 'select * from "notifications"'), $queries), true);
    expect($lock)->toBeInt()->and($read)->toBeGreaterThan($lock);
});

function nrmQueries(Closure $work): int
{
    DB::enableQueryLog();
    $work();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();
    DB::flushQueryLog();

    return $queries;
}

test('the job of the lines runs a small fixed number of queries for each person who decides (#1480)', function () {
    $counts = [];
    foreach (range(1, 4) as $people) {
        if ($people > 1) {
            $this->community->users()->attach(User::factory()->withUserProfile()->create(), ['role' => KnowiiCommunityMemberRole::Moderator]);
        }
        $case = ModerationCase::factory()->onPost(Post::factory()->inSpace($this->space)->create(['author_id' => $this->author->id]))->create();
        $report = Report::factory()->on($case)->by($this->reporter)->create();
        $counts[] = nrmQueries(fn () => app(Notifies::class)->deliverReport($report->id));
        expect(Notification::query()->where('moderation_case_id', $case->id)->count())->toBe($people);
    }

    $each = $counts[1] - $counts[0];
    expect([$counts[2] - $counts[1], $counts[3] - $counts[2]])->toBe([$each, $each])->and($each)->toBeLessThanOrEqual(20);
});

test('the email runs the same number of queries for 1 and 15 reports (#1480)', function () {
    $emails = [];
    foreach ([1, 15] as $day => $reports) {
        nrmAt('2026-12-0'.($day * 2 + 1).'T23:00:00Z');
        for ($i = 0; $i < $reports; $i++) {
            $case = ModerationCase::factory()->onPost(Post::factory()->inSpace($this->space)->create(['author_id' => $this->author->id]))->create();
            app(Notifies::class)->notifyReport(Report::factory()->on($case)->by($this->reporter)->create());
        }
        nrmWork('notifications');
        DB::table('jobs')->where('id', '!=', DB::table('jobs')->where('queue', 'mail')->min('id'))->delete();
        nrmAt('2026-12-0'.($day * 2 + 2).'T08:00:00Z');
        $emails[] = nrmQueries(fn () => Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'mail', '--sleep' => 0]));
    }

    expect(nrmSubjects())->toBe(['Report: Spam in Open discussion', '15 reports in Notes'])->and($emails[1])->toBe($emails[0]);
});

test('on a queue that does not wait, a moment of less than one second away ends too (#1480)', function () {
    config()->set('queue.default', 'sync');
    nrmAt('2026-12-01T07:59:59.600000Z');
    MailDelivery::created(static function (): void {
        throw_if(MailDelivery::query()->count() > 5, new RuntimeException('Planned without an end'));
    });
    nrmReport();

    expect(nrmRows())->toBe(['skipped']);
});

test('a row whose job is gone does not keep the new email away (#1480)', function () {
    nrmOther('2026-11-20T10:00:00Z', KnowiiMailKind::NewReport);
    MailDelivery::query()->sole()->forceFill(['status' => KnowiiMailDeliveryStatus::Queued, 'claimed_at' => null, 'sent_at' => null, 'created_at' => now()->subHours(27)])->save();
    nrmReport();
    NotificationEmailSetting::factory()->pausedUntil(now()->addHour())->create(['user_id' => $this->owner->id]);
    nrmWork();

    expect(nrmDue())->toBe(['2026-12-01 11:00']);
});

test('the new email is planned under the lock of the account (#1480)', function () {
    $queries = [];
    DB::listen(static function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    NewReportMails::queueAgain($this->owner);

    expect($queries[0])->toContain('from "users"')->toEndWith('for no key update');
});

// The mail to the operator

test('the limits of these emails never delay the mail to the operator about a report "Against the law" (#1480, #1848)', function () {
    config()->set('legal.contact_email', 'operator@example.com');
    // The team got its three emails of the week, the last one a minute ago, and it is quiet for the owner
    foreach (['2026-11-29T10:00:00Z', '2026-11-30T10:00:00Z', '2026-12-01T22:59:00Z'] as $moment) {
        nrmOther($moment, KnowiiMailKind::NewReport);
    }
    nrmAt('2026-12-01T23:00:00Z');
    nrmReport(reason: 'illegal');
    nrmReport(reason: 'illegal');
    nrmWork('default');
    nrmWork();

    expect(array_map(static fn (Email $email): string => $email->getTo()[0]->getAddress(), nrmSent()))->toBe(['operator@example.com', 'operator@example.com'])
        ->and(nrmRows())->toBe(['sent', 'sent', 'sent'])
        ->and(Notification::query()->count())->toBe(2);
});

test('an operator who also moderates the community gets both mails, each by its own rules (#1480)', function () {
    config()->set('legal.contact_email', 'owner@example.com');
    nrmReport(reason: 'illegal');
    nrmWork('default');
    nrmWork();

    expect(MailDelivery::query()->pluck('kind')->map(static fn (KnowiiMailKind $kind): string => $kind->value)->sort()->values()->all())->toBe(['operator', 'report_new'])
        ->and(nrmSent())->toHaveCount(2)
        ->and(NewReportMailWords::BUTTON)->toBe('Open the report')
        ->and((new NewReports($this->owner))->kind())->toBe(KnowiiMailKind::NewReport);
});
