<?php

use App\Contracts\Auth\SendsMagicLinks;
use App\Contracts\Mail\ChecksMailBudgets;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiMailKind;
use App\Mail\IllegalContentReported;
use App\Models\MailDelivery;
use App\Models\NotificationEmailSetting;
use App\Models\User;
use App\Support\ResendClient;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Transport\ResendTransport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\Transport\FailoverTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\Fixtures\Mail\LosingTransport;
use Tests\Fixtures\Mail\ScriptedMailServer;
use Tests\Fixtures\Mail\TestNotificationMail;

/*
 * One notification mail at most when the answer of the mail provider does not arrive (#1393, ADR 0084): the idempotency key
 * of the mail, what each answer means, and the next try. The HTTP handler is a fake: the tests never call the network. The
 * jobs run through the `database` queue and a real worker.
 */

beforeEach(function () {
    Carbon::setTestNow(CarbonImmutable::parse('2026-12-25T10:00:00Z'));
    config(['queue.default' => 'database', 'mail.default' => 'resend', 'services.resend.key' => 're_test_key', 'mail.queue' => 'mail', 'mail.rate_limit_per_second' => 0]);
    $this->ada = User::factory()->create(['email' => 'ada@example.com']);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * The mailer `resend` gives these answers, one for each request. The list that comes back gets each request
 *
 * @param  list<Response|Throwable|Closure(): Response>  $answers
 * @return ArrayObject<int, array{request: Request, options: array<string, mixed>}>
 */
function miAnswers(array $answers): ArrayObject
{
    $requests = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler($answers));
    $stack->push(Middleware::history($requests));
    Mail::extend('resend', static fn () => new ResendTransport(ResendClient::withKey('re_test_key', $stack)));
    Mail::purge('resend');

    return $requests;
}

/**
 * @param  array<string, mixed>  $body
 */
function miJson(int $status, array $body): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
}

function miError(int $status, string $name): Response
{
    return miJson($status, ['statusCode' => $status, 'name' => $name, 'message' => 'The provider says no.']);
}

function miNoAnswer(int $errno): ConnectException
{
    return new ConnectException("cURL error {$errno}", new Request('POST', 'https://api.resend.com/emails'), null, ['errno' => $errno]);
}

function miRunWorker(): void
{
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'mail', '--sleep' => 0, '--tries' => 3]);
}

function miStatus(): KnowiiMailDeliveryStatus
{
    return MailDelivery::query()->sole()->status;
}

// The key

test('a notification mail gives its key to the provider as the option of the request, and no header of it stays in the mail (#1393)', function () {
    $requests = miAnswers([miJson(200, ['id' => 'em-1'])]);
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));

    miRunWorker();

    $row = MailDelivery::query()->sole();
    $body = json_decode((string) $requests[0]['request']->getBody(), true);
    expect($requests[0]['request']->getHeaderLine('Idempotency-Key'))->toBe($row->cuid)
        ->and(array_keys($body['headers']))->toContain('X-Knowii-Delivery', 'List-Unsubscribe')->not->toContain('Resend-Idempotency-Key')
        ->and($row->status)->toBe(KnowiiMailDeliveryStatus::Sent)
        ->and($row->provider_email_id)->toBe('em-1');
});

test('no lock and no transaction is open during the call to the provider (#1393)', function () {
    $level = null;
    miAnswers([function () use (&$level): Response {
        $level = DB::transactionLevel();

        return miJson(200, ['id' => 'em-1']);
    }]);
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));
    $before = DB::transactionLevel();

    miRunWorker();

    expect($level)->toBe($before)
        ->and(miStatus())->toBe(KnowiiMailDeliveryStatus::Sent);
});

test('account mail has no key (#1393)', function () {
    config(['queue.default' => 'sync']);
    $requests = miAnswers([miJson(200, ['id' => 'em-1'])]);

    app(SendsMagicLinks::class)->send(['email' => 'ada@example.com']);

    expect($requests)->toHaveCount(1)
        ->and($requests[0]['request']->hasHeader('Idempotency-Key'))->toBeFalse()
        ->and(miStatus())->toBe(KnowiiMailDeliveryStatus::Sent);
});

test('the mail of a transport without keys has no header of a key (#1393)', function () {
    config(['mail.default' => 'array']);
    Mail::to($this->ada)->sendNow(new TestNotificationMail('Hello', $this->ada));

    $message = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    expect($message->getHeaders()->has('Resend-Idempotency-Key'))->toBeFalse();
});

