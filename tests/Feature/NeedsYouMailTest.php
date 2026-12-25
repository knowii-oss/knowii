<?php

use App\Enums\KnowiiEmailSuppressionReason;
use App\Enums\KnowiiFollowReason;
use App\Enums\KnowiiFollowState;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationEmailRhythm;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiSpaceNotificationLevel;
use App\Enums\KnowiiSpaceVisibility;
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
use App\Models\NotificationFollow;
use App\Models\NotificationMailWait;
use App\Models\NotificationSpaceLevel;
use App\Models\Post;
use App\Models\User;
use App\Support\MailStopLink;
use App\Support\NotificationMailGate;
use App\Support\ResendClient;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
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
 * The email about the replies and the mentions that the member did not see (#1393, ADR 0084): what it holds, and every change
 * between the queue and the send that keeps an item out of it.
 */

beforeEach(function () {
    Carbon::setTestNow(CarbonImmutable::parse('2026-11-24T10:00:00Z'));
    config(['queue.default' => 'database', 'mail.default' => 'array', 'mail.queue' => 'mail', 'mail.rate_limit_per_second' => 0, 'mail.from.address' => 'hello@knowii.test', 'app.name' => 'Knowii']);
    Mail::purge('array');
    $this->ada = User::factory()->withUserProfile()->create(['email' => 'ada@example.com']);
    $this->anna = User::factory()->withUserProfile()->create(['name' => 'Anna']);
    $this->reply = waitingReply($this->ada, $this->anna, ['name' => 'Open discussion'], ['title' => 'Notes workflow', 'body' => 'How do you work with notes?']);
    $this->reply->community->update(['name' => 'Knowledge Club']);
});

afterEach(function () {
    Carbon::setTestNow();
});

function nyRun(): void
{
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'mail', '--sleep' => 0, '--tries' => 3]);
}

function nyQueueAndRun(User $user): void
{
    Mail::to($user)->queue(new NeedsYou($user));
    nyRun();
}

/** @return list<Email> */
function nySent(): array
{
    $transport = Mail::mailer('array')->getSymfonyTransport();
    $messages = $transport instanceof ArrayTransport ? $transport->messages()->all() : [];

    return array_values(array_map(static fn ($message) => $message->getOriginalMessage(), $messages));
}

/**
 * One more reply to the post of the first one, by the same author when none is given
 */
function nyReply(Comment $first, string $body, array $with = []): Comment
{
    return Comment::factory()->onPost($first->post)->create(['author_id' => $first->author_id, 'body' => $body, 'created_at' => now()->subMinutes(5), ...$with]);
}

/** @return array{0: ArrayObject<int, array{request: Request}>} */
function nyResend(array $answers): ArrayObject
{
    config(['mail.default' => 'resend', 'services.resend.key' => 're_test_key']);
    $requests = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler($answers));
    $stack->push(Middleware::history($requests));
    Mail::extend('resend', static fn () => new ResendTransport(ResendClient::withKey('re_test_key', $stack)));
    Mail::purge('resend');

    return $requests;
}

function nyAnswer(int $status, array $body): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
}

// What it holds

