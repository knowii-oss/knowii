<?php

use App\Contracts\Auth\SendsMagicLinks;
use App\Contracts\CommunityMembers\InvitesCommunityMembers;
use App\Contracts\Mail\ChecksMailBudgets;
use App\Contracts\Notifications\StopsCommunityEmail;
use App\Contracts\Users\ChangesEmailAddresses;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiEmailSuppressionReason;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationEmailRhythm;
use App\Jobs\Middleware\HideMailErrorText;
use App\Jobs\Middleware\HoldNotificationMail;
use App\Jobs\Middleware\SkipSuppressedNotificationMail;
use App\Mail\AccessEndsSoon;
use App\Mail\CommunityInvitation;
use App\Mail\CommunityOwnershipTransferred;
use App\Mail\ConfirmNewEmailAddress;
use App\Mail\EmailAddressChanged;
use App\Mail\IllegalContentReported;
use App\Mail\MagicLink;
use App\Mail\MailBudgetAlert;
use App\Mail\NewReports;
use App\Mail\NotificationMail;
use App\Models\Community;
use App\Models\EmailSuppression;
use App\Models\MailDelivery;
use App\Models\Notification;
use App\Models\NotificationEmailChoice;
use App\Models\NotificationEmailSetting;
use App\Models\User;
use App\Notifications\VerifyEmailAddress;
use App\Support\MailKinds;
use App\Support\MailSettings;
use App\Support\MailStopLink;
use App\Support\NotificationMailGate;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Factories\NotificationEmailSettingFactory;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\QueryException;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Mail\Transport\ResendTransport;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Jetstream\Contracts\DeletesUsers;
use Resend\Client as ResendClient;
use Resend\Transporters\HttpTransporter;
use Resend\ValueObjects\ApiKey;
use Resend\ValueObjects\Transporter\BaseUri;
use Resend\ValueObjects\Transporter\Headers;
use Symfony\Component\Mime\Email;
use Tests\Fixtures\Mail\RefusingTransport;
use Tests\Fixtures\Mail\TestNotificationMail;

/*
 * The delivery log (#1478, ADR 0054): a row for each mail that the platform hands to the mailer, the link to the id of the
 * mail provider, and a notification mail that goes out at most once. The jobs of the notification mail run through the
 * `database` queue and a real worker, like production.
 */

beforeEach(function () {
    Carbon::setTestNow(CarbonImmutable::parse('2026-11-23T10:00:00Z'));
    config(['mail.default' => 'array', 'mail.queue' => 'mail', 'mail.rate_limit_per_second' => 0]);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @return list<Email>
 */
function mdSent(): array
{
    $transport = Mail::mailer('array')->getSymfonyTransport();
    expect($transport)->toBeInstanceOf(ArrayTransport::class);
    $messages = [];
    if ($transport instanceof ArrayTransport) {
        foreach ($transport->messages() as $message) {
            $original = $message->getOriginalMessage();
            if ($original instanceof Email) {
                $messages[] = $original;
            }
        }
    }

    return $messages;
}

function mdHeader(Email $message, string $name): ?string
{
    return $message->getHeaders()->get($name)?->getBodyAsString();
}

function mdRunWorker(string $queue = 'mail'): void
{
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => $queue, '--sleep' => 0, '--tries' => 3]);
}

/**
 * A Resend transport whose client answers with this id, without the network
 */
function mdResendTransport(string $emailId): ResendTransport
{
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['id' => $emailId]))]));

    return new ResendTransport(new ResendClient(new HttpTransporter(
        new GuzzleClient(['handler' => $stack]),
        BaseUri::from('api.resend.example'),
        Headers::withAuthorization(ApiKey::from('re_test_key')),
    )));
}

// The map of the kinds

test('every mail class of the application has a kind in the one map (#1478)', function () {
    $classes = [ResetPassword::class];
    foreach (['Mail', 'Notifications'] as $folder) {
        foreach (glob(dirname(__DIR__, 2).'/app/'.$folder.'/*.php') ?: [] as $file) {
            $classes[] = 'App\\'.$folder.'\\'.basename($file, '.php');
        }
    }

    $missing = [];
    foreach ($classes as $class) {
        $named = array_key_exists($class, MailKinds::CLASSES) || is_subclass_of($class, NotificationMail::class);
        if (! $named) {
            $missing[] = $class;
        }
    }

    expect($missing)->toBe([])
        ->and(count($classes))->toBeGreaterThan(7);
});