test('the application gives the mailer resend its own client, with a limit of 5 seconds to connect and 20 in total (#1393)', function () {
    $transport = Mail::mailer('resend')->getSymfonyTransport();
    expect($transport)->toBeInstanceOf(ResendTransport::class)
        ->and((fn () => $this->resend)->call($transport))->toBeInstanceOf(ResendClient::class);

    $requests = miAnswers([miJson(200, ['id' => 'em-1'])]);
    Mail::to($this->ada)->sendNow(new TestNotificationMail('Hello', $this->ada));
    expect($requests[0]['options']['connect_timeout'])->toBe(5)
        ->and($requests[0]['options']['timeout'])->toBe(20);
});

// What an answer means

test('the mail did not go: the row is failed, and the next try sends the mail (#1393)', function (Response|Throwable $answer) {
    $requests = miAnswers([$answer, miJson(200, ['id' => 'em-1'])]);
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));

    miRunWorker();
    expect(miStatus())->toBe(KnowiiMailDeliveryStatus::Failed)
        ->and(DB::table('jobs')->count())->toBe(1);

    Carbon::setTestNow(now()->addMinutes(2));
    miRunWorker();
    expect(miStatus())->toBe(KnowiiMailDeliveryStatus::Sent)
        ->and($requests)->toHaveCount(2);
})->with([
    'a mail that is not valid' => [fn () => miError(422, 'validation_error')],
    'too many requests' => [fn () => miError(429, 'rate_limit_exceeded')],
    'a key without the right' => [fn () => miError(401, 'restricted_api_key')],
    'the name of the host is not found' => [fn () => miNoAnswer(6)],
    'no connection' => [fn () => miNoAnswer(7)],
    'no TLS' => [fn () => miNoAnswer(35)],
    // The provider knows the key of a mail that it refused before: nothing went
    'the key of another content, without a lost answer before' => [fn () => miError(409, 'invalid_idempotent_request')],
]);

test('the answer is lost: the row is unsure, and the next try gives the same key (#1393)', function (Response|Throwable $answer) {
    $requests = miAnswers([$answer, miJson(200, ['id' => 'em-1'])]);
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));

    miRunWorker();
    expect(miStatus())->toBe(KnowiiMailDeliveryStatus::Unsure)
        ->and(DB::table('jobs')->count())->toBe(1);

    Carbon::setTestNow(now()->addMinutes(2));
    miRunWorker();
    $row = MailDelivery::query()->sole();
    expect($row->status)->toBe(KnowiiMailDeliveryStatus::Sent)
        ->and($row->provider_email_id)->toBe('em-1')
        ->and($requests)->toHaveCount(2)
        ->and($requests[0]['request']->getHeaderLine('Idempotency-Key'))->toBe($row->cuid)
        ->and($requests[1]['request']->getHeaderLine('Idempotency-Key'))->toBe($row->cuid);
})->with([
    'a timeout' => [fn () => miNoAnswer(28)],
    'an empty answer' => [fn () => miNoAnswer(52)],
    'a closed connection' => [fn () => new RequestException('cURL error 56', new Request('POST', 'https://api.resend.com/emails'), null, null, ['errno' => 56])],
    'an error of the provider' => [fn () => miError(500, 'internal_server_error')],
    'a service that is not available' => [fn () => miError(503, 'service_unavailable')],
    'the timeout of the provider' => [fn () => miError(408, 'request_timeout')],
    'an error without a status' => [fn () => miJson(400, ['name' => 'validation_error', 'message' => 'No.'])],
    'a page in place of an answer' => [fn () => new Response(502, ['Content-Type' => 'text/html'], '<h1>Bad gateway</h1>')],
    'an answer that is cut' => [fn () => new Response(200, ['Content-Type' => 'application/json'], '{"id": "em-')],
    'an answer without an id' => [fn () => miJson(200, [])],
    'the first request still runs' => [fn () => miError(409, 'concurrent_idempotent_requests')],
]);

test('after a lost answer, the key of another content ends the tries: nobody knows if the first mail went, so the row stays unsure (#1393)', function () {
    Log::spy();
    $requests = miAnswers([miNoAnswer(28), miError(409, 'invalid_idempotent_request')]);
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));

    miRunWorker();
    Carbon::setTestNow(now()->addMinutes(2));
    miRunWorker();

    $row = MailDelivery::query()->sole();
    expect($row->status)->toBe(KnowiiMailDeliveryStatus::Unsure)
        ->and($row->sent_at)->toBeNull()
        ->and($requests)->toHaveCount(2)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []) => str_contains($message, 'knows its key with another content') && $context === ['delivery' => $row->cuid])->once();
});