test('the job holds the account only, and the email holds the item, its place and one button (#1393)', function () {
    Mail::to($this->ada)->queue(new NeedsYou($this->ada));
    $payload = json_decode((string) DB::table('jobs')->where('queue', 'mail')->sole()->payload, true);
    $command = (string) app('encrypter')->decrypt($payload['data']['command']);
    expect($command)->not->toContain('inbox')->not->toContain('Notes workflow')->not->toContain('Anna')
        ->and(MailDelivery::query()->sole()->status)->toBe(KnowiiMailDeliveryStatus::Queued);

    nyRun();

    $mail = nySent()[0];
    $url = route('posts.show', ['communitySlug' => $this->reply->community->slug, 'spaceSlug' => $this->reply->post->space->slug, 'postSlug' => $this->reply->post->slug]).'?comment='.$this->reply->cuid.'#comment-'.$this->reply->cuid;
    $stop = MailStopLink::for($this->ada, [KnowiiNotificationEmailGroup::RepliesAndMentions], $this->reply->community)->address();
    expect($mail->getSubject())->toBe('Anna replied to your post: Notes workflow')
        ->and($mail->getFrom()[0]->getName())->toBe('Anna on Knowledge Club')
        ->and($mail->getFrom()[0]->getAddress())->toBe('hello@knowii.test')
        ->and($mail->getTo()[0]->getAddress())->toBe('ada@example.com')
        ->and($mail->getHeaders()->get('List-Unsubscribe')?->getBodyAsString())->toBe('<'.$stop.'>')
        ->and((string) $mail->getTextBody())->toStartWith(<<<TEXT
            Notes workflow
            In Open discussion

            Anna replied to your post:

            Your post: "How do you work with notes?"

            "I use one inbox"

            Open the reply from Anna: {$url}

            Open the thread to answer.
            You got this because you wrote this post.

            Stop emails like this: {$stop}
            Settings: 
            TEXT);

    $row = MailDelivery::query()->sole();
    $line = Notification::query()->where('user_id', $this->ada->id)->sole();
    expect($row->status)->toBe(KnowiiMailDeliveryStatus::Sent)
        ->and($row->kind)->toBe(KnowiiMailKind::RepliesAndMentions)
        ->and(MailDeliveryItem::query()->sole()->only(['mail_delivery_id', 'notification_id', 'through_item_id']))->toBe(['mail_delivery_id' => $row->id, 'notification_id' => $line->id, 'through_item_id' => $this->reply->id])
        // What comes later the same day waits for the evening
        ->and(NotificationMailWait::query()->sole()->due_at->toIso8601ZuluString())->toBe('2026-11-24T17:00:00Z');
});

test('the page of the email has a language, a direction, no picture, and no HTML of a member (#1393)', function () {
    $this->reply->forceFill(['body_html' => '<p>One <strong>two</strong><br />three &lt;b&gt;</p><p><a href="https://other.example/x">a page</a></p>'])->save();

    nyQueueAndRun($this->ada);

    $html = (string) nySent()[0]->getHtmlBody();
    $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $texts = array_map(static fn ($paragraph): string => (string) $paragraph->innerHTML, iterator_to_array($document->querySelectorAll('p.text')));
    expect($document->documentElement?->getAttribute('lang'))->toBe('en')
        ->and($document->documentElement?->getAttribute('dir'))->toBe('ltr')
        ->and($document->querySelectorAll('img, script, strong')->length)->toBe(0)
        ->and($document->querySelector('table')?->getAttribute('role'))->toBe('presentation')
        ->and($document->querySelector('p.text')?->getAttribute('dir'))->toBe('auto')
        ->and($texts)->toBe(['One two<br>three &lt;b&gt;', 'a page'])
        ->and($html)->not->toContain('other.example')
        ->and($html)->toContain('prefers-color-scheme: dark');
});

test('the quote, the reason and the title of the page show the words of a person as text (#1393)', function () {
    $typed = '<i>x</i>"';
    $this->anna->forceFill(['name' => $typed])->save();
    $mine = Comment::factory()->onPost($this->reply->post)->create(['author_id' => $this->ada->id]);
    $mine->forceFill(['body_html' => '<p>&lt;i&gt;q&lt;/i&gt;</p>'])->save();
    $answer = Comment::factory()->replyTo($mine)->create(['author_id' => $this->anna->id, 'created_at' => now()->subMinutes(11)]);
    $answer->mentions()->create(['community_id' => $answer->community_id, 'user_id' => $this->ada->id]);
    Notification::query()->where('user_id', $this->ada->id)->delete();
    Notification::factory()->forComment($answer, $this->ada)->create(['kind' => KnowiiNotificationKind::Mention, 'unseen_since' => $answer->created_at]);

    nyQueueAndRun($this->ada);

    expect((string) nySent()[0]->getHtmlBody())->toContain('&lt;i&gt;q&lt;/i&gt;')
        ->toContain('You got this because &lt;i&gt;')
        ->toContain('<title>&lt;i&gt;')
        ->not->toContain('<i>');
});

