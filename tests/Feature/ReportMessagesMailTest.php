<?php

use App\Constants;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\Mail\ChecksMailBudgets;
use App\Contracts\Notifications\Notifies;
use App\Contracts\Reports\DecidesModerationCases;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiEmailSuppressionReason;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Mail\ContentDecision;
use App\Mail\MagicLink;
use App\Mail\ReportHandled;
use App\Models\EmailSuppression;
use App\Models\MailDelivery;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\NotificationEmailChoice;
use App\Models\Post;
use App\Models\Report;
use App\Models\Space;
use App\Models\User;
use App\Support\MailKinds;
use App\Support\ModerationStatement;
use App\Support\NotificationMailHistory;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Tests\Fixtures\Mail\RefusingTransport;

/*
 * The emails about a decision on a report (#1480, ADR 0081, ADR 0054): their words, who gets them, when they do not go, and
 * the room that they leave to the sign-in links. The lines are in ReportMessagesTest.
 */

beforeEach(function () {
    Carbon\Carbon::setTestNow(CarbonImmutable::parse('2026-12-24T23:30:00Z'));
    config()->set(['mail.default' => 'array', 'mail.queue' => 'mail', 'mail.rate_limit_per_second' => 0, 'queue.default' => 'database', 'legal.contact_email' => 'operator@example.com']);
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['name' => 'Notes']);
    $this->space = Space::factory()->create(['community_id' => $this->community->id]);
    $this->author = $this->c['member'];
    $this->author->update(['name' => 'Aurelia Authorname', 'username' => 'aurelia-u', 'email' => 'aurelia@example.com']);
    $this->reporter = User::factory()->withUserProfile()->create(['name' => 'Rupert Reportername', 'username' => 'rupert-u', 'email' => 'rupert@example.com']);
    $this->community->users()->attach($this->reporter, ['role' => KnowiiCommunityMemberRole::Member]);
});

afterEach(function () {
    Carbon\Carbon::setTestNow();
});

/**
 * @param  array<string, mixed>  $state
 */
function rmmCase(array $post = [], array $state = []): ModerationCase
{
    $item = Post::factory()->inSpace(test()->space)->create(['author_id' => test()->author->id, 'title' => 'Qxtitle offer', 'body' => 'Qxbody words', ...$post]);
    $case = ModerationCase::factory()->onPost($item)->create($state);
    Report::factory()->on($case)->by(test()->reporter)->create();

    return $case;
}

/**
 * @param  array<string, mixed>  $body
 */
function rmmDecide(ModerationCase $case, array $body = ['content_action' => 'removed', 'ground' => 'policy_spam', 'note' => 'Qxnote for the author']): ModerationCase
{
    return app(DecidesModerationCases::class)->decide(test()->c['owner'], $case->community, $case, $body);
}

/**
 * Runs what waits in the queues: the lines, then the emails
 */
function rmmWork(): void
{
    foreach (['notifications', 'mail'] as $queue) {
        Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--queue' => $queue, '--sleep' => 0, '--tries' => 3]);
    }
}

/**
 * @return array<string, Email> the sent mails, by address
 */
function rmmSent(): array
{
    $transport = Mail::mailer('array')->getSymfonyTransport();
    $sent = [];
    foreach ($transport instanceof ArrayTransport ? $transport->messages() : [] as $message) {
        $email = $message->getOriginalMessage();
        if ($email instanceof Email) {
            expect($email->getTo())->toHaveCount(1)->and($email->getCc())->toBe([])->and($email->getBcc())->toBe([]);
            $sent[$email->getTo()[0]->getAddress()] = $email;
        }
    }
    ksort($sent);

    return $sent;
}

/**
 * The lines of the text part that are not empty
 *
 * @return list<string>
 */
function rmmText(Email $email): array
{
    return array_values(array_filter(array_map('trim', explode("\n", (string) $email->getTextBody())), static fn (string $line): bool => $line !== ''));
}

/**
 * @return list<string>
 */