test('a refusal after a lost answer says nothing about the first try: the row stays unsure, also when every try failed (#1393)', function () {
    $requests = miAnswers([miNoAnswer(28), miError(429, 'rate_limit_exceeded'), miError(422, 'validation_error')]);
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));

    foreach (range(1, 3) as $try) {
        miRunWorker();
        expect(miStatus())->toBe(KnowiiMailDeliveryStatus::Unsure);
        Carbon::setTestNow(now()->addMinutes(31));
    }

    expect($requests)->toHaveCount(3)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(1);
});

test('a refusal for a quota after a lost answer holds the other mail, and the row stays unsure (#1393)', function () {
    miAnswers([miNoAnswer(28), miError(429, 'daily_quota_exceeded')]);
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));

    miRunWorker();
    Carbon::setTestNow(now()->addMinutes(2));
    miRunWorker();

    expect(miStatus())->toBe(KnowiiMailDeliveryStatus::Unsure)
        ->and(DB::table('mail_usage_months')->value('held_until'))->toBe('2026-12-26 00:00:00')
        ->and(DB::table('jobs')->count())->toBe(0);
});

test('the choices count for the next try of a mail whose answer is lost too: it does not go, and it stays counted (#1393)', function () {
    Log::spy();
    $requests = miAnswers([miNoAnswer(28), miJson(200, ['id' => 'em-1'])]);
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));
    miRunWorker();
    NotificationEmailSetting::factory()->pausedUntil(now()->addDay())->create(['user_id' => $this->ada->id]);

    Carbon::setTestNow(now()->addMinutes(2));
    miRunWorker();

    expect($requests)->toHaveCount(1)
        ->and(miStatus())->toBe(KnowiiMailDeliveryStatus::Unsure)
        ->and(DB::table('jobs')->count())->toBe(0);
    // The log never says that this mail was not sent: nobody knows it
    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []) => $message === 'A notification mail is not tried again: an earlier try can have sent it' && ($context['reason'] ?? null) === 'paused')->once();
    Log::shouldNotHaveReceived('info', fn (string $message) => str_contains($message, 'is not sent'));
});

test('the hold of the budget ends the tries of a mail whose answer is lost: the row stays unsure, and the log says it (#1393)', function () {
    Log::spy();
    $requests = miAnswers([miNoAnswer(28), miJson(200, ['id' => 'em-1'])]);
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));
    miRunWorker();
    app(ChecksMailBudgets::class)->holdUntil(CarbonImmutable::parse('2027-01-01T00:00:00Z'), 'monthly_quota_exceeded');

    Carbon::setTestNow(now()->addMinutes(2));
    miRunWorker();

    expect($requests)->toHaveCount(1)
        ->and(miStatus())->toBe(KnowiiMailDeliveryStatus::Unsure);
    Log::shouldHaveReceived('info')->withArgs(fn (string $message) => $message === 'A notification mail is not tried again: an earlier try can have sent it, and the mail budget of the month holds notification mail')->once();
    Log::shouldNotHaveReceived('info', fn (string $message) => str_contains($message, 'is not sent'));
});

test('a mail whose answer is lost does not count against its own next try (#1393)', function () {
    miAnswers([miNoAnswer(28), miJson(200, ['id' => 'em-1'])]);
    // The second email of the day: its next try is not a third one
    MailDelivery::query()->create(['kind' => KnowiiMailKind::DirectMessages, 'user_id' => $this->ada->id, 'status' => KnowiiMailDeliveryStatus::Sent, 'claimed_at' => now()->subHour()]);
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));

    miRunWorker();
    Carbon::setTestNow(now()->addMinutes(2));
    miRunWorker();

    expect(MailDelivery::query()->latest('id')->first()?->status)->toBe(KnowiiMailDeliveryStatus::Sent);
});

// A transport without keys

/**
 * The mailer `smtp` with a transport that throws this error, and counts its mails
 *
 * @return ArrayObject<int, int>
 */
function miSmtpThrows(Throwable $error): ArrayObject
{
    $tries = new ArrayObject;
    config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'throwing']]);
    Mail::extend('throwing', static fn () => new class($error, $tries) extends AbstractTransport
    {
        public function __construct(private readonly Throwable $error, private readonly ArrayObject $tries)
        {
            parent::__construct();
        }

        protected function doSend(SentMessage $message): void
        {
            $this->tries->append(1);

            throw $this->error;
        }

        public function __toString(): string
        {
            return 'throwing';
        }
    });
    Mail::purge('smtp');

    return $tries;
}