test('the text of an item ends at 1,500 characters in the email (#1393)', function () {
    $this->reply->forceFill(['body_html' => '<p>'.str_repeat('harbour ', 400).'</p>'])->save();

    nyQueueAndRun($this->ada);

    // Seven letters and a space for each word
    expect(substr_count((string) nySent()[0]->getTextBody(), 'harbour'))->toBeGreaterThan(180)->toBeLessThanOrEqual(188);
});

test('the subject of a restricted space has no title; the text is in the email (#1393)', function () {
    $this->reply->post->space->update(['visibility' => KnowiiSpaceVisibility::Groups]);
    $this->reply->community->update(['owner_id' => $this->ada->id]);

    nyQueueAndRun($this->ada);

    expect(nySent()[0]->getSubject())->toBe('Anna replied to your post in Open discussion')
        ->and((string) nySent()[0]->getTextBody())->toContain('"I use one inbox"')->toContain('Notes workflow');
});

test('the email holds the text of the moment of the send (#1393)', function () {
    Mail::to($this->ada)->queue(new NeedsYou($this->ada));
    $this->reply->forceFill(['body' => 'The new words', 'body_html' => '<p>The new words</p>', 'edited_at' => now()])->save();

    nyRun();

    expect((string) nySent()[0]->getTextBody())->toContain('The new words')->not->toContain('I use one inbox');
});

test('two threads are two blocks of one email, and the start of a post is there once (#1393)', function () {
    nyReply($this->reply, 'A second reply');
    $other = Post::factory()->inSpace($this->reply->post->space)->create(['author_id' => $this->ada->id, 'title' => 'Weekly review']);
    $third = Comment::factory()->onPost($other)->create(['author_id' => User::factory()->withUserProfile()->create(['name' => 'Ben'])->id, 'body' => 'On Sunday']);
    Notification::factory()->forComment($third, $this->ada)->create(['kind' => KnowiiNotificationKind::PostComment, 'unseen_since' => $third->created_at]);

    nyQueueAndRun($this->ada);

    expect(nySent())->toHaveCount(1);
    $mail = nySent()[0];
    $text = (string) $mail->getTextBody();
    expect($mail->getSubject())->toBe('3 replies for you in Knowledge Club')
        ->and($mail->getFrom()[0]->getName())->toBe('Knowledge Club')
        ->and(substr_count($text, 'You got this because you wrote this post.'))->toBe(2)
        ->and(substr_count($text, 'How do you work with notes?'))->toBe(1)
        ->and(strpos($text, 'I use one inbox') < strpos($text, 'A second reply') && strpos($text, 'A second reply') < strpos($text, 'On Sunday'))->toBeTrue();
});

test('an email shows 20 items, says how many more there are, and carries all of them (#1393)', function () {
    foreach (range(1, 26) as $number) {
        nyReply($this->reply, 'Reply number '.$number.'.', ['created_at' => now()->subMinutes(5)->addSeconds($number)]);
    }

    nyQueueAndRun($this->ada);

    $text = (string) nySent()[0]->getTextBody();
    expect(nySent()[0]->getSubject())->toBe('27 replies for you in Knowledge Club')
        ->and(substr_count($text, 'Open the reply from Anna: '))->toBe(20)
        ->and($text)->toContain('and 7 more: '.route('notifications.index'))
        ->and(MailDeliveryItem::query()->sole()->through_item_id)->toBe(Comment::query()->max('id'));

    // Nothing is left for a second email
    nyQueueAndRun($this->ada);
    expect(nySent())->toHaveCount(1);
});