function rmmRows(): array
{
    return array_values(MailDelivery::query()->orderBy('id')->get()->map(static fn (MailDelivery $row): string => $row->status->value)->all());
}

// The words

test('the email of the author is the whole statement, with the note, and no copy (#1480)', function () {
    $this->author->forceFill(['time_zone' => 'Europe/Brussels'])->save();
    $case = rmmDecide(rmmCase());
    rmmWork();

    $email = rmmSent()['aurelia@example.com'];
    $url = route('user-reports.index', ['decision' => $case->cuid, 'view' => 'decisions']).'#decision-'.$case->cuid;
    expect($email->getSubject())->toBe('Your post in Notes was removed')
        ->and(implode("\n", rmmText($email)))->toContain(implode("\n", [
            // 00:30 of the next day in the zone of the reader
            'On December 25, 2026, the team of Notes removed your post "Qxtitle offer".',
            'It breaks: Spam.',
            'Note of the team: Qxnote for the author',
            'This started with a report of a member. A person of the team decided. No automated tool was used.',
            'Your post is removed everywhere on the platform, for good.',
            'If you think this is wrong, write to operator@example.com within six months. If the team was wrong, you can post your text again from its copy in "Your reports". You can also go to a court.',
        ]))
        ->and((string) $email->getTextBody())->toContain('See the decision: '.$url)
        ->toContain('You got this email because the team of Notes decided about your content or your membership.');
    foreach ([(string) $email->getTextBody(), (string) $email->getHtmlBody(), (string) $email->getSubject()] as $part) {
        expect($part)->not->toContain('Qxbody')->not->toContain('Rupert')->not->toContain('rupert')->not->toContain($this->reporter->cuid)
            ->not->toContain($this->c['owner']->name)->not->toContain($this->c['owner']->cuid);
    }
});

test('the email of the reporter gives the result and how to contest, and nothing about the item or its author (#1480)', function () {
    $case = rmmDecide(rmmCase());
    rmmWork();

    $email = rmmSent()['rupert@example.com'];
    $report = Report::query()->sole();
    expect($email->getSubject())->toBe('Your report in Notes was handled')
        ->and(implode("\n", rmmText($email)))->toContain(implode("\n", [
            'On December 24, 2026, you reported a post in Notes.',
            'Result: Removed.',
            'A person of the team decided. No automated tool was used. If you think this is wrong, write to operator@example.com within six months. You can also go to a court.',
        ]))
        ->and((string) $email->getTextBody())->toContain('See your report: '.route('user-reports.index', ['report' => $report->cuid]).'#report-'.$report->cuid)
        ->toContain('You got this email because you sent a report.');
    foreach ([(string) $email->getTextBody(), (string) $email->getHtmlBody(), (string) $email->getSubject()] as $part) {
        expect($part)->not->toContain('Qx')->not->toContain('Aurelia')->not->toContain('aurelia')->not->toContain('Spam')->not->toContain($case->cuid)
            ->not->toContain($this->author->cuid)->not->toContain($this->c['owner']->cuid);
    }
});

test('the first sentence quotes the title, else the first words, else the picture; the removal of only the member quotes nothing (#1480)', function (array $state, array $post, string $first) {
    $case = rmmCase($post, $state);
    rmmDecide($case, $state['decision'] ?? ['content_action' => 'removed', 'ground' => 'policy_spam']);
    rmmWork();

    expect(rmmText(rmmSent()['aurelia@example.com']))->toContain($first);
})->with([
    'the title' => [[], [], 'On December 24, 2026, the team of Notes removed your post "Qxtitle offer".'],
    'the first words' => [['content_title' => null, 'content_copy' => 'Buy **now**'], [], 'On December 24, 2026, the team of Notes removed your post "Buy now".'],
    'a picture alone' => [['content_title' => null, 'content_copy' => '![A red car](https://example.com/a.png)'], [], 'On December 24, 2026, the team of Notes removed your post "Picture: A red car".'],
]);

