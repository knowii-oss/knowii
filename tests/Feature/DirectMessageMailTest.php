<?php

use App\Actions\Notifications\Notify;
use App\Contracts\Conversations\LeavesConversations;
use App\Contracts\Conversations\MarksConversationsAsRead;
use App\Contracts\Conversations\SendsDirectMessages;
use App\Contracts\Conversations\StartsConversations;
use App\Contracts\Notifications\PlansNotificationMail;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Mail\NeedsYou;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\Conversation;
use App\Models\MailDelivery;
use App\Models\MailDeliveryItem;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\NotificationEmailChoice;
use App\Models\NotificationEmailCommunityStop;
use App\Models\NotificationMailWait;
use App\Models\User;
use App\Support\Conversations;
use App\Support\MailStopLink;
use App\Support\Markdown;
use App\Support\NotificationMailGate;
use App\Support\ResendClient;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Mail\Transport\ResendTransport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;

/*
 * The direct messages in the notification email (#1393, ADR 0084): who waits, what the email holds, and every change between
 * the queue and the send that keeps a message out of it. NeedsYouMailTest has the same for the replies and the mentions.
 */

beforeEach(function () {
    Carbon::setTestNow(CarbonImmutable::parse('2026-11-24T10:00:00Z'));
    config(['queue.default' => 'database', 'mail.default' => 'array', 'mail.queue' => 'mail', 'mail.rate_limit_per_second' => 0, 'mail.from.address' => 'hello@knowii.test', 'app.name' => 'Knowii']);
    Mail::purge('array');
    $this->ada = User::factory()->withUserProfile()->create(['name' => 'Ada', 'email' => 'ada@example.com']);
    $this->marc = User::factory()->withUserProfile()->create(['name' => 'Marc']);
    $this->eve = User::factory()->withUserProfile()->create(['name' => 'Eve']);
    $this->message = waitingMessage($this->ada, $this->marc);
    $this->talk = $this->message->conversation;
    $this->talk->community->update(['name' => 'Knowledge Club']);
    // A group of the same community, with a message of Eve
    $this->group = fn (array $message = []): ChatMessage => waitingMessage($this->ada, $this->eve, ['body' => 'Hello group', ...$message], $this->talk->community, [$this->marc]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function dmmRun(): void
{
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'mail', '--sleep' => 0, '--tries' => 3]);
}

function dmmQueueAndRun(User $user): void
{
    Mail::to($user)->queue(new NeedsYou($user));
    dmmRun();
}

/** @return list<Email> */
function dmmSent(): array
{
    $transport = Mail::mailer('array')->getSymfonyTransport();
    $messages = $transport instanceof ArrayTransport ? $transport->messages()->all() : [];

    return array_values(array_map(static fn ($message) => $message->getOriginalMessage(), $messages));
}

function dmmText(int $index = 0): string
{
    return (string) dmmSent()[$index]->getTextBody();
}

function dmmRead(Conversation $conversation, User $user, ChatMessage $through): void
{
    DB::table('conversation_participants')->where('conversation_id', $conversation->id)->where('user_id', $user->id)->update(['last_read_message_id' => $through->id]);
}

function dmmReport(ChatMessage $message): ModerationCase
{
    return ModerationCase::factory()->create([
        'item_kind' => 'direct_message', 'post_id' => null, 'chat_message_id' => $message->id, 'conversation_id' => $message->conversation_id, 'item_cuid' => $message->cuid,
        'community_id' => $message->community_id, 'space_id' => null, 'author_id' => $message->author_id,
    ]);
}

function dmmBlock(User $blocker, User $blocked): void
{
    DB::table('user_blocks')->insert(['blocker_id' => $blocker->id, 'blocked_id' => $blocked->id, 'created_at' => now()]);
}

function dmmStop(User $user, KnowiiNotificationEmailGroup ...$groups): void
{
    foreach ($groups as $group) {
        NotificationEmailChoice::query()->create(['user_id' => $user->id, 'group' => $group, 'state' => NotificationEmailChoice::STATE_OFF]);
    }
}

/** @return ArrayObject<int, array{request: Request}> */
function dmmResend(array $answers): ArrayObject
{
    config(['mail.default' => 'resend', 'services.resend.key' => 're_test_key']);
    $requests = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler($answers));
    $stack->push(Middleware::history($requests));
    Mail::extend('resend', static fn () => new ResendTransport(ResendClient::withKey('re_test_key', $stack)));
    Mail::purge('resend');

    return $requests;
}