test('items of two communities make one email from the instance (#1393)', function () {
    waitingReply($this->ada, null, ['name' => 'Openings'])->community->update(['name' => 'Chess']);

    nyQueueAndRun($this->ada);

    expect(nySent()[0]->getSubject())->toBe('2 replies for you on Knowii')
        ->and(nySent()[0]->getFrom()[0]->getName())->toBe('Knowii')
        ->and((string) nySent()[0]->getTextBody())->toContain('In Open discussion, Knowledge Club')->toContain('In Openings, Chess');
});

// The ladder: what changes after the queue

test('what the member saw, or may not have, after the email was queued does not go (#1393)', function (Closure $change, bool $isPruned = false) {
    Mail::to($this->ada)->queue(new NeedsYou($this->ada));
    $change->call($this);
    Log::spy();

    nyRun();

    expect(nySent())->toHaveCount(0)
        ->and(MailDelivery::query()->sole()->status)->toBe(KnowiiMailDeliveryStatus::Skipped)
        ->and(MailDeliveryItem::query()->count())->toBe(0)
        ->and(Notification::query()->where('user_id', $this->ada->id)->exists())->toBe(! $isPruned);
    Log::shouldHaveReceived('info')->withArgs(static fn (string $message, array $context = []): bool => ($context['reason'] ?? null) === NotificationMailGate::NOTHING_WAITS)->once();
})->with([
    'the line is seen' => [fn () => Notification::query()->update(['seen_at' => now()])],
    'the line is read' => [fn () => Notification::query()->update(['read_at' => now()])],
    'the reply is deleted' => [fn () => $this->reply->forceFill(['deleted_at' => now(), 'author_id' => null])->save()],
    'the author closed the account' => [fn () => $this->anna->delete()],
    'the reply is reported' => [fn () => ModerationCase::factory()->onPost($this->reply->post)->create(['item_kind' => 'comment', 'post_id' => null, 'comment_id' => $this->reply->id, 'item_cuid' => $this->reply->cuid])],
    'the author is blocked' => [fn () => DB::table('user_blocks')->insert(['blocker_id' => $this->ada->id, 'blocked_id' => $this->anna->id, 'created_at' => now()])],
    'the space is muted' => [fn () => NotificationSpaceLevel::query()->create(['user_id' => $this->ada->id, 'space_id' => $this->reply->post->space_id, 'level' => KnowiiSpaceNotificationLevel::None])],
    'the thread is muted' => [fn () => NotificationFollow::query()->create(['user_id' => $this->ada->id, 'community_id' => $this->reply->community_id, 'post_id' => $this->reply->post_id, 'state' => KnowiiFollowState::Muted, 'reason' => KnowiiFollowReason::Wrote])],
    'the community is stopped' => [fn () => NotificationEmailCommunityStop::query()->create(['user_id' => $this->ada->id, 'community_id' => $this->reply->community_id])],
    'the member left the community' => [fn () => $this->reply->community->users()->detach($this->ada), true],
    'the space is for a group' => [fn () => $this->reply->post->space->update(['visibility' => KnowiiSpaceVisibility::Groups]), true],
]);