test('the kinds of the mails (#1478)', function () {
    expect(MailKinds::of(MagicLink::class))->toBe(KnowiiMailKind::AskedFor)
        ->and(MailKinds::of(ConfirmNewEmailAddress::class))->toBe(KnowiiMailKind::AskedFor)
        ->and(MailKinds::of(VerifyEmailAddress::class))->toBe(KnowiiMailKind::AskedFor)
        ->and(MailKinds::of(ResetPassword::class))->toBe(KnowiiMailKind::AskedFor)
        ->and(MailKinds::of(CommunityInvitation::class))->toBe(KnowiiMailKind::Invitation)
        ->and(MailKinds::of(CommunityOwnershipTransferred::class))->toBe(KnowiiMailKind::Account)
        ->and(MailKinds::of(EmailAddressChanged::class))->toBe(KnowiiMailKind::Account)
        ->and(MailKinds::of(MailBudgetAlert::class))->toBe(KnowiiMailKind::Operator)
        ->and(MailKinds::of(IllegalContentReported::class))->toBe(KnowiiMailKind::Operator)
        ->and(MailKinds::of(NewReports::class))->toBe(KnowiiMailKind::NewReport)
        ->and(MailKinds::of(AccessEndsSoon::class))->toBe(KnowiiMailKind::AccessEndsSoon)
        ->and(MailKinds::of(TestNotificationMail::class))->toBeNull();
});

// A row for each mail

test('the sign-in link gets a row of its account, kind asked_for, and the header that names it (#1478)', function () {
    $ada = User::factory()->create(['email' => 'ada@example.com']);

    app(SendsMagicLinks::class)->send(['email' => 'ada@example.com']);

    $row = MailDelivery::query()->sole();
    expect($row->kind)->toBe(KnowiiMailKind::AskedFor)
        ->and($row->user_id)->toBe($ada->id)
        ->and($row->community_invitation_id)->toBeNull()
        ->and($row->status)->toBe(KnowiiMailDeliveryStatus::Sent)
        ->and($row->sent_at)->not->toBeNull()
        ->and($row->provider_email_id)->toBeNull()
        ->and(mdHeader(mdSent()[0], 'X-Knowii-Delivery'))->toBe($row->cuid);
});

test('a single invitation gets a row of its invitation, never of an account (#1478)', function () {
    $c = communityWithMembers();
    User::factory()->create(['email' => 'grace@example.com']);

    $invitation = app(InvitesCommunityMembers::class)->invite($c['owner'], $c['community'], ['email' => 'grace@example.com', 'role' => KnowiiCommunityMemberRole::Member->value]);

    $row = MailDelivery::query()->sole();
    expect($row->kind)->toBe(KnowiiMailKind::Invitation)
        ->and($row->community_invitation_id)->toBe($invitation->id)
        ->and($row->user_id)->toBeNull()
        ->and(mdHeader(mdSent()[0], 'X-Knowii-Delivery'))->toBe($row->cuid);
});

test('the mails about a new owner get a row of the account that reads each one, kind account (#1478, #1910)', function () {
    $c = communityWithMembers();

    givesCommunity($c['owner'], $c['community'], $c['admin']);

    // The question to the owner and to the member, "you are the owner now", and the answer to the owner before
    expect(MailDelivery::query()->orderBy('id')->get()->map->only(['kind', 'user_id'])->all())->toBe(array_map(
        static fn (User $person): array => ['kind' => KnowiiMailKind::Account, 'user_id' => $person->id],
        [$c['owner'], $c['admin'], $c['admin'], $c['owner']],
    ));
});

test('the email to an owner about a question whose member deleted the account does not go, and its row says so (#1910)', function () {
    $c = communityWithMembers();
    config(['queue.default' => 'database']);
    transferAsked($c['owner'], $c['community'], $c['member']);
    app(DeletesUsers::class)->delete($c['member']->fresh());
    $states = static fn (): array => MailDelivery::query()->where('user_id', $c['owner']->id)->get()->map(static fn (MailDelivery $row): string => $row->status->value)->all();
    expect($states())->toBe(['queued']);

    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--memory' => 0, '--queue' => MailSettings::queue(), '--sleep' => 0, '--tries' => 3]);
    expect($states())->toBe(['skipped'])->and(mdSent())->toHaveCount(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)->and(DB::table('jobs')->where('queue', MailSettings::queue())->count())->toBe(0);
});

test('a change of the address: the confirmation is asked_for, the notice to the address of before is account, both of the account (#1478)', function () {
    $ada = User::factory()->create(['email' => 'ada@example.com']);

    app(ChangesEmailAddresses::class)->request($ada, 'ada.new@example.com');
    $confirm = MailDelivery::query()->sole();
    expect($confirm->kind)->toBe(KnowiiMailKind::AskedFor)
        ->and($confirm->user_id)->toBe($ada->id);

    expect(mdHeader(mdSent()[0], 'X-Knowii-Delivery'))->toBe($confirm->cuid);

    preg_match('#/user/email-change/[^/]+/([a-f0-9]+)#', (string) mdSent()[0]->getHtmlBody(), $matches);
    expect($matches)->toHaveKey(1);
    app(ChangesEmailAddresses::class)->confirm($ada->refresh(), $matches[1]);

    $notice = MailDelivery::query()->where('kind', KnowiiMailKind::Account->value)->sole();
    expect($notice->user_id)->toBe($ada->id);
});