function dmmAnswer(int $status, array $body): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
}

/** @return array<int, string> the moments of the rows that wait, by account */
function dmmWaits(): array
{
    return NotificationMailWait::query()->orderBy('user_id')->get()->mapWithKeys(static fn (NotificationMailWait $wait): array => [$wait->user_id => $wait->due_at->toIso8601ZuluString()])->all();
}

// Who waits

test('a message makes the other participants wait for an email, with one statement, and not its author (#1393)', function () {
    ($this->group)();
    $group = Conversation::query()->whereNull('direct_key')->sole();
    NotificationMailWait::query()->delete();
    $statements = [];
    DB::listen(static function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    app(SendsDirectMessages::class)->send($this->marc, $group, ['body' => 'Hello']);

    expect(dmmWaits())->toBe([$this->ada->id => '2026-11-24T10:00:00Z', $this->eve->id => '2026-11-24T10:00:00Z'])
        ->and(array_filter($statements, static fn (string $sql): bool => str_starts_with($sql, 'insert into notification_mail_waits')))->toHaveCount(1);
});

test('the first message of a conversation makes the other participants wait too (#1393)', function () {
    NotificationMailWait::query()->delete();

    app(StartsConversations::class)->start($this->marc, $this->talk->community, ['participant_cuids' => [$this->ada->cuid], 'body' => 'Hello']);

    expect(array_keys(dmmWaits()))->toBe([$this->ada->id]);
});

test('a silent import and the line of a leave make nobody wait (#1393)', function () {
    ($this->group)();
    $group = Conversation::query()->whereNull('direct_key')->sole();
    NotificationMailWait::query()->delete();

    Notify::silenced(fn () => app(SendsDirectMessages::class)->send($this->marc, $this->talk, ['body' => 'Imported']));
    app(LeavesConversations::class)->leave($this->marc, $group);

    expect(dmmWaits())->toBe([]);
});

test('a message and its waits are written together, or none of them (#1393)', function () {
    $count = ChatMessage::query()->count();
    DB::connection()->beforeExecuting(static function (string $query): void {
        throw_if(str_contains($query, 'insert into notification_mail_waits'), new RuntimeException('No'));
    });

    expect(fn () => app(SendsDirectMessages::class)->send($this->marc, $this->talk, ['body' => 'Hello']))->toThrow(RuntimeException::class);

    expect(ChatMessage::query()->count())->toBe($count);
});

test('a message locks the accounts of the participants, in order, then the community, then the conversation before it is stored, then the rows that wait (#1393)', function () {
    $steps = [];
    DB::listen(static function (QueryExecuted $query) use (&$steps): void {
        $step = match (1) {
            preg_match('/^select "id" from "users" where "users"."id" in .* order by "id" asc for key share$/', $query->sql) => 'accounts',
            preg_match('/^select "id" from "communities" where "communities"."id" = .* for key share$/', $query->sql) => 'community',
            preg_match('/^select "id" from "conversations" where "conversations"."id" = .* for no key update$/', $query->sql) => 'conversation',
            preg_match('/^insert into "chat_messages"/', $query->sql) => 'message',
            preg_match('/^insert into notification_mail_waits/', $query->sql) => 'waits',
            default => null,
        };
        $steps = $step === null ? $steps : [...$steps, $step];
    });

    app(SendsDirectMessages::class)->send($this->marc, $this->talk, ['body' => 'Hello']);

    expect($steps)->toBe(['accounts', 'community', 'conversation', 'message', 'waits']);
});

// What it holds

test('the job holds no message, and the email holds its text, its conversation and one button; its log names the group and the conversation (#1393)', function () {
    Mail::to($this->ada)->queue(new NeedsYou($this->ada));
    $payload = json_decode((string) DB::table('jobs')->where('queue', 'mail')->sole()->payload, true);
    expect((string) app('encrypter')->decrypt($payload['data']['command']))->not->toContain('Monday')->not->toContain('Marc');

    dmmRun();

    $mail = dmmSent()[0];
    $url = route('messages.show', ['communitySlug' => $this->talk->community->slug, 'conversationCuid' => $this->talk->cuid]).'?message='.$this->message->cuid.'#message-'.$this->message->cuid;
    $stop = MailStopLink::for($this->ada, [KnowiiNotificationEmailGroup::DirectMessages], $this->talk->community)->address();
    expect($mail->getSubject())->toBe('Marc sent you a message')
        ->and($mail->getFrom()[0]->getName())->toBe('Marc on Knowledge Club')
        ->and($mail->getHeaders()->get('List-Unsubscribe')?->getBodyAsString())->toBe('<'.$stop.'>')
        ->and((string) $mail->getTextBody())->toStartWith(<<<TEXT
            In your conversation with Marc

            Marc sent you a message:

            "Are you free on Monday?"

            Open the message from Marc: {$url}

            Open the conversation to answer.
            You got this because Marc wrote to you.

            Stop emails like this: {$stop}
            Settings: 
            TEXT)
        ->and((string) $mail->getHtmlBody())->toContain('<a class="button" href="'.e($url).'">Open the message from Marc</a>');

    $row = MailDelivery::query()->sole();
    expect($row->status)->toBe(KnowiiMailDeliveryStatus::Sent)
        ->and($row->kind)->toBe(KnowiiMailKind::DirectMessages)
        ->and(MailDeliveryItem::query()->sole()->only(['mail_delivery_id', 'notification_id', 'conversation_id', 'through_item_id']))
        ->toBe(['mail_delivery_id' => $row->id, 'notification_id' => null, 'conversation_id' => $this->talk->id, 'through_item_id' => $this->message->id])
        ->and(NotificationMailWait::query()->sole()->due_at->toIso8601ZuluString())->toBe('2026-11-24T17:00:00Z');
});

test('the words that a member typed are text in the email, and a message with only a picture is its alternative text (#1393)', function () {
    $this->marc->forceFill(['name' => '<i>x</i>"'])->save();
    waitingMessage($this->ada, $this->marc, ['body' => '![A boat at sea](/x.png)', 'body_html' => '<p><img src="/x.png" alt="A boat at sea" /></p>', 'created_at' => now()->subMinutes(5)], $this->talk);
    $this->message->forceFill(['body_html' => '<p>One &lt;b&gt;two <a href="https://other.example/x">three</a></p>'])->save();

    dmmQueueAndRun($this->ada);

    $html = (string) dmmSent()[0]->getHtmlBody();
    expect($html)->toContain('One &lt;b&gt;two three')->not->toContain('<i>')->not->toContain('<img')->not->toContain('other.example')
        ->and(dmmText())->toContain('"Picture: A boat at sea"');
});

test('the messages of one conversation are one block, the oldest one first; another conversation is another block (#1393)', function () {
    waitingMessage($this->ada, $this->marc, ['body' => 'Or on Tuesday?', 'created_at' => now()->subMinutes(5)], $this->talk);
    ($this->group)(['created_at' => now()->subMinutes(8)]);

    dmmQueueAndRun($this->ada);

    $text = dmmText();
    expect(dmmSent()[0]->getSubject())->toBe('3 messages for you in Knowledge Club')
        ->and(dmmSent()[0]->getFrom()[0]->getName())->toBe('Knowledge Club')
        ->and(substr_count($text, 'In your conversation with Marc'))->toBe(1)
        ->and(substr_count($text, 'In a group conversation'))->toBe(1)
        ->and($text)->toContain('You got this because you are in this conversation.')
        ->and([strpos($text, 'Monday') < strpos($text, 'Tuesday'), strpos($text, 'Tuesday') < strpos($text, 'Hello group')])->toBe([true, true])
        ->and(MailDeliveryItem::query()->count())->toBe(2);
});

test('an email shows 20 items; the messages that it leaves out are in "Messages" of their community, the replies in the notifications (#1393)', function () {
    $reply = waitingReply($this->ada, $this->marc, comment: ['created_at' => now()->subMinutes(2)]);
    $reply->community->update(['name' => 'Chess']);
    foreach (range(1, 21) as $number) {
        waitingMessage($this->ada, $this->marc, ['body' => 'Message number '.$number.'.', 'created_at' => now()->subMinutes(5)->addSeconds($number)], $this->talk);
    }

    // The newest item of all is in a conversation of another community
    $other = waitingMessage($this->ada, $this->marc, ['created_at' => now()->subMinute()]);
    $other->conversation->community->update(['name' => 'Garden Club']);

    dmmQueueAndRun($this->ada);

    expect(substr_count(dmmText(), 'Open the message from Marc: '))->toBe(20)
        ->and(dmmText())->toContain('and 1 more message in Garden Club: '.route('messages.index', ['communitySlug' => $other->conversation->community->slug])."\n")
        ->and(dmmText())->toContain('and 1 more: '.route('notifications.index'))
        ->and(dmmText())->toContain('and 2 more messages in Knowledge Club: '.route('messages.index', ['communitySlug' => $this->talk->community->slug]))
        ->and(MailDeliveryItem::query()->where('conversation_id', $this->talk->id)->sole()->through_item_id)->toBe($this->talk->messages()->max('id'))
        ->and(MailDeliveryItem::query()->whereNotNull('notification_id')->sole()->through_item_id)->toBe($reply->id);
});

// A reply and a message in one email

test('a reply and a message go in one email, and its header stops both groups (#1393)', function () {
    $reply = waitingReply($this->ada, $this->eve, ['name' => 'Openings'], ['title' => 'The harbour']);
    $reply->community->update(['name' => 'Chess']);

    dmmQueueAndRun($this->ada);

    [$replies, $messages] = [KnowiiNotificationEmailGroup::RepliesAndMentions, KnowiiNotificationEmailGroup::DirectMessages];
    expect(dmmSent())->toHaveCount(1)
        ->and(dmmSent()[0]->getSubject())->toBe('2 replies and messages for you on Knowii')
        ->and(dmmSent()[0]->getHeaders()->get('List-Unsubscribe')?->getBodyAsString())->toBe('<'.MailStopLink::for($this->ada, [$replies, $messages])->address().'>')
        ->and(dmmText())->toContain('I use one inbox')->toContain('Are you free on Monday?')->toContain('In your conversation with Marc, Knowledge Club')
        ->and(dmmText())->toContain('Stop emails about replies and mentions: '.MailStopLink::for($this->ada, [$replies])->address())
        ->and(dmmText())->toContain('Stop emails about direct messages: '.MailStopLink::for($this->ada, [$messages])->address())
        ->and(MailDelivery::query()->sole()->kind)->toBe(KnowiiMailKind::RepliesAndMentions)
        ->and(MailDeliveryItem::query()->count())->toBe(2);
});

test('one group is off when the job runs: only the items of the other one go, with its stop link (#1393)', function (KnowiiNotificationEmailGroup $off, KnowiiNotificationEmailGroup $on, string $goes, string $stays, bool $atTheClaim) {
    waitingReply($this->ada, $this->eve)->community->update(['name' => 'Chess']);
    if ($atTheClaim) {
        // The choice changes between the first check and the claim: without the queue, there is no first check
        dmmStop($this->ada, $off);
        Mail::to($this->ada)->sendNow(new NeedsYou($this->ada));
    } else {
        Mail::to($this->ada)->queue(new NeedsYou($this->ada));
        dmmStop($this->ada, $off);
        dmmRun();
    }

    expect(dmmSent())->toHaveCount(1)
        ->and(dmmText())->toContain($goes)->not->toContain($stays)
        ->and(dmmText())->toContain('Stop emails like this: ')->not->toContain('Stop emails about')
        ->and((string) dmmSent()[0]->getHeaders()->get('List-Unsubscribe')?->getBodyAsString())->toContain('group='.$on->value.'&')
        ->and(MailDelivery::query()->sole()->kind->value)->toBe($on->value)
        ->and(MailDeliveryItem::query()->count())->toBe(1);
})->with([
    'direct messages' => [KnowiiNotificationEmailGroup::DirectMessages, KnowiiNotificationEmailGroup::RepliesAndMentions, 'I use one inbox', 'Monday'],
    'replies and mentions' => [KnowiiNotificationEmailGroup::RepliesAndMentions, KnowiiNotificationEmailGroup::DirectMessages, 'Monday', 'I use one inbox'],
])->with(['before the job' => [false], 'at the claim' => [true]]);

test('both groups are off when the job runs: nothing goes (#1393)', function () {
    waitingReply($this->ada, $this->eve);
    Mail::to($this->ada)->queue(new NeedsYou($this->ada));
    dmmStop($this->ada, KnowiiNotificationEmailGroup::RepliesAndMentions, KnowiiNotificationEmailGroup::DirectMessages);

    dmmRun();

    expect(dmmSent())->toHaveCount(0)->and(MailDeliveryItem::query()->count())->toBe(0);
});

test('a message to a member who turned direct messages off queues no email (#1393)', function () {
    dmmStop($this->ada, KnowiiNotificationEmailGroup::DirectMessages);

    expect(app(PlansNotificationMail::class)->plan()['queued'])->toBe(0)->and(MailDelivery::query()->count())->toBe(0);
});

test('a message that is deleted, or read, before its moment queues no email (#1393)', function (Closure $change) {
    $change->call($this);

    expect(app(PlansNotificationMail::class)->plan())->toMatchArray(['queued' => 0, 'ended' => 1]);
})->with([
    'deleted' => [fn () => $this->message->forceFill(['deleted_at' => now()])->save()],
    'read' => [fn () => dmmRead($this->talk, $this->ada, $this->message)],
]);

// The ladder: what changes after the queue

test('a message that the member read, or may not have, after the email was queued does not go (#1393)', function (Closure $change) {
    // A membership of another community opens nothing here
    Community::factory()->create()->users()->attach($this->ada, ['role' => 'member']);
    Mail::to($this->ada)->queue(new NeedsYou($this->ada));
    $change->call($this);
    Log::spy();

    dmmRun();

    expect(dmmSent())->toHaveCount(0)
        ->and(MailDelivery::query()->sole()->status)->toBe(KnowiiMailDeliveryStatus::Skipped)
        ->and(MailDeliveryItem::query()->count())->toBe(0);
    Log::shouldHaveReceived('info')->withArgs(static fn (string $message, array $context = []): bool => ($context['reason'] ?? null) === NotificationMailGate::NOTHING_WAITS)->once();
})->with([
    'the message is read' => [fn () => dmmRead($this->talk, $this->ada, $this->message)],
    'the message is deleted' => [fn () => $this->message->forceFill(['deleted_at' => now()])->save()],
    'the author closed the account' => [fn () => $this->marc->delete()],
    'the message is reported' => [fn () => dmmReport($this->message)],
    'the member blocked the author' => [fn () => dmmBlock($this->ada, $this->marc)],
    'the author blocked the member' => [fn () => dmmBlock($this->marc, $this->ada)],
    'the community is stopped' => [fn () => NotificationEmailCommunityStop::query()->create(['user_id' => $this->ada->id, 'community_id' => $this->talk->community_id])],
    'the group is off' => [fn () => dmmStop($this->ada, KnowiiNotificationEmailGroup::DirectMessages)],
    'the member left the community' => [fn () => $this->talk->community->removeUser($this->ada)],
    'the message is a day old' => [fn () => $this->message->forceFill(['created_at' => now()->subHours(24)])->save()],
]);

test('a member who left the group conversation, or its community, gets nothing of it, also as a member of another community (#1393)', function (Closure $leave) {
    Community::factory()->create()->users()->attach($this->ada, ['role' => 'member']);
    ($this->group)();
    $group = Conversation::query()->whereNull('direct_key')->sole();
    dmmRead($this->talk, $this->ada, $this->message);
    Mail::to($this->ada)->queue(new NeedsYou($this->ada));
    $leave->call($this, $group);

    dmmRun();

    expect(dmmSent())->toHaveCount(0)
        ->and(app(PlansNotificationMail::class)->plan()['ended'])->toBe(1);
})->with([
    'the conversation' => [fn (Conversation $group) => app(LeavesConversations::class)->leave($this->ada, $group)],
    'the community' => [fn (Conversation $group) => $group->community->removeUser($this->ada)],
]);

test('in a group, a block by the member leaves the messages of that person out, and a block by that person does not (#1393)', function (bool $byMember) {
    ($this->group)();
    $group = Conversation::query()->whereNull('direct_key')->sole();
    waitingMessage($this->ada, $this->marc, ['body' => 'Marc to the group'], $group);
    dmmRead($this->talk, $this->ada, $this->message);
    Mail::to($this->ada)->queue(new NeedsYou($this->ada));
    $byMember ? dmmBlock($this->ada, $this->eve) : dmmBlock($this->eve, $this->ada);

    dmmRun();

    expect(dmmSent())->toHaveCount(1)
        ->and(dmmText())->toContain('Marc to the group')
        ->and(str_contains(dmmText(), 'Hello group'))->toBe(! $byMember)
        ->and(str_contains(dmmText(), 'Eve'))->toBe(! $byMember);
})->with(['by the member' => [true], 'by the other person' => [false]]);

test('the email holds the text of the moment of the send (#1393)', function () {
    Mail::to($this->ada)->queue(new NeedsYou($this->ada));
    $this->message->forceFill(['body' => 'New words', 'body_html' => '<p>New words</p>', 'edited_at' => now()])->save();

    dmmRun();

    expect(dmmText())->toContain('New words')->not->toContain('Monday');
});

test('a message that is deleted while the email reads what waits is not in it (#1393)', function () {
    $isDone = false;
    DB::connection()->beforeExecuting(function (string $query) use (&$isDone): void {
        if (! $isDone && str_starts_with($query, 'select * from "chat_messages"')) {
            $isDone = true;
            DB::table('chat_messages')->where('id', $this->message->id)->update(['deleted_at' => now()]);
        }
    });

    dmmQueueAndRun($this->ada);

    expect($isDone)->toBeTrue()->and(dmmSent())->toHaveCount(0);
});

test('one message is read, reported or deleted, the other one goes, and the log says up to which one (#1393)', function (Closure $change) {
    $second = waitingMessage($this->ada, $this->marc, ['body' => 'Or on Tuesday?', 'created_at' => now()->subMinutes(10)], $this->talk);
    Mail::to($this->ada)->queue(new NeedsYou($this->ada));
    $change->call($this);

    dmmRun();

    expect(dmmText())->toContain('Tuesday')->not->toContain('Monday')
        ->and(dmmSent()[0]->getSubject())->toBe('Marc sent you a message')
        ->and(MailDeliveryItem::query()->sole()->through_item_id)->toBe($second->id);
})->with([
    'read' => [fn () => dmmRead($this->talk, $this->ada, $this->message)],
    'reported' => [fn () => dmmReport($this->message)],
    'deleted' => [fn () => $this->message->forceFill(['deleted_at' => now()])->save()],
]);

test('a report that is closed hides no message (#1393)', function () {
    dmmReport($this->message)->forceFill(ModerationCase::factory()->kept()->raw([
        'item_kind' => 'direct_message', 'post_id' => null, 'item_cuid' => $this->message->cuid, 'community_id' => $this->message->community_id, 'space_id' => null, 'author_id' => null,
    ]))->save();

    dmmQueueAndRun($this->ada);

    expect(dmmSent())->toHaveCount(1);
});

test('the community turned direct messages off after the message: the member still reads it, so it still goes, without a place to answer (#1393)', function () {
    Mail::to($this->ada)->queue(new NeedsYou($this->ada));
    $this->talk->community->update(['direct_messages_enabled' => false]);

    dmmRun();

    expect(dmmText())->toContain('Are you free on Monday?')->not->toContain('to answer');
});

test('the line of a leave, an own message and the message of a closed account are not in the email (#1393)', function () {
    $group = ($this->group)()->conversation;
    app(LeavesConversations::class)->leave($this->marc, $group);
    waitingMessage($this->ada, $this->eve, ['author_id' => $this->ada->id, 'body' => 'My own words'], $group);
    waitingMessage($this->ada, $this->eve, ['author_id' => null, 'body' => 'Nobody wrote this'], $group);

    dmmQueueAndRun($this->ada);

    expect(dmmSent()[0]->getSubject())->toBe('2 messages for you in Knowledge Club')
        ->and(dmmText())->not->toContain('My own words')->not->toContain('Nobody wrote this')->not->toMatch('/\bleft\b/');
});

test('the owner of the community has no membership row, and gets the email (#1393)', function () {
    $this->talk->community->update(['owner_id' => $this->ada->id]);
    $this->talk->community->users()->detach($this->ada);

    dmmQueueAndRun($this->ada);

    expect(dmmSent())->toHaveCount(1);
});

test('an answer reads nothing: a message that the author of the answer missed stays unread and goes by email (#1393)', function () {
    app(SendsDirectMessages::class)->send($this->ada, $this->talk, ['body' => 'I write before I see your question']);

    expect(Conversations::unreadTotal($this->ada, $this->talk->community))->toBe(1);
    dmmQueueAndRun($this->ada);
    expect(dmmText())->toContain('Are you free on Monday?')->not->toContain('I write before');
});

// Once

test('a message goes 10 minutes after it came, and a later one waits for the evening (#1393)', function () {
    dmmRead($this->talk, $this->ada, $this->message);
    app(SendsDirectMessages::class)->send($this->marc, $this->talk, ['body' => 'First words']);
    $plan = static function (string $at): int {
        Carbon::setTestNow(CarbonImmutable::parse($at));
        $queued = app(PlansNotificationMail::class)->plan()['queued'];
        dmmRun();

        return $queued;
    };

    expect($plan('2026-11-24T10:09:00Z'))->toBe(0)->and($plan('2026-11-24T10:10:00Z'))->toBe(1);

    Carbon::setTestNow(CarbonImmutable::parse('2026-11-24T11:00:00Z'));
    app(SendsDirectMessages::class)->send($this->marc, $this->talk, ['body' => 'Later words']);
    expect($plan('2026-11-24T11:30:00Z'))->toBe(0)->and($plan('2026-11-24T17:00:00Z'))->toBe(1)
        ->and(dmmSent())->toHaveCount(2)
        ->and(dmmText(1))->toContain('Later words')->not->toContain('First words');
});

test('the email of another participant says nothing about this one (#1393)', function () {
    $message = ($this->group)();
    dmmRead($this->talk, $this->ada, $this->message);
    dmmRead($this->talk, $this->marc, $this->message);

    dmmQueueAndRun($this->marc);
    dmmQueueAndRun($this->ada);
    dmmQueueAndRun($this->ada);

    expect(array_map(static fn (Email $mail): string => $mail->getTo()[0]->getAddress(), dmmSent()))->toBe([$this->marc->email, $this->ada->email])
        ->and(MailDeliveryItem::query()->pluck('through_item_id')->all())->toBe([$message->id, $message->id]);
});

test('a message that an email carried waits no more, whatever the answer of the mail server was; one of an email that did not go waits (#1393)', function (string $status, int $mails) {
    $delivery = MailDelivery::query()->forceCreate(['kind' => 'direct_messages', 'user_id' => $this->ada->id, 'status' => $status, 'created_at' => now()->subDays(2)]);
    MailDeliveryItem::query()->create(['mail_delivery_id' => $delivery->id, 'conversation_id' => $this->talk->id, 'through_item_id' => $this->message->id]);

    dmmQueueAndRun($this->ada);

    expect(dmmSent())->toHaveCount($mails);
})->with([
    ['sent', 0],
    ['sending', 0],
    ['unsure', 0],
    ['failed', 1],
    ['skipped', 1],
]);

test('a message that the member read stays out of the email when another device marks an older one at the same moment (#1393)', function () {
    $second = waitingMessage($this->ada, $this->marc, ['body' => 'Second'], $this->talk);
    $mark = fn (ChatMessage $message) => app(MarksConversationsAsRead::class)->markAsRead($this->ada, $this->talk, ['message_cuid' => $message->cuid]);
    $isFirst = true;
    DB::connection()->beforeExecuting(function (string $query) use (&$isFirst, $mark, $second): void {
        if ($isFirst && str_starts_with($query, 'update "conversation_participants"')) {
            $isFirst = false;
            $mark($second);
        }
    });

    $mark($this->message);
    $mark($this->message);
    dmmQueueAndRun($this->ada);

    expect($isFirst)->toBeFalse()
        ->and($this->talk->participants()->whereKey($this->ada->id)->value('last_read_message_id'))->toBe($second->id)
        ->and(dmmSent())->toHaveCount(0);
});

test('an email takes the account, then the conversations in order, then the row that waits (#1393)', function () {
    $group = ($this->group)();
    // The oldest message is in the newest conversation
    $group->forceFill(['created_at' => now()->subHour()])->save();
    // A row that changed comes last in the table: the database gives the conversations in another order than their ids
    $this->talk->update(['last_message_at' => now()]);
    Mail::to($this->ada)->queue(new NeedsYou($this->ada));
    $order = [];
    DB::listen(static function (QueryExecuted $query) use (&$order): void {
        $step = match (1) {
            preg_match('/^select .* from "users" .* for no key update$/', $query->sql) => 'account',
            preg_match('/^insert into "mail_delivery_items"/', $query->sql) => 'conversations',
            preg_match('/notification_mail_waits.* for /', $query->sql), preg_match('/^(insert into|update|delete from) "?notification_mail_waits/', $query->sql) => 'waits',
            default => null,
        };
        $order = $step === null ? $order : [...$order, $step];
    });

    dmmRun();

    expect($order)->toBe(['account', 'conversations', 'waits'])
        ->and(dmmText())->toMatch('/Hello group.*Are you free on Monday/s')
        ->and(MailDeliveryItem::query()->orderBy('id')->pluck('conversation_id')->all())->toBe([$this->talk->id, $group->conversation_id]);
});

test('a message that comes while the email takes its items keeps its own moment (#1393)', function () {
    Mail::to($this->ada)->queue(new NeedsYou($this->ada));
    $isFirst = true;
    DB::connection()->beforeExecuting(function (string $query) use (&$isFirst): void {
        if ($isFirst && str_starts_with($query, 'insert into "mail_delivery_items"')) {
            $isFirst = false;
            app(SendsDirectMessages::class)->send($this->marc, $this->talk, ['body' => 'Later']);
        }
    });

    dmmRun();

    expect(dmmText())->not->toContain('Later')
        ->and(dmmWaits()[$this->ada->id])->toBe('2026-11-24T10:00:00Z');
});

test('a message without words has no empty quotes, and one with only a video says so (#1393)', function () {
    $this->message->update(['body' => '---', 'body_html' => '<hr />']);
    waitingMessage($this->ada, $this->marc, ['body' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'body_html' => Markdown::render('https://www.youtube.com/watch?v=dQw4w9WgXcQ')], $this->talk);

    dmmQueueAndRun($this->ada);

    expect(dmmText())->not->toContain('""')->toContain('"Video"')->toContain('Open the message from Marc: ');
});

test('after a clear refusal of the provider, the next try chooses again and can hold a newer message (#1393)', function () {
    $requests = dmmResend([dmmAnswer(422, ['statusCode' => 422, 'name' => 'validation_error', 'message' => 'No.']), dmmAnswer(200, ['id' => 'em-1'])]);
    dmmQueueAndRun($this->ada);
    $newer = waitingMessage($this->ada, $this->marc, ['body' => 'Newer words'], $this->talk);

    Carbon::setTestNow(now()->addMinutes(2));
    dmmRun();

    expect((string) $requests[1]['request']->getBody())->toContain('Newer words')
        ->and(MailDeliveryItem::query()->sole()->through_item_id)->toBe($newer->id);
});

test('after a lost answer, the next try holds the first items only, and less what the member may not have any more (#1393)', function (Closure $change, bool $isSame) {
    waitingReply($this->ada, $this->eve);
    $requests = dmmResend([new ConnectException('cURL error 28', new Request('POST', 'https://api.resend.com/emails'), null, ['errno' => 28]), dmmAnswer(200, ['id' => 'em-1'])]);
    dmmQueueAndRun($this->ada);
    expect(MailDelivery::query()->sole()->status)->toBe(KnowiiMailDeliveryStatus::Unsure);
    waitingMessage($this->ada, $this->marc, ['body' => 'Newer words'], $this->talk);
    ($this->group)();
    $change->call($this);

    Carbon::setTestNow(now()->addMinutes(2));
    dmmRun();

    $second = (string) $requests[1]['request']->getBody();
    expect($second)->toContain('I use one inbox')->not->toContain('Newer words')->not->toContain('Hello group')
        ->and($second === (string) $requests[0]['request']->getBody())->toBe($isSame)
        ->and(str_contains($second, 'Monday'))->toBe($isSame)
        ->and(MailDeliveryItem::query()->count())->toBe(2);
})->with([
    'nothing changed' => [fn () => null, true],
    'the message is read' => [fn () => dmmRead($this->talk, $this->ada, $this->message), false],
    'direct messages are off' => [fn () => dmmStop($this->ada, KnowiiNotificationEmailGroup::DirectMessages), false],
]);

// The load

test('one email needs the same number of queries for 1, 5 and 20 items, 35 at most, with messages too (#1393)', function (bool $withReplies) {
    $count = function (int $items) use ($withReplies): int {
        $reader = User::factory()->withUserProfile()->create();
        $first = waitingMessage($reader, $this->marc);
        $reply = $withReplies ? waitingReply($reader) : null;
        foreach ($items === 1 ? [] : range(2, $items) as $number) {
            $author = User::factory()->withUserProfile()->create();
            // Half of them in the first conversation, half in groups of their own
            waitingMessage($reader, $author, [], $number % 2 === 0 ? $first->conversation : $first->conversation->community, $number % 2 === 0 ? [] : [$this->eve]);
            if ($reply !== null) {
                Comment::factory()->onPost($reply->post)->create(['author_id' => $author->id, 'created_at' => now()->subMinutes(5)]);
            }
        }
        $mail = new NeedsYou(User::query()->findOrFail($reader->id));
        DB::flushQueryLog();
        DB::enableQueryLog();
        Mail::to($reader)->sendNow($mail);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $counts = array_map($count, [1, 5, 20]);

    expect(dmmSent())->toHaveCount(3)
        ->and(array_unique($counts))->toHaveCount(1)
        ->and($counts[0])->toBeLessThanOrEqual(35);
})->with(['messages only' => [false], 'replies and messages' => [true]]);