test('what the account chose after the email was queued stops it, with the reason; a reason that ends by itself makes the planner look again (#1393)', function (string $reason, bool $wakes, Closure $change, bool $atTheClaim) {
    $slot = now()->addHours(7);
    NotificationMailWait::query()->update(['due_at' => $slot]);
    Log::spy();
    if ($atTheClaim) {
        // Without the queue, there is no first check
        $change->call($this);
        Mail::to($this->ada)->sendNow(new NeedsYou($this->ada));
    } else {
        Mail::to($this->ada)->queue(new NeedsYou($this->ada));
        $change->call($this);
        nyRun();
    }

    expect(nySent())->toHaveCount(0)
        ->and(MailDelivery::query()->where('status', KnowiiMailDeliveryStatus::Skipped->value)->count())->toBe(1)
        ->and(NotificationMailWait::query()->sole()->due_at->equalTo($wakes ? now() : $slot))->toBeTrue();
    Log::shouldHaveReceived('info')->withArgs(static fn (string $message, array $context = []): bool => ($context['reason'] ?? null) === $reason)->once();
})->with([
    'the address is not verified' => [NotificationMailGate::ADDRESS_NOT_VERIFIED, false, fn () => $this->ada->forceFill(['email_verified_at' => null])->save()],
    'the address is suppressed' => [NotificationMailGate::ADDRESS_SUPPRESSED, false, fn () => EmailSuppression::query()->create(['user_id' => $this->ada->id, 'email' => $this->ada->email, 'reason' => KnowiiEmailSuppressionReason::HardBounce, 'suppressed_at' => now(), 'last_event_at' => now()])],
    'a pause' => [NotificationMailGate::PAUSED, true, fn () => NotificationEmailSetting::factory()->pausedUntil(now()->addDay())->create(['user_id' => $this->ada->id])],
    'the quiet hours' => [NotificationMailGate::QUIET_HOURS, true, fn () => NotificationEmailSetting::factory()->quiet('09:00', '11:00')->create(['user_id' => $this->ada->id])],
    'two emails today' => [NotificationMailGate::DAY_FULL, true, fn () => array_map(fn (int $hours) => MailDelivery::query()->create(['kind' => KnowiiMailKind::DirectMessages, 'user_id' => $this->ada->id, 'status' => KnowiiMailDeliveryStatus::Sent, 'claimed_at' => now()->subHours($hours)]), [1, 2])],
    'the budget of the week' => [NotificationMailGate::WEEK_FULL, true, fn () => array_map(fn (int $days) => MailDelivery::query()->create(['kind' => KnowiiMailKind::Events, 'user_id' => $this->ada->id, 'status' => KnowiiMailDeliveryStatus::Sent, 'claimed_at' => now()->subDays($days)]), range(1, 6))],
    'both groups are off' => [NotificationMailGate::GROUP_OFF, false, fn () => array_map(fn (KnowiiNotificationEmailGroup $group) => NotificationEmailChoice::query()->create(['user_id' => $this->ada->id, 'group' => $group, 'state' => NotificationEmailChoice::STATE_OFF]), NeedsYou::GROUPS)],
    'the rhythm is never' => [NotificationMailGate::GROUP_OFF, false, fn () => NotificationEmailSetting::factory()->rhythm(KnowiiNotificationEmailRhythm::Never)->create(['user_id' => $this->ada->id])],
])->with(['before the job' => [false], 'at the claim' => [true]]);

test('one item is seen, the other one goes: the email leaves out what the member saw (#1393)', function () {
    $second = nyReply($this->reply, 'A second reply', ['created_at' => now()->subMinutes(10)]);
    Mail::to($this->ada)->queue(new NeedsYou($this->ada));
    Notification::query()->update(['unseen_since' => $second->created_at]);

    nyRun();

    expect((string) nySent()[0]->getTextBody())->toContain('A second reply')->not->toContain('I use one inbox');
});

test('when the old item is seen, a young one keeps its own 10 minutes (#1393)', function () {
    $young = nyReply($this->reply, 'A young reply', ['created_at' => now()->subMinutes(2)]);
    Mail::to($this->ada)->queue(new NeedsYou($this->ada));
    Notification::query()->update(['unseen_since' => $young->created_at]);

    nyRun();

    expect(nySent())->toHaveCount(0)
        ->and(NotificationMailWait::query()->sole()->due_at->toIso8601ZuluString())->toBe('2026-11-24T10:08:00Z');
});

// Once

test('a later email of the same line holds the new replies only (#1393)', function () {
    nyQueueAndRun($this->ada);
    Carbon::setTestNow(CarbonImmutable::parse('2026-11-24T17:00:00Z'));
    nyReply($this->reply, 'A later reply');

    nyQueueAndRun($this->ada);

    expect(nySent())->toHaveCount(2)
        ->and((string) nySent()[1]->getTextBody())->toContain('A later reply')->not->toContain('I use one inbox');
});