test('the alert of the operator gets a row without an account, kind operator (#1478)', function () {
    config(['mail.budget.monthly_quota' => 100, 'mail.budget.alert_to' => ['ops@example.com']]);
    DB::table('mail_usage_months')->insert(['cuid' => 'mailbudgetrowfortestsaaa', 'month' => '2026-11-01', 'sent_count' => 85, 'created_at' => now(), 'updated_at' => now()]);

    app(ChecksMailBudgets::class)->check();

    $row = MailDelivery::query()->sole();
    expect($row->kind)->toBe(KnowiiMailKind::Operator)
        ->and($row->user_id)->toBeNull()
        ->and($row->community_invitation_id)->toBeNull();
});

test('the address check and the password reset of the framework get no row (#1478)', function () {
    $ada = User::factory()->unverified()->create(['email' => 'ada@example.com']);

    $ada->sendEmailVerificationNotification();
    Password::broker()->sendResetLink(['email' => 'ada@example.com']);

    expect(mdSent())->toHaveCount(2)
        ->and(MailDelivery::query()->count())->toBe(0)
        ->and(mdHeader(mdSent()[0], 'X-Knowii-Delivery'))->toBeNull();
});

test('a row cannot belong to an account and to an invitation (#1478)', function () {
    $c = communityWithMembers();
    $invitation = $c['community']->communityInvitations()->create(['email' => 'grace@example.com', 'role' => 'member']);

    expect(fn () => MailDelivery::query()->create(['kind' => KnowiiMailKind::Invitation, 'user_id' => $c['member']->id, 'community_invitation_id' => $invitation->id, 'status' => KnowiiMailDeliveryStatus::Queued]))
        ->toThrow(QueryException::class);
});

// The id of the provider

test('a send through the Resend transport fills the id of the provider (#1478)', function () {
    Mail::extend('resend', static fn () => mdResendTransport('em-provider-1'));
    config(['mail.default' => 'resend', 'mail.mailers.resend' => ['transport' => 'resend'], 'services.resend.key' => 're_test_key']);
    Mail::purge('resend');
    User::factory()->create(['email' => 'ada@example.com']);

    app(SendsMagicLinks::class)->send(['email' => 'ada@example.com']);

    $row = MailDelivery::query()->sole();
    expect($row->provider_email_id)->toBe('em-provider-1')
        ->and($row->status)->toBe(KnowiiMailDeliveryStatus::Sent);
});

test('a send with the array transport leaves the id of the provider null and fails nothing (#1478)', function () {
    User::factory()->create(['email' => 'ada@example.com']);

    app(SendsMagicLinks::class)->send(['email' => 'ada@example.com']);

    expect(MailDelivery::query()->sole()->provider_email_id)->toBeNull()
        ->and(mdSent())->toHaveCount(1);
});

test('the listener never throws: a header that names no row changes nothing (#1478)', function () {
    Mail::html('<p>x</p>', static function ($message) {
        $message->to('ada@example.com')->subject('x');
        $message->getSymfonyMessage()->getHeaders()->addTextHeader('X-Knowii-Delivery', 'nosuchrowaaaaaaaaaaaaaaaa');
    });

    expect(mdSent())->toHaveCount(1)
        ->and(MailDelivery::query()->count())->toBe(0);
});

// A notification mail goes out at most once

test('a notification mail hides the text of an error, then has the hold, the skip of a suppressed address or a stopped group, and the rate limiter (#1478)', function () {
    $middleware = (new TestNotificationMail)->middleware();

    expect($middleware)->toHaveCount(4)
        ->and($middleware[0])->toBeInstanceOf(HideMailErrorText::class)
        ->and($middleware[1])->toBeInstanceOf(HoldNotificationMail::class)
        ->and($middleware[2])->toBeInstanceOf(SkipSuppressedNotificationMail::class)
        ->and($middleware[3])->toBeInstanceOf(RateLimited::class);
});

test('a notification mail is queued with a row queued, of its account and its group, and the worker sends it once (#1478)', function () {
    config(['queue.default' => 'database']);
    $ada = User::factory()->create(['email' => 'ada@example.com']);

    Mail::to($ada)->queue(new TestNotificationMail('Hello', $ada, KnowiiNotificationEmailGroup::Events));

    $row = MailDelivery::query()->sole();
    expect($row->status)->toBe(KnowiiMailDeliveryStatus::Queued)
        ->and($row->kind)->toBe(KnowiiMailKind::Events)
        ->and($row->user_id)->toBe($ada->id);

    mdRunWorker();

    expect(mdSent())->toHaveCount(1)
        ->and($row->refresh()->status)->toBe(KnowiiMailDeliveryStatus::Sent)
        ->and(mdHeader(mdSent()[0], 'X-Knowii-Delivery'))->toBe($row->cuid);
});