test('a transport without keys: a lost answer is final, the mail is not sent again (#1393)', function () {
    $lines = [];
    Log::listen(function (MessageLogged $line) use (&$lines): void {
        $lines[] = $line->message.' '.json_encode(array_map(static fn ($value) => $value instanceof Throwable ? (string) $value : $value, $line->context));
    });
    // The text of the error names the recipient
    $tries = miSmtpThrows(new TransportException('No answer for <ada@example.com>.'));
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));
    $job = (array) DB::table('jobs')->sole();
    unset($job['id']);

    miRunWorker();
    expect(miStatus())->toBe(KnowiiMailDeliveryStatus::Unsure)
        ->and($tries)->toHaveCount(1)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);

    // The log says it, and never holds the text of the error
    expect(implode("\n", $lines))->toContain('The answer to a notification mail did not arrive')->not->toContain('ada@example.com');

    // Also when the job runs again
    DB::table('jobs')->insert($job);
    miRunWorker();
    expect($tries)->toHaveCount(1)
        ->and(miStatus())->toBe(KnowiiMailDeliveryStatus::Unsure);
});

test('a mail server that cannot be reached took nothing: the row is failed, and the job tries again (#1393)', function () {
    // The real SMTP transport, on a port of this machine where nothing listens
    config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1]]);
    Mail::purge('smtp');
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));

    miRunWorker();

    expect(miStatus())->toBe(KnowiiMailDeliveryStatus::Failed)
        ->and(DB::table('jobs')->count())->toBe(1);
});

/**
 * The mailer `smtp` with the real SMTP transport and this server
 */
function miMailServer(TransportInterface $transport): void
{
    config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'scripted']]);
    Mail::extend('scripted', static fn () => $transport);
    Mail::purge('smtp');
}

test('a mail server that ends the conversation before the content took nothing: the row is failed, and the next try sends the mail (#1393)', function (array $answers) {
    miMailServer(ScriptedMailServer::transport([$answers, ['220 hello', '250 hello', ...ScriptedMailServer::TAKES_THE_MAIL]], 'mailer'));
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));

    miRunWorker();
    expect(miStatus())->toBe(KnowiiMailDeliveryStatus::Failed)
        ->and(DB::table('jobs')->count())->toBe(1);

    Carbon::setTestNow(now()->addMinutes(2));
    miRunWorker();
    expect(miStatus())->toBe(KnowiiMailDeliveryStatus::Sent);
})->with([
    'the sign-in is refused' => [['220 hello', '250-hello', '250 AUTH PLAIN', '535 no', '250 ok']],
    'the sign-in is refused for now' => [['220 hello', '250-hello', '250 AUTH PLAIN', '454 later', '250 ok']],
    'too busy at the greeting' => [['421 too busy']],
    'closed before the greeting' => [[]],
    'closed after the greeting' => [['220 hello']],
    'closed after the sender' => [[...ScriptedMailServer::HELLO, '250 ok']],
]);

test('a mail server that closed the connection between two mails took nothing of the second one (#1393)', function () {
    miMailServer(ScriptedMailServer::transport([[...ScriptedMailServer::HELLO, ...ScriptedMailServer::TAKES_THE_MAIL], [...ScriptedMailServer::HELLO, ...ScriptedMailServer::TAKES_THE_MAIL]]));
    Mail::to($this->ada)->queue(new TestNotificationMail('One', $this->ada));
    miRunWorker();
    expect(miStatus())->toBe(KnowiiMailDeliveryStatus::Sent);

    $other = User::factory()->create();
    Mail::to($other)->queue(new TestNotificationMail('Two', $other));
    miRunWorker();
    $second = MailDelivery::query()->where('user_id', $other->id)->sole();
    expect($second->status)->toBe(KnowiiMailDeliveryStatus::Failed);

    Carbon::setTestNow(now()->addMinutes(2));
    miRunWorker();
    expect($second->refresh()->status)->toBe(KnowiiMailDeliveryStatus::Sent);
});

test('a mail server that closes the connection after the content can have taken the mail: the row is unsure, and no other try (#1393)', function () {
    miMailServer(ScriptedMailServer::transport([[...ScriptedMailServer::HELLO, '250 ok', '250 ok', '354 go'], [...ScriptedMailServer::HELLO, ...ScriptedMailServer::TAKES_THE_MAIL]]));
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));

    miRunWorker();

    expect(miStatus())->toBe(KnowiiMailDeliveryStatus::Unsure)
        ->and(DB::table('jobs')->count())->toBe(0);
});