test('two jobs of one account send one email (#1393)', function () {
    Mail::to($this->ada)->queue(new NeedsYou($this->ada));
    Mail::to($this->ada)->queue(new NeedsYou($this->ada));
    nyRun();
    nyRun();

    expect(nySent())->toHaveCount(1)
        ->and(MailDelivery::query()->orderBy('id')->get()->map(fn (MailDelivery $row) => $row->status->value)->all())->toBe(['sent', 'skipped']);
});

test('after a clear refusal of the provider, the next try chooses again and can hold a newer reply (#1393)', function () {
    $requests = nyResend([nyAnswer(422, ['statusCode' => 422, 'name' => 'validation_error', 'message' => 'No.']), nyAnswer(200, ['id' => 'em-1'])]);
    nyQueueAndRun($this->ada);
    expect(MailDelivery::query()->sole()->status)->toBe(KnowiiMailDeliveryStatus::Failed);
    $newer = nyReply($this->reply, 'A newer reply');

    Carbon::setTestNow(now()->addMinutes(2));
    nyRun();

    expect((string) $requests[1]['request']->getBody())->toContain('A newer reply')
        ->and(MailDelivery::query()->sole()->status)->toBe(KnowiiMailDeliveryStatus::Sent)
        ->and(MailDeliveryItem::query()->sole()->through_item_id)->toBe($newer->id);
});

test('after a lost answer, the next try has the same content: the first items, and never a newer one (#1393)', function () {
    $requests = nyResend([new ConnectException('cURL error 28', new Request('POST', 'https://api.resend.com/emails'), null, ['errno' => 28]), nyAnswer(200, ['id' => 'em-1'])]);
    nyQueueAndRun($this->ada);
    expect(MailDelivery::query()->sole()->status)->toBe(KnowiiMailDeliveryStatus::Unsure);
    nyReply($this->reply, 'A newer reply');

    Carbon::setTestNow(now()->addMinutes(2));
    nyRun();

    expect((string) $requests[1]['request']->getBody())->toBe((string) $requests[0]['request']->getBody())
        ->and($requests[1]['request']->getHeaderLine('Idempotency-Key'))->toBe($requests[0]['request']->getHeaderLine('Idempotency-Key'))
        ->and(MailDelivery::query()->sole()->status)->toBe(KnowiiMailDeliveryStatus::Sent)
        ->and(MailDeliveryItem::query()->sole()->through_item_id)->toBe($this->reply->id);
});

test('after a lost answer, the item that is left goes at once: the rhythm is not asked again (#1393)', function () {
    $young = nyReply($this->reply, 'A young reply', ['created_at' => now()->subMinutes(2)]);
    $requests = nyResend([new ConnectException('cURL error 28', new Request('POST', 'https://api.resend.com/emails'), null, ['errno' => 28]), nyAnswer(200, ['id' => 'em-1'])]);
    nyQueueAndRun($this->ada);
    Notification::query()->update(['unseen_since' => $young->created_at]);

    Carbon::setTestNow(now()->addMinutes(2));
    nyRun();

    expect($requests)->toHaveCount(2)
        ->and((string) $requests[1]['request']->getBody())->toContain('A young reply')->not->toContain('I use one inbox')
        ->and(MailDelivery::query()->sole()->status)->toBe(KnowiiMailDeliveryStatus::Sent);
});

test('one email needs the same number of queries for 1, 5 and 20 items, 35 at most (#1393)', function () {
    $count = function (int $items): int {
        $reader = User::factory()->withUserProfile()->create();
        $first = waitingReply($reader);
        foreach ($items === 1 ? [] : range(2, $items) as $number) {
            nyReply($first, 'Reply '.$number, ['author_id' => User::factory()->withUserProfile()->create()->id]);
        }
        $mail = new NeedsYou(User::query()->findOrFail($reader->id));
        DB::flushQueryLog();
        DB::enableQueryLog();
        Mail::to($reader)->sendNow($mail);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $counts = array_map($count, [1, 5, 20]);

    expect(nySent())->toHaveCount(3)
        ->and(array_unique($counts))->toHaveCount(1)
        ->and($counts[0])->toBeLessThanOrEqual(35);
});