test('the second run of the same job sends nothing; a run after failed sends once (#1478)', function () {
    config(['queue.default' => 'database']);
    $ada = User::factory()->create(['email' => 'ada@example.com']);
    Mail::to($ada)->queue(new TestNotificationMail('Hello', $ada));
    $job = (array) DB::table('jobs')->sole();
    unset($job['id']);

    mdRunWorker();
    expect(mdSent())->toHaveCount(1);

    // The same job again (a crash after the send, before the job ended)
    DB::table('jobs')->insert($job);
    mdRunWorker();
    expect(mdSent())->toHaveCount(1)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);

    // A row that failed can be claimed again
    MailDelivery::query()->update(['status' => KnowiiMailDeliveryStatus::Failed->value]);
    DB::table('jobs')->insert($job);
    mdRunWorker();
    expect(mdSent())->toHaveCount(2)
        ->and(MailDelivery::query()->sole()->status)->toBe(KnowiiMailDeliveryStatus::Sent);
});

test('an error of the transport sets the row failed, and the retry sends it (#1478)', function () {
    config(['queue.default' => 'database']);
    Mail::extend('refusing', static fn () => new RefusingTransport(null));
    config(['mail.mailers.refusing' => ['transport' => 'refusing'], 'mail.default' => 'refusing']);
    Mail::purge('refusing');
    $ada = User::factory()->create(['email' => 'ada@example.com']);
    Mail::to($ada)->queue(new TestNotificationMail('Hello', $ada));

    mdRunWorker();

    expect(MailDelivery::query()->sole()->status)->toBe(KnowiiMailDeliveryStatus::Failed);

    // The job keeps the name of its mailer: the same mailer works again
    Mail::extend('refusing', static fn () => Mail::mailer('array')->getSymfonyTransport());
    Mail::purge('refusing');
    Carbon::setTestNow(now()->addMinutes(2));
    mdRunWorker();

    expect(mdSent())->toHaveCount(1)
        ->and(MailDelivery::query()->sole()->status)->toBe(KnowiiMailDeliveryStatus::Sent);
});

test('a held notification mail sets its row held (#1478)', function () {
    config(['queue.default' => 'database']);
    DB::table('mail_usage_months')->insert(['cuid' => 'mailbudgetrowfortestsaab', 'month' => '2026-11-01', 'sent_count' => 0, 'held_until' => '2026-12-01 00:00:00', 'created_at' => now(), 'updated_at' => now()]);
    $ada = User::factory()->create(['email' => 'ada@example.com']);
    Mail::to($ada)->queue(new TestNotificationMail('Hello', $ada));

    mdRunWorker();

    expect(mdSent())->toHaveCount(0)
        ->and(MailDelivery::query()->sole()->status)->toBe(KnowiiMailDeliveryStatus::Held);
});

test('a notification mail to a suppressed address is not sent: the job ends as done, with the row skipped (#1478)', function () {
    config(['queue.default' => 'database']);
    $ada = User::factory()->create(['email' => 'ada@example.com']);
    EmailSuppression::query()->create(['user_id' => $ada->id, 'email' => 'ada@example.com', 'reason' => KnowiiEmailSuppressionReason::HardBounce, 'suppressed_at' => now(), 'last_event_at' => now()]);
    Mail::to($ada)->queue(new TestNotificationMail('Hello', $ada));

    mdRunWorker();

    expect(mdSent())->toHaveCount(0)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(MailDelivery::query()->sole()->status)->toBe(KnowiiMailDeliveryStatus::Skipped);
});

test('a notification mail of a group that the member stopped is not sent either (#1478)', function () {
    config(['queue.default' => 'database']);
    $ada = User::factory()->create(['email' => 'ada@example.com']);
    NotificationEmailChoice::query()->create(['user_id' => $ada->id, 'group' => KnowiiNotificationEmailGroup::Events, 'state' => NotificationEmailChoice::STATE_OFF]);
    Mail::to($ada)->queue(new TestNotificationMail('Stopped', $ada, KnowiiNotificationEmailGroup::Events));
    Mail::to($ada)->queue(new TestNotificationMail('Still on', $ada, KnowiiNotificationEmailGroup::DirectMessages));

    mdRunWorker();
    mdRunWorker();

    expect(mdSent())->toHaveCount(1)
        ->and(mdSent()[0]->getSubject())->toBe('Still on')
        ->and(MailDelivery::query()->where('kind', KnowiiMailKind::Events->value)->sole()->status)->toBe(KnowiiMailDeliveryStatus::Skipped);
});