test('the removal of only the member: the subject, the effect, and no word of the content (#1480)', function () {
    rmmDecide(rmmCase(), ['content_action' => 'kept', 'remove_member' => true, 'ground' => 'community_rules', 'note' => 'Rule 3']);
    rmmWork();

    $email = rmmSent()['aurelia@example.com'];
    expect($email->getSubject())->toBe('You were removed from Notes')
        ->and(rmmText($email))->toContain('On December 24, 2026, the team of Notes removed you from Notes.')
        ->toContain('The removal stops you from joining the community again by yourself, until the team lets you back.')
        ->and((string) $email->getTextBody())->not->toContain('Qxtitle')->not->toContain('Qxbody');
});

test('a value of a person is text in both parts of both emails (#1480)', function () {
    $this->community->update(['name' => '<b>Notes</b> [x](https://evil.example)']);
    rmmDecide(rmmCase(['title' => '# <i>Hi</i>']), ['content_action' => 'removed', 'ground' => 'policy_spam', 'note' => '**bold** <script>alert(1)</script>']);
    rmmWork();

    foreach (rmmSent() as $email) {
        $html = (string) $email->getHtmlBody();
        expect($html)->not->toContain('href="https://evil.example"')->not->toContain('<script>')->not->toContain('<i>Hi</i>')->not->toContain('<strong>bold')
            ->and($email->getSubject())->toContain('<b>Notes</b> [x](https://evil.example)');
    }
    expect((string) rmmSent()['aurelia@example.com']->getTextBody())->toContain('Note of the team: **bold** <script>alert(1)</script>');
});

// Who gets it

test('a removed member and a member who left the private community get their email; nobody else does (#1480)', function () {
    app(LeavesCommunities::class)->leave($this->reporter, $this->community);
    rmmDecide(rmmCase(), ['content_action' => 'removed', 'remove_member' => true, 'ground' => 'policy_spam']);
    rmmWork();

    expect(array_keys(rmmSent()))->toBe(['aurelia@example.com', 'rupert@example.com'])
        ->and($this->community->users()->whereKey([$this->author->id, $this->reporter->id])->count())->toBe(0);
});

test('it goes at once, whatever the member chose about the notification emails (#1480)', function () {
    // Quiet hours, a pause, every group off
    foreach ([$this->author, $this->reporter] as $user) {
        $user->forceFill(['time_zone' => 'UTC'])->save();
        foreach (KnowiiNotificationEmailGroup::cases() as $group) {
            NotificationEmailChoice::query()->create(['user_id' => $user->id, 'group' => $group, 'state' => NotificationEmailChoice::STATE_OFF]);
        }
        DB::table('notification_email_settings')->updateOrInsert(['user_id' => $user->id], ['cuid' => 'settingsfortests'.str_pad((string) $user->id, 8, '0', STR_PAD_LEFT), 'paused_until' => now()->addMonth(), 'created_at' => now(), 'updated_at' => now()]);
    }
    rmmDecide(rmmCase());
    rmmWork();

    expect(rmmSent())->toHaveCount(2);
    foreach (rmmSent() as $email) {
        expect($email->getHeaders()->has('List-Unsubscribe'))->toBeFalse()->and((string) $email->getTextBody())->not->toContain('/stop');
    }
    // Account mail: no place in the two emails a day and in the week of the notification emails
    $history = NotificationMailHistory::of($this->author->id, CarbonImmutable::now());
    expect(MailDelivery::query()->pluck('kind')->unique()->all())->toBe([KnowiiMailKind::Account])
        ->and($history)->toEqual(new NotificationMailHistory);
});

test('an address that is suppressed or not verified gets no email, and the line stays (#1480)', function () {
    EmailSuppression::query()->create(['user_id' => $this->author->id, 'email' => 'aurelia@example.com', 'reason' => KnowiiEmailSuppressionReason::HardBounce, 'suppressed_at' => now(), 'last_event_at' => now()]);
    $this->reporter->forceFill(['email_verified_at' => null])->save();
    rmmDecide(rmmCase());
    rmmWork();

    expect(rmmSent())->toBe([])->and(MailDelivery::query()->count())->toBe(0)->and(Notification::query()->count())->toBe(2);
});