test('a mail server that closes the connection of a restart took the mail before it: the row is unsure, and no other try (#1393)', function () {
    $transport = ScriptedMailServer::transport([[...ScriptedMailServer::HELLO, ...ScriptedMailServer::TAKES_THE_MAIL, '221 bye'], []]);
    // The transport restarts the connection after each mail, at the end of the send
    $transport->setRestartThreshold(1);
    miMailServer($transport);
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));

    miRunWorker();

    expect(miStatus())->toBe(KnowiiMailDeliveryStatus::Unsure)
        ->and(DB::table('jobs')->count())->toBe(0);
});

test('a list of mailers: a server that closes before its greeting says nothing about a lost answer of the first one (#1393)', function () {
    miSmtpThrows(new TransportException('No answer.'));
    $lost = Mail::mailer('smtp')->getSymfonyTransport();
    miMailServer(new FailoverTransport([$lost, ScriptedMailServer::transport([[]])]));
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));

    miRunWorker();

    expect(miStatus())->toBe(KnowiiMailDeliveryStatus::Unsure)
        ->and(DB::table('jobs')->count())->toBe(0);
});

test('a list of mailers: the refusal of the last one says nothing about a lost answer of the first one (#1393)', function () {
    miSmtpThrows(new TransportException('No answer.'));
    $lost = Mail::mailer('smtp')->getSymfonyTransport();
    miMailServer(new FailoverTransport([$lost, ScriptedMailServer::transport([['220 hello', '250-hello', '250 AUTH PLAIN', '535 no', '250 ok']], 'mailer')]));
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));

    miRunWorker();

    expect(miStatus())->toBe(KnowiiMailDeliveryStatus::Unsure)
        ->and(DB::table('jobs')->count())->toBe(0);
});

test('a mail that cannot be built was never handed over: the row is failed (#1393)', function () {
    $requests = miAnswers([miJson(200, ['id' => 'em-1'])]);
    $mail = new class('Hello', $this->ada) extends TestNotificationMail
    {
        public function build(): static
        {
            throw new RuntimeException('A view is missing');
        }
    };

    expect(fn () => Mail::to($this->ada)->sendNow($mail))->toThrow(RuntimeException::class, 'A view is missing')
        ->and(miStatus())->toBe(KnowiiMailDeliveryStatus::Failed)
        ->and($requests)->toHaveCount(0);
});

// The mail to the operator about a report "Against the law" (#1480): the same claim

function miIllegal(): void
{
    config(['mail.queue' => 'default']);
    Mail::to('operator@example.com')->queue((new IllegalContentReported('Notes', 'post', 'https://knowii.test/a-post', 'item-cuid', 'It threatens me.', 'case-cuid'))->recordDelivery());
}

function miRunDefault(): void
{
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'default', '--sleep' => 0, '--tries' => 3]);
}

test('the mail to the operator goes once, also when its job runs again (#1480)', function () {
    $requests = miAnswers([miJson(200, ['id' => 'em-1']), miJson(200, ['id' => 'em-2'])]);
    miIllegal();
    $job = (array) DB::table('jobs')->sole();
    miRunDefault();
    DB::table('jobs')->insert($job);
    miRunDefault();

    $body = json_decode((string) $requests[0]['request']->getBody(), true);
    expect($requests)->toHaveCount(1)
        ->and($body['to'])->toBe(['operator@example.com'])
        ->and(miStatus())->toBe(KnowiiMailDeliveryStatus::Sent)
        ->and(DB::table('jobs')->count())->toBe(0);
});

test('a lost answer to the mail to the operator: the next try gives the same key (#1480)', function () {
    $requests = miAnswers([miNoAnswer(28), miJson(200, ['id' => 'em-1'])]);
    miIllegal();
    miRunDefault();
    expect(miStatus())->toBe(KnowiiMailDeliveryStatus::Unsure);
    Carbon::setTestNow(now()->addMinutes(2));
    miRunDefault();

    $cuid = MailDelivery::query()->sole()->cuid;
    expect(miStatus())->toBe(KnowiiMailDeliveryStatus::Sent)
        ->and($requests)->toHaveCount(2)
        ->and($requests[0]['request']->getHeaderLine('Idempotency-Key'))->toBe($cuid)
        ->and($requests[1]['request']->getHeaderLine('Idempotency-Key'))->toBe($cuid);
});

test('a lost answer of a mail server to the mail to the operator: it is not sent again (#1480)', function () {
    $taken = new ArrayObject;
    Mail::extend('losing', static fn () => new LosingTransport($taken));
    config(['mail.mailers.losing' => ['transport' => 'losing'], 'mail.default' => 'losing']);
    miIllegal();
    miRunDefault();

    expect($taken)->toHaveCount(1)
        ->and(miStatus())->toBe(KnowiiMailDeliveryStatus::Unsure)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});
