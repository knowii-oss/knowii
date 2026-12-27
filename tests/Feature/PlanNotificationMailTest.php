<?php

use App\Actions\Notifications\PlanNotificationMail;
use App\Contracts\Notifications\PlansNotificationMail;
use App\Enums\KnowiiEmailSuppressionReason;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationEmailRhythm;
use App\Mail\NeedsYou;
use App\Models\Comment;
use App\Models\EmailSuppression;
use App\Models\MailDelivery;
use App\Models\MailDeliveryItem;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\NotificationEmailChoice;
use App\Models\NotificationEmailCommunityStop;
use App\Models\NotificationEmailSetting;
use App\Models\NotificationMailWait;
use App\Models\User;
use App\Support\NotificationMailWaits;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/*
 * The planner of the notification emails (#1393, ADR 0084): which accounts get an email now, and when it looks at the others
 * again. The moments themselves are tested in the tests of NotificationMailRhythm and of NotificationMailBudget.
 */

beforeEach(function () {
    Carbon::setTestNow(CarbonImmutable::parse('2026-11-24T10:00:00Z'));
    config(['queue.default' => 'database', 'mail.queue' => 'mail', 'mail.rate_limit_per_second' => 5]);
});

afterEach(function () {
    Carbon::setTestNow();
});

/** @return array{queued: int, moved: int, ended: int, failed: int} */
function pnmPlan(): array
{
    return app(PlansNotificationMail::class)->plan();
}

function pnmReader(array $comment = []): User
{
    $reader = User::factory()->withUserProfile()->create();
    waitingReply($reader, comment: $comment);

    return $reader;
}

function pnmDue(User $user): ?string
{
    return NotificationMailWait::query()->where('user_id', $user->id)->first()?->due_at->toIso8601ZuluString();
}

function pnmSent(User $user, string $claimedAt): MailDelivery
{
    return MailDelivery::query()->create(['kind' => KnowiiMailKind::RepliesAndMentions, 'user_id' => $user->id, 'status' => KnowiiMailDeliveryStatus::Sent, 'claimed_at' => $claimedAt]);
}

test('an account whose moment came gets one email, and its row moves to the next slot (#1393)', function () {
    $ada = pnmReader();

    expect(pnmPlan())->toBe(['queued' => 1, 'moved' => 0, 'ended' => 0, 'failed' => 0])
        ->and(DB::table('jobs')->where('queue', 'mail')->count())->toBe(1)
        ->and(MailDelivery::query()->sole()->status)->toBe(KnowiiMailDeliveryStatus::Queued)
        ->and(pnmDue($ada))->toBe('2026-11-24T17:00:00Z')
        // The next minute, and a second server at the same time
        ->and(pnmPlan()['queued'])->toBe(0);
});

test('a burst inside 10 minutes makes one email, 10 minutes after the first reply (#1393)', function () {
    $ada = pnmReader(['created_at' => now()]);
    expect(pnmPlan()['moved'])->toBe(1)->and(pnmDue($ada))->toBe('2026-11-24T10:10:00Z');

    foreach ([2, 5, 9] as $minutes) {
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-24T10:00:00Z')->addMinutes($minutes));
        Comment::factory()->onPost(Comment::query()->firstOrFail()->post)->create();
        NotificationMailWaits::add($ada->id);
        expect(pnmPlan())->toBe(['queued' => 0, 'moved' => 1, 'ended' => 0, 'failed' => 0])
            ->and(pnmDue($ada))->toBe('2026-11-24T10:10:00Z');
    }

    Carbon::setTestNow(CarbonImmutable::parse('2026-11-24T10:10:00Z'));
    expect(pnmPlan()['queued'])->toBe(1)->and(pnmPlan()['queued'])->toBe(0);
});