test('a notification mail of a notification goes to the queue once (#1478)', function () {
    config(['queue.default' => 'database']);
    $ada = User::factory()->create(['email' => 'ada@example.com']);
    $notification = Notification::factory()->create(['user_id' => $ada->id])->id;

    Mail::to($ada)->queue((new TestNotificationMail('Hello', $ada))->forNotification($notification));
    Mail::to($ada)->queue((new TestNotificationMail('Hello', $ada))->forNotification($notification));

    expect(MailDelivery::query()->count())->toBe(1)
        ->and(DB::table('jobs')->where('queue', 'mail')->count())->toBe(1);
});

test('an account deletion removes its delivery log (#1478)', function () {
    $ada = User::factory()->create(['email' => 'ada@example.com']);
    app(SendsMagicLinks::class)->send(['email' => 'ada@example.com']);
    expect(MailDelivery::query()->count())->toBe(1);

    $ada->delete();

    expect(MailDelivery::query()->count())->toBe(0);
});

// The check at the last moment (#1393, ADR 0084)

/**
 * An email that the account got this long ago
 */
function mdGotEmail(User $user, string $ago, KnowiiMailKind $kind = KnowiiMailKind::Events, KnowiiMailDeliveryStatus $status = KnowiiMailDeliveryStatus::Sent): MailDelivery
{
    return MailDelivery::query()->create(['kind' => $kind, 'user_id' => $user->id, 'status' => $status, 'claimed_at' => now()->sub($ago)]);
}

/**
 * What stops a notification email: the code of the reason, what happens to the account, and the group of the email
 *
 * @return array<string, array{string, Closure(User): mixed, 2?: KnowiiNotificationEmailGroup}>
 */
function mdRefusals(): array
{
    $settings = static fn (User $user): NotificationEmailSettingFactory => NotificationEmailSetting::factory()->state(['user_id' => $user->id]);
    $stop = static fn (User $user, KnowiiNotificationEmailGroup $group) => NotificationEmailChoice::query()->create(['user_id' => $user->id, 'group' => $group, 'state' => NotificationEmailChoice::STATE_OFF]);

    return [
        'the address is not verified' => [NotificationMailGate::ADDRESS_NOT_VERIFIED, static fn (User $user) => $user->forceFill(['email_verified_at' => null])->save()],
        'the address is suppressed' => [NotificationMailGate::ADDRESS_SUPPRESSED, static fn (User $user) => EmailSuppression::query()->create(['user_id' => $user->id, 'email' => $user->email, 'reason' => KnowiiEmailSuppressionReason::HardBounce, 'suppressed_at' => now(), 'last_event_at' => now()])],
        'a pause' => [NotificationMailGate::PAUSED, static fn (User $user) => $settings($user)->pausedUntil(now()->addMinute())->create()],
        'the group is off' => [NotificationMailGate::GROUP_OFF, static fn (User $user) => $stop($user, KnowiiNotificationEmailGroup::RepliesAndMentions)],
        'the rhythm is never' => [NotificationMailGate::GROUP_OFF, static fn (User $user) => $settings($user)->rhythm(KnowiiNotificationEmailRhythm::Never)->create()],
        'the quiet hours of the zone of the account' => [NotificationMailGate::QUIET_HOURS, static fn (User $user) => $user->forceFill(['time_zone' => 'Pacific/Auckland'])->save()],
        'the quiet hours, for another group' => [NotificationMailGate::QUIET_HOURS, static fn (User $user) => $settings($user)->quiet('09:00', '11:00')->create(), KnowiiNotificationEmailGroup::ImportantNews],
        'two emails today' => [NotificationMailGate::DAY_FULL, static fn (User $user) => [mdGotEmail($user, '1 hour', KnowiiMailKind::DirectMessages), mdGotEmail($user, '2 hours', KnowiiMailKind::RepliesAndMentions)]],
        'the 7th email of the week' => [NotificationMailGate::WEEK_FULL, static fn (User $user) => array_map(static fn (int $days) => mdGotEmail($user, $days.' days'), range(1, 6))],
        'the 7th email of the week, for another group' => [NotificationMailGate::WEEK_FULL, static fn (User $user) => array_map(static fn (int $days) => mdGotEmail($user, $days.' days', KnowiiMailKind::RepliesAndMentions), range(1, 6)), KnowiiNotificationEmailGroup::ImportantNews],
        'the 8th email of the week, for the summary' => [NotificationMailGate::WEEK_FULL, static fn (User $user) => [mdGotEmail($user, '6 days', KnowiiMailKind::WeeklySummary), ...array_map(static fn (int $days) => mdGotEmail($user, $days.' days'), range(1, 6))], KnowiiNotificationEmailGroup::WeeklySummary],
    ];
}