test('the send reads the account again: a suppressed address, another address, a report that no longer stands, a closed account (#1480)', function () {
    $case = rmmCase();
    $second = Report::factory()->on($case)->by($this->c['admin'])->create();
    Report::factory()->on($case)->by($this->c['moderator'])->create();
    rmmDecide($case);
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'notifications', '--sleep' => 0]);
    expect(rmmRows())->toBe(['queued', 'queued', 'queued', 'queued']);

    EmailSuppression::query()->create(['user_id' => $this->author->id, 'email' => 'aurelia@example.com', 'reason' => KnowiiEmailSuppressionReason::HardBounce, 'suppressed_at' => now(), 'last_event_at' => now()]);
    $this->reporter->update(['email' => 'new-rupert@example.com']);
    $second->update(['withdrawn_at' => now()]);
    $this->c['moderator']->delete();
    rmmWork();

    expect(array_keys(rmmSent()))->toBe(['new-rupert@example.com'])
        ->and(rmmRows())->toBe(['skipped', 'sent', 'skipped'])
        ->and(DB::table('jobs')->where('queue', 'mail')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

test('the queued email holds no address and no text (#1480)', function () {
    rmmDecide(rmmCase());
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'notifications', '--sleep' => 0]);

    $jobs = DB::table('jobs')->where('queue', 'mail')->pluck('payload', 'id');
    expect($jobs)->toHaveCount(2);
    foreach ($jobs as $payload) {
        $command = json_decode((string) $payload, true)['data']['command'];
        expect($command)->not->toContain('O:')
            ->and(decrypt($command, false))->not->toContain('example.com')->not->toContain('Qx');
    }
});

// The room for the sign-in links

test('one account gets at most 10 emails of each kind in 24 hours; over it, the line only, and the log names the case (#1480)', function () {
    Log::spy();
    $cases = [];
    foreach (range(1, Constants::MODERATION_MAILS_PER_ACCOUNT_PER_DAY + 1) as $number) {
        $cases[] = rmmDecide(rmmCase());
    }
    rmmWork();

    $sent = static fn (User $user): int => MailDelivery::query()->where('user_id', $user->id)->count();
    expect($sent($this->author))->toBe(10)->and($sent($this->reporter))->toBe(10)
        ->and(Notification::query()->where('user_id', $this->author->id)->count())->toBe(11)
        ->and(Notification::query()->where('user_id', $this->reporter->id)->count())->toBe(11);
    foreach (['moderation_decision', 'report_result'] as $kind) {
        Log::shouldHaveReceived('info')->with('An email about a decision on a report is not sent: the limit of its account', ['case' => end($cases)->cuid, 'kind' => $kind])->once();
    }

    // A day later the emails go again
    Carbon\Carbon::setTestNow(now()->addDay()->addSecond());
    rmmDecide(rmmCase());
    rmmWork();
    expect($sent($this->author))->toBe(11)->and($sent($this->reporter))->toBe(11);
});

test('the two kinds have a limit each: ten results leave the room of a decision about the person (#1480)', function () {
    foreach (range(1, 10) as $number) {
        $case = ModerationCase::factory()->onPost(Post::factory()->inSpace($this->space)->create())->kept($this->c['owner'])->create();
        Report::factory()->on($case)->by($this->author)->create();
        app(Notifies::class)->notifyModeration([$case->id]);
    }
    rmmDecide(rmmCase());
    rmmWork();

    expect(rmmSent()['aurelia@example.com']->getSubject())->toBe('Your post in Notes was removed');
});