test('a reply goes 10 minutes after it came, also when the row waited for a later slot without an email (#1393)', function (string $came, string $goes, Closure $before) {
    config(['mail.default' => 'array', 'mail.rate_limit_per_second' => 0]);
    $ada = pnmReader();
    $before($ada);

    Carbon::setTestNow($came);
    waitingReply($ada, comment: ['created_at' => now()]);
    expect(pnmPlan()['queued'])->toBeLessThanOrEqual(1);
    $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--memory' => 0, '--queue' => 'mail', '--sleep' => 0]);

    expect(pnmDue($ada))->toBe($goes)
        ->and(MailDelivery::query()->where('status', KnowiiMailDeliveryStatus::Sent)->where('claimed_at', '>', now()->subMinutes(5))->count())->toBe(0);
    Carbon::setTestNow($goes);
    expect(pnmPlan()['queued'])->toBe(1);
})->with([
    'the first reply is of a community that is stopped' => ['2026-11-24T10:05:00Z', '2026-11-24T10:15:00Z', function (User $ada): void {
        NotificationEmailCommunityStop::query()->create(['user_id' => $ada->id, 'community_id' => Comment::query()->sole()->community_id]);
        expect(pnmPlan()['moved'])->toBe(1)->and(pnmDue($ada))->toBe('2026-11-24T17:00:00Z');
    }],
    'the first reply was under a report at the send' => ['2026-11-24T10:05:00Z', '2026-11-24T10:15:00Z', function (User $ada): void {
        $reply = Comment::query()->sole();
        ModerationCase::factory()->onPost($reply->post)->create(['item_kind' => 'comment', 'post_id' => null, 'comment_id' => $reply->id, 'item_cuid' => $reply->cuid]);
        expect(pnmPlan()['queued'])->toBe(1);
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'mail', '--sleep' => 0]);
        expect(MailDelivery::query()->sole()->status)->toBe(KnowiiMailDeliveryStatus::Skipped)->and(pnmDue($ada))->toBe('2026-11-24T17:00:00Z');
    }],
    'the email of yesterday went late, without quiet hours' => ['2026-11-25T00:05:00Z', '2026-11-25T00:15:00Z', function (User $ada): void {
        NotificationEmailSetting::factory()->withoutQuietHours()->create(['user_id' => $ada->id]);
        Comment::query()->update(['created_at' => '2026-11-24 22:49:00']);
        Notification::query()->update(['unseen_since' => '2026-11-24 22:49:00']);
        Carbon::setTestNow('2026-11-24T23:00:00Z');
        expect(pnmPlan()['queued'])->toBe(1);
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'mail', '--sleep' => 0]);
        expect(pnmDue($ada))->toBe('2026-11-25T08:00:00Z');
    }],
]);

test('a reply that comes while the email is in the queue makes no second email (#1393)', function () {
    config(['mail.default' => 'array', 'mail.rate_limit_per_second' => 0]);
    $ada = pnmReader();
    expect(pnmPlan()['queued'])->toBe(1);
    waitingReply($ada, comment: ['created_at' => now()]);
    pnmPlan();

    $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--memory' => 0, '--queue' => 'mail', '--sleep' => 0]);

    expect(MailDelivery::query()->where('status', KnowiiMailDeliveryStatus::Sent)->count())->toBe(1)
        ->and(pnmDue($ada))->toBe('2026-11-24T17:00:00Z')
        ->and(pnmPlan()['queued'])->toBe(0);
});

test('nothing waits any more: the row goes, and a new line makes a new one that is due now (#1393)', function (Closure $change) {
    $ada = pnmReader();
    $change($ada);

    expect(pnmPlan())->toBe(['queued' => 0, 'moved' => 0, 'ended' => 1, 'failed' => 0])
        ->and(NotificationMailWait::query()->count())->toBe(0);

    NotificationMailWaits::add($ada->id);
    expect(pnmDue($ada))->toBe('2026-11-24T10:00:00Z');
})->with([
    'the line is seen' => [fn () => Notification::query()->update(['seen_at' => now()])],
    'the reply is a day old' => [function () {
        Comment::query()->update(['created_at' => now()->subHours(24)]);
        Notification::query()->update(['unseen_since' => now()->subHours(24)]);
    }],
    'an email carried it' => [function (User $ada) {
        $delivery = pnmSent($ada, '2026-11-24T09:59:00Z');
        MailDeliveryItem::query()->create(['mail_delivery_id' => $delivery->id, 'notification_id' => Notification::query()->sole()->id, 'through_item_id' => Comment::query()->max('id')]);
    }],
]);