test('the job of a mail that may not go ends as done before the rate limit, with its row skipped and the reason in the log (#1393)', function (string $reason, Closure $change, KnowiiNotificationEmailGroup $group = KnowiiNotificationEmailGroup::RepliesAndMentions) {
    config(['queue.default' => 'database', 'mail.rate_limit_per_second' => 5]);
    $ada = User::factory()->create(['email' => 'ada@example.com']);
    Mail::to($ada)->queue(new TestNotificationMail('Hello', $ada, $group));
    $row = MailDelivery::query()->sole();
    // The change comes while the mail waits in the queue
    $change($ada);
    Log::spy();

    mdRunWorker();

    expect(mdSent())->toHaveCount(0)
        ->and($row->refresh()->status)->toBe(KnowiiMailDeliveryStatus::Skipped)
        ->and($row->claimed_at)->toBeNull()
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(RateLimiter::attempts(md5('mail'.'mail')))->toBe(0);
    Log::shouldHaveReceived('info')->withArgs(static fn (string $message, array $context = []): bool => ($context['reason'] ?? null) === $reason && ! str_contains((string) json_encode($context), 'example.com'))->once();
})->with(mdRefusals());

test('the send asks again, on fresh data: what changed after the first check stops the mail (#1393)', function (string $reason, Closure $change, KnowiiNotificationEmailGroup $group = KnowiiNotificationEmailGroup::RepliesAndMentions) {
    $ada = User::factory()->create(['email' => 'ada@example.com']);
    $change(User::query()->findOrFail($ada->id));
    Log::spy();

    // sendNow() has no middleware: the claim alone stops it. The mail holds the account as it was before the change
    Mail::to($ada)->sendNow(new TestNotificationMail('Hello', $ada, $group));

    expect(mdSent())->toHaveCount(0)
        ->and(MailDelivery::query()->whereNull('claimed_at')->sole()->status)->toBe(KnowiiMailDeliveryStatus::Skipped);
    Log::shouldHaveReceived('info')->withArgs(static fn (string $message, array $context = []): bool => ($context['reason'] ?? null) === $reason)->once();
})->with(mdRefusals());

test('a mail about a community that the member stopped does not go; one about another community or about several ones goes (#1393)', function () {
    config(['queue.default' => 'database', 'mail.rate_limit_per_second' => 5]);
    [$stopped, $other] = [communityWithMembers(), communityWithMembers()];
    $ada = $stopped['member'];
    $mail = static fn (?Community $about): TestNotificationMail => new TestNotificationMail('Hello', $ada, about: $about);
    Mail::to($ada)->queue($mail($stopped['community']));
    app(StopsCommunityEmail::class)->stop($ada, $stopped['community']);
    // The stop of another member of the other community does not count for this one
    app(StopsCommunityEmail::class)->stop($other['member'], $other['community']);
    Log::spy();

    mdRunWorker();
    expect(mdSent())->toHaveCount(0)
        ->and(RateLimiter::attempts(md5('mail'.'mail')))->toBe(0);
    // The claim alone, without the middleware
    Mail::to($ada)->sendNow($mail($stopped['community']));
    expect(mdSent())->toHaveCount(0)
        ->and(MailDelivery::query()->pluck('status')->all())->toBe([KnowiiMailDeliveryStatus::Skipped, KnowiiMailDeliveryStatus::Skipped]);
    Log::shouldHaveReceived('info')->withArgs(static fn (string $message, array $context = []): bool => ($context['reason'] ?? null) === NotificationMailGate::COMMUNITY_STOPPED)->twice();

    // The stop link names the community of the mail, and none for a mail about several ones
    Mail::to($ada)->sendNow($mail($other['community']));
    Mail::to($ada)->sendNow($mail(null));
    $link = static fn (?Community $about): string => '<'.MailStopLink::for($ada, [KnowiiNotificationEmailGroup::RepliesAndMentions], $about)->address().'>';
    expect(array_map(static fn ($message) => mdHeader($message, 'List-Unsubscribe'), mdSent()))->toBe([$link($other['community']), $link(null)]);
});