test('the count of the limit is read under the lock of the account (#1480)', function () {
    $case = rmmCase();
    ModerationCase::query()->whereKey($case->id)->update(['status' => 'decided', 'content_action' => 'removed', 'ground' => 'policy_spam', 'decided_at' => now(), 'closed_at' => now()]);
    $queries = [];
    DB::listen(static function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    app(Notifies::class)->deliverModeration([$case->id]);

    $lock = array_search(true, array_map(static fn (string $sql): bool => str_contains($sql, 'for no key update'), $queries), true);
    $count = array_search(true, array_map(static fn (string $sql): bool => str_contains($sql, 'count(*)') && str_contains($sql, 'mail_deliveries'), $queries), true);
    expect($lock)->toBeInt()->and($count)->toBeGreaterThan($lock);
});

test('while the mail budget holds mail, no email goes: the row is held, the line stays, and a sign-in link still goes (#1480)', function () {
    DB::table('mail_usage_months')->insert(['cuid' => 'mailbudgetrowfortestsaab', 'month' => '2026-12-01', 'sent_count' => 0, 'held_until' => '2027-01-01 00:00:00', 'created_at' => now(), 'updated_at' => now()]);
    Log::spy();
    $case = rmmDecide(rmmCase());
    rmmWork();
    Mail::to('ada@example.com')->queue(new MagicLink('a-token'));
    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--queue' => 'default', '--sleep' => 0]);

    expect(array_keys(rmmSent()))->toBe(['ada@example.com'])
        ->and(rmmRows())->toBe(['held', 'held'])
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(2);
    Log::shouldHaveReceived('info')->with('An email about a decision on a report is not sent', ['reason' => 'mail_budget_held', 'case' => $case->cuid, 'kind' => 'moderation_decision'])->once();
});

test('a refusal of the provider for its quota holds these emails, without a retry (#1480)', function () {
    Mail::extend('refusing', static fn () => new RefusingTransport('monthly_quota_exceeded'));
    config()->set(['mail.mailers.refusing' => ['transport' => 'refusing'], 'mail.default' => 'refusing']);
    rmmDecide(rmmCase());
    rmmWork();

    expect(rmmRows())->toBe(['held', 'held'])
        ->and(app(ChecksMailBudgets::class)->isHeld())->toBeTrue()
        ->and(DB::table('jobs')->where('queue', 'mail')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

test('they wait in the queue of the notification mail, behind its rate limit, and never in the queue of the sign-in links (#1480)', function () {
    config()->set('mail.rate_limit_per_second', 1);
    rmmDecide(rmmCase());
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'notifications', '--sleep' => 0]);
    $mails = static fn (string $queue): int => DB::table('jobs')->where('queue', $queue)->where('payload', 'like', '%SendQueuedMailable%')->count();
    expect($mails('mail'))->toBe(2)->and($mails('default'))->toBe(0);

    foreach ([1, 2] as $run) {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'mail', '--sleep' => 0]);
    }
    expect(rmmSent())->toHaveCount(1)->and($mails('mail'))->toBe(1)->and(DB::table('failed_jobs')->count())->toBe(0);
});

test('a send that fails is tried again, then its row is failed, and no log holds the address (#1480)', function () {
    Mail::extend('broken', static fn (): TransportInterface => new class implements TransportInterface
    {
        public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
        {
            throw new RuntimeException('refused for aurelia@example.com');
        }

        public function __toString(): string
        {
            return 'broken';
        }
    });
    config()->set(['mail.mailers.broken' => ['transport' => 'broken'], 'mail.default' => 'broken']);
    rmmDecide(rmmCase());
    foreach (range(1, 5) as $try) {
        rmmWork();
        Carbon\Carbon::setTestNow(now()->addHour());
    }

    expect(array_unique(rmmRows()))->toBe(['failed'])
        ->and(DB::table('failed_jobs')->count())->toBe(2)
        ->and(implode('', DB::table('failed_jobs')->pluck('exception')->all()))->not->toContain('aurelia@example.com');
});

test('both classes are account mail (#1480)', function () {
    expect(MailKinds::of(ContentDecision::class))->toBe(KnowiiMailKind::Account)
        ->and(MailKinds::of(ReportHandled::class))->toBe(KnowiiMailKind::Account)
        ->and(KnowiiMailDeliveryStatus::Held->value)->toBe('held')
        ->and(ModerationStatement::howToContest())->toStartWith('If you think this is wrong, write to operator@example.com')
        ->and(KnowiiModerationContentAction::Kept->removes())->toBeFalse();
});