test('the email waits for the moment of the account (#1393)', function (string $due, Closure $change) {
    $ada = pnmReader();
    $change($ada);

    expect(pnmPlan())->toBe(['queued' => 0, 'moved' => 1, 'ended' => 0, 'failed' => 0])
        ->and(pnmDue($ada))->toBe($due)
        ->and(DB::table('jobs')->where('queue', 'mail')->count())->toBe(0);
})->with([
    'twice a day' => ['2026-11-24T17:00:00Z', fn (User $ada) => NotificationEmailSetting::factory()->rhythm(KnowiiNotificationEmailRhythm::TwiceADay)->create(['user_id' => $ada->id])],
    'an email went today' => ['2026-11-24T17:00:00Z', fn (User $ada) => pnmSent($ada, '2026-11-24T09:00:00Z')],
    'two emails went today' => ['2026-11-25T08:00:00Z', fn (User $ada) => [pnmSent($ada, '2026-11-24T08:00:00Z'), pnmSent($ada, '2026-11-24T09:00:00Z')]],
    'the quiet hours of the zone' => ['2026-11-24T23:00:00Z', fn (User $ada) => $ada->forceFill(['time_zone' => 'Asia/Tokyo'])->save() && Carbon::setTestNow('2026-11-24T14:00:00Z') === null && Comment::query()->update(['created_at' => now()->subHour()])],
    'a pause' => ['2026-11-25T06:00:00Z', fn (User $ada) => NotificationEmailSetting::factory()->withoutQuietHours()->pausedUntil(CarbonImmutable::parse('2026-11-25T06:00:00Z'))->create(['user_id' => $ada->id])],
    'the budget of the week, then the quiet hours' => ['2026-11-25T08:00:00Z', fn (User $ada) => array_map(fn (int $day) => pnmSent($ada, "2026-11-{$day}T05:00:00Z"), range(18, 23))],
    // Nothing gives these a moment: the next slot looks again, and a change wakes the row
    'the group is off' => ['2026-11-24T17:00:00Z', fn (User $ada) => NotificationEmailChoice::query()->create(['user_id' => $ada->id, 'group' => KnowiiNotificationEmailGroup::RepliesAndMentions, 'state' => NotificationEmailChoice::STATE_OFF])],
    'the community is stopped' => ['2026-11-24T17:00:00Z', fn (User $ada) => NotificationEmailCommunityStop::query()->create(['user_id' => $ada->id, 'community_id' => Comment::query()->sole()->community_id])],
    'the rhythm is never' => ['2026-11-24T17:00:00Z', fn (User $ada) => NotificationEmailSetting::factory()->rhythm(KnowiiNotificationEmailRhythm::Never)->create(['user_id' => $ada->id])],
    'the address is not verified' => ['2026-11-24T17:00:00Z', fn (User $ada) => $ada->forceFill(['email_verified_at' => null])->save()],
    'the address is suppressed' => ['2026-11-24T17:00:00Z', fn (User $ada) => EmailSuppression::query()->create(['user_id' => $ada->id, 'email' => mb_strtolower($ada->email), 'reason' => KnowiiEmailSuppressionReason::HardBounce, 'suppressed_at' => now(), 'last_event_at' => now()])],
]);

test('the emails of a run are spread over the rate of the provider (#1393)', function () {
    foreach (range(1, 7) as $ignored) {
        pnmReader();
    }
    config(['mail.rate_limit_per_second' => 3]);

    expect(pnmPlan()['queued'])->toBe(7);

    $delays = DB::table('jobs')->where('queue', 'mail')->orderBy('id')->pluck('available_at')->map(fn ($at) => (int) $at - now()->getTimestamp())->all();
    expect($delays)->toBe([0, 0, 0, 1, 1, 1, 2]);
});

test('one account whose email cannot be queued does not stop the others (#1393)', function () {
    [$ada, $ben] = [pnmReader(), pnmReader()];
    $mails = app(MailFactory::class);
    Mail::shouldReceive('to')->andReturnUsing(function (User $user) use ($ada, $mails) {
        throw_if($user->is($ada), new RuntimeException('No'));

        return $mails->to($user);
    });

    expect(pnmPlan())->toBe(['queued' => 1, 'moved' => 0, 'ended' => 0, 'failed' => 1])
        ->and(MailDelivery::query()->sole()->user_id)->toBe($ben->id)
        ->and(pnmDue($ada))->toBe('2026-11-24T17:00:00Z');
});