test('what does not stop a mail: the emails that do not count, and the edges of the rules (#1393)', function (Closure $change, KnowiiNotificationEmailGroup $group = KnowiiNotificationEmailGroup::RepliesAndMentions) {
    $ada = User::factory()->create(['email' => 'ada@example.com']);
    $change($ada);

    Mail::to($ada)->sendNow(new TestNotificationMail('Hello', $ada, $group));

    expect(mdSent())->toHaveCount(1)
        ->and(MailDelivery::query()->latest('id')->first()?->status)->toBe(KnowiiMailDeliveryStatus::Sent)
        ->and(MailDelivery::query()->latest('id')->first()?->claimed_at?->equalTo(now()))->toBeTrue();
})->with([
    'nothing' => [static fn (User $user) => null],
    'the pause is over' => [static fn (User $user) => NotificationEmailSetting::factory()->pausedUntil(now())->create(['user_id' => $user->id])],
    'another group is off' => [static fn (User $user) => NotificationEmailChoice::query()->create(['user_id' => $user->id, 'group' => KnowiiNotificationEmailGroup::Events, 'state' => NotificationEmailChoice::STATE_OFF])],
    'never, for a group with a moment of its own' => [static fn (User $user) => NotificationEmailSetting::factory()->rhythm(KnowiiNotificationEmailRhythm::Never)->create(['user_id' => $user->id]), KnowiiNotificationEmailGroup::Events],
    'one email today and one yesterday' => [static fn (User $user) => [mdGotEmail($user, '1 hour', KnowiiMailKind::DirectMessages), mdGotEmail($user, '20 hours', KnowiiMailKind::DirectMessages)]],
    'two emails by the rhythm today, for another group' => [static fn (User $user) => [mdGotEmail($user, '1 hour', KnowiiMailKind::DirectMessages), mdGotEmail($user, '2 hours', KnowiiMailKind::DirectMessages)], KnowiiNotificationEmailGroup::Events],
    'two other emails today' => [static fn (User $user) => [mdGotEmail($user, '1 hour'), mdGotEmail($user, '2 hours', KnowiiMailKind::WeeklySummary)]],
    'the 6th email of the week' => [static fn (User $user) => array_map(static fn (int $days) => mdGotEmail($user, $days.' days'), range(1, 5))],
    'a summary does not take a place of the 6 others' => [static fn (User $user) => [mdGotEmail($user, '6 days', KnowiiMailKind::WeeklySummary), ...array_map(static fn (int $days) => mdGotEmail($user, $days.' days'), range(1, 5))]],
    'the place that is kept for the summary' => [static fn (User $user) => array_map(static fn (int $days) => mdGotEmail($user, $days.' days'), range(1, 6)), KnowiiNotificationEmailGroup::WeeklySummary],
    'an email of 7 days ago' => [static fn (User $user) => array_map(static fn (int $days) => mdGotEmail($user, $days.' days'), range(2, 7))],
    'emails that did not go' => [static fn (User $user) => array_map(static fn (KnowiiMailDeliveryStatus $status) => [mdGotEmail($user, '1 hour', KnowiiMailKind::DirectMessages, $status), mdGotEmail($user, '1 hour', KnowiiMailKind::DirectMessages, $status)], [KnowiiMailDeliveryStatus::Failed, KnowiiMailDeliveryStatus::Held, KnowiiMailDeliveryStatus::Skipped, KnowiiMailDeliveryStatus::Queued])],
    'the mail of the account' => [static fn (User $user) => array_map(static fn (int $hours) => mdGotEmail($user, $hours.' hours', KnowiiMailKind::AskedFor), range(1, 9))],
    'the emails of another account' => [static function (User $user): void {
        $other = User::factory()->create();
        array_map(static fn (int $hours) => mdGotEmail($other, $hours.' hours', KnowiiMailKind::DirectMessages), range(1, 7));
    }],
]);

test('an email that is on its way, or whose answer is lost, counts as an email that went (#1393)', function (KnowiiMailDeliveryStatus $status) {
    $ada = User::factory()->create(['email' => 'ada@example.com']);
    mdGotEmail($ada, '1 hour', KnowiiMailKind::DirectMessages, $status);
    mdGotEmail($ada, '2 hours', KnowiiMailKind::DirectMessages, $status);

    Mail::to($ada)->sendNow(new TestNotificationMail('Hello', $ada));

    expect(mdSent())->toHaveCount(0);
})->with([KnowiiMailDeliveryStatus::Sending, KnowiiMailDeliveryStatus::Unsure]);

test('a mail of two groups: one kind and one stop link whatever their order, and one group that is off stops it (#1393)', function () {
    $ada = User::factory()->create(['email' => 'ada@example.com']);
    [$replies, $messages] = [KnowiiNotificationEmailGroup::RepliesAndMentions, KnowiiNotificationEmailGroup::DirectMessages];

    Mail::to($ada)->sendNow(new TestNotificationMail('Both', $ada, $messages, $replies));

    expect(MailDelivery::query()->sole()->kind)->toBe(KnowiiMailKind::RepliesAndMentions)
        ->and(mdHeader(mdSent()[0], 'List-Unsubscribe'))->toBe('<'.MailStopLink::for($ada, [$replies, $messages])->address().'>')
        ->and(MailStopLink::for($ada, [$messages, $replies])->address())->toBe(MailStopLink::for($ada, [$replies, $messages])->address())
        ->and(MailStopLink::for($ada, [$messages, $replies])->address())->not->toBe(MailStopLink::for($ada, [$replies])->address());

    NotificationEmailChoice::query()->create(['user_id' => $ada->id, 'group' => $messages, 'state' => NotificationEmailChoice::STATE_OFF]);
    Mail::to($ada)->sendNow(new TestNotificationMail('Both again', $ada, $replies, $messages));
    expect(mdSent())->toHaveCount(1);
});