test('a run takes the accounts after the first chunk too (#1393)', function () {
    $user = User::factory()->make()->getAttributes();
    $stamps = ['created_at' => now(), 'updated_at' => now()];
    DB::table('users')->insert(array_map(static fn (int $n): array => [...$user, 'cuid' => 'chunk'.$n, 'email' => "chunk{$n}@example.com", 'username' => "chunk{$n}", ...$stamps], range(1, PlanNotificationMail::CHUNK + 1)));
    DB::table('notification_mail_waits')->insert(DB::table('users')->where('email', 'like', 'chunk%')->pluck('id')->map(static fn ($id): array => ['cuid' => 'wait'.$id, 'user_id' => $id, 'due_at' => now(), ...$stamps])->all());

    expect(pnmPlan()['ended'])->toBe(PlanNotificationMail::CHUNK + 1)->and(NotificationMailWait::query()->count())->toBe(0);
});

test('the queries of a chunk do not depend on the number of accounts, and a run with nothing due makes one (#1393)', function () {
    Mail::fake();
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        pnmPlan();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    expect($count())->toBe(1);

    pnmReader();
    $one = $count();
    foreach (range(1, 6) as $ignored) {
        pnmReader();
    }
    // One of each decision: later, gone, now
    pnmSent(User::query()->findOrFail(NotificationMailWait::query()->max('user_id')), '2026-11-24T09:00:00Z');
    $many = $count();

    expect($many)->toBeLessThanOrEqual(12)->and($many - $one)->toBeLessThanOrEqual(1);
    Mail::assertQueued(NeedsYou::class, 6);
});

test('notifications:mail runs every minute, on one server, without overlapping, and prints numbers only (#1393)', function () {
    $events = collect(app(Schedule::class)->events())->filter(static fn (ScheduledEvent $event): bool => Str::contains((string) $event->command, 'notifications:mail'));
    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('* * * * *')
        ->and($events->first()->withoutOverlapping)->toBeTrue()
        ->and($events->first()->onOneServer)->toBeTrue();

    pnmReader();
    $this->artisan('notifications:mail')->expectsOutput('Notification emails queued: 1, later: 0, nothing waits: 0, failed: 0')->assertSuccessful();
});

test('two planners at the same moment queue one email, and a line that comes while its row goes waits for the planner (#1393)', function () {
    config(['database.connections.second' => config('database.connections.'.config()->string('database.default'))]);
    withoutTestTransaction(function (): void {
        try {
            DB::connection('second')->statement("SET lock_timeout = '200ms'");
            $during = static function (string $start, Closure $work): ArrayObject {
                $answers = new ArrayObject;
                DB::connection()->beforeExecuting(static function (string $query) use ($answers, $start, $work): void {
                    if (count($answers) === 0 && str_starts_with($query, $start)) {
                        $answers->append('started');
                        DB::usingConnection('second', static function () use ($answers, $work): void {
                            try {
                                $answers->append($work());
                            } catch (QueryException $exception) {
                                $answers->append($exception->getCode());
                            }
                        });
                    }
                });

                return $answers;
            };
            $ada = pnmReader();

            // The second one skips the row: it waits for nothing
            $answers = $during('update notification_mail_waits', static fn (): int => pnmPlan()['queued']);
            expect(pnmPlan()['queued'])->toBe(1)
                ->and($answers->getArrayCopy())->toBe(['started', 0])
                ->and(DB::table('jobs')->where('queue', 'mail')->count())->toBe(1);

            Notification::query()->update(['seen_at' => now()]);
            NotificationMailWaits::wake($ada);
            // 55P03: the insert of the line waits for the end of the planner
            $answers = $during('delete from "notification_mail_waits"', static fn () => NotificationMailWaits::add($ada->id));
            expect(pnmPlan()['ended'])->toBe(1)
                ->and($answers->getArrayCopy())->toBe(['started', '55P03']);
            NotificationMailWaits::add($ada->id);
            expect(NotificationMailWait::query()->count())->toBe(1);
        } finally {
            DB::table('jobs')->delete();
            DB::purge('second');
        }
    });
});