test('a notification mail goes to the address that the account has at the send, and to nobody else (#1393)', function () {
    config(['queue.default' => 'database']);
    $ada = User::factory()->create(['email' => 'ada@example.com']);
    Mail::to($ada)->cc('carol@example.com')->bcc('bob@example.com')->queue(new TestNotificationMail('Hello', $ada));
    $ada->forceFill(['email' => 'ada.new@example.com'])->save();

    mdRunWorker();

    $message = mdSent()[0];
    expect(mdHeader($message, 'To'))->toBe('ada.new@example.com')
        ->and($message->getCc())->toBe([])
        ->and($message->getBcc())->toBe([]);

    // The address comes from the row that the claim reads, not from the account that the job holds
    $stale = User::query()->findOrFail($ada->id);
    $ada->forceFill(['email' => 'ada.last@example.com'])->save();
    Mail::to($stale)->sendNow(new TestNotificationMail('Again', $stale));
    expect(mdHeader(mdSent()[1], 'To'))->toBe('ada.last@example.com');
});

test('a mail that went before says so in the log, and changes nothing (#1393)', function () {
    $ada = User::factory()->create(['email' => 'ada@example.com']);
    $mail = new TestNotificationMail('Hello', $ada);
    Mail::to($ada)->sendNow($mail);
    NotificationEmailSetting::factory()->pausedUntil(now()->addDay())->create(['user_id' => $ada->id]);
    Log::spy();

    $mail->send(Mail::mailer());

    expect(mdSent())->toHaveCount(1)
        ->and(MailDelivery::query()->sole()->status)->toBe(KnowiiMailDeliveryStatus::Sent);
    Log::shouldHaveReceived('info')->withArgs(static fn (string $message): bool => str_contains($message, 'claimed before'))->once();
});

test('the account is closed while its mail waits: the job ends as done, and nothing is sent (#1393)', function () {
    config(['queue.default' => 'database']);
    $ada = User::factory()->create(['email' => 'ada@example.com']);
    $mail = new TestNotificationMail('Hello', $ada);
    Mail::to($ada)->queue($mail);
    $ada->delete();

    mdRunWorker();

    expect(mdSent())->toHaveCount(0)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(MailDelivery::query()->count())->toBe(0);

    // The same when the account goes between the start of the job and the claim
    $mail->send(Mail::mailer());
    expect(mdSent())->toHaveCount(0);
});

test('a mail that a run claimed before stays claimed when a second run may not send it (#1393)', function () {
    config(['queue.default' => 'database']);
    $ada = User::factory()->create(['email' => 'ada@example.com']);
    Mail::to($ada)->queue(new TestNotificationMail('Hello', $ada));
    // The worker stopped after the claim, and the member paused the email
    MailDelivery::query()->update(['status' => KnowiiMailDeliveryStatus::Sending->value, 'claimed_at' => now()]);
    NotificationEmailSetting::factory()->pausedUntil(now()->addDay())->create(['user_id' => $ada->id]);

    mdRunWorker();

    expect(mdSent())->toHaveCount(0)
        ->and(MailDelivery::query()->sole()->status)->toBe(KnowiiMailDeliveryStatus::Sending);
});

test('two sends of one account at the same moment: the second one waits for the first one, then counts it (#1393)', function () {
    config(['database.connections.second' => config('database.connections.'.config()->string('database.default'))]);

    withoutTestTransaction(function (): void {
        try {
            $ada = User::factory()->create(['email' => 'ada@example.com']);
            mdGotEmail($ada, '1 hour', KnowiiMailKind::DirectMessages);
            $second = new TestNotificationMail('Second', $ada);
            $first = DB::getDefaultConnection();
            DB::connection('second')->statement("SET lock_timeout = '200ms'");

            // The second worker comes when the first one has checked everything and writes its claim
            $answers = [];
            DB::connection($first)->beforeExecuting(function (string $query) use (&$answers, $second): void {
                if ($answers === [] && str_starts_with($query, 'update "mail_deliveries"')) {
                    $answers[] = 'started';
                    DB::usingConnection('second', function () use (&$answers, $second): void {
                        try {
                            $second->send(Mail::mailer());
                            $answers[] = 'sent';
                        } catch (QueryException $exception) {
                            // 55P03: the lock of the account is taken
                            $answers[] = $exception->getCode();
                        }
                    });
                }
            });
            Mail::to($ada)->sendNow(new TestNotificationMail('First', $ada));
            expect($answers)->toBe(['started', '55P03'])
                ->and(mdSent())->toHaveCount(1);

            $second->send(Mail::mailer());
            expect(mdSent())->toHaveCount(1)
                ->and(MailDelivery::query()->latest('id')->first()?->status)->toBe(KnowiiMailDeliveryStatus::Skipped);
        } finally {
            DB::table('mail_usage_months')->delete();
            DB::purge('second');
        }
    });
});
