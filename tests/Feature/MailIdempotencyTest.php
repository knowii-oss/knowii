<?php

use App\Contracts\Auth\SendsMagicLinks;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiMailKind;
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
use Illuminate\Mail\Transport\ResendTransport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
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
 * @param  list<Response|Throwable>  $answers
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

test('after a lost answer, the key of another content means that the first mail went: sent, and no other try (#1393)', function () {
    $requests = miAnswers([miNoAnswer(28), miError(409, 'invalid_idempotent_request')]);
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));

    miRunWorker();
    Carbon::setTestNow(now()->addMinutes(2));
    miRunWorker();

    $row = MailDelivery::query()->sole();
    expect($row->status)->toBe(KnowiiMailDeliveryStatus::Sent)
        ->and($row->sent_at?->equalTo(now()))->toBeTrue()
        ->and($requests)->toHaveCount(2)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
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
    $requests = miAnswers([miNoAnswer(28), miJson(200, ['id' => 'em-1'])]);
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));
    miRunWorker();
    NotificationEmailSetting::factory()->pausedUntil(now()->addDay())->create(['user_id' => $this->ada->id]);

    Carbon::setTestNow(now()->addMinutes(2));
    miRunWorker();

    expect($requests)->toHaveCount(1)
        ->and(miStatus())->toBe(KnowiiMailDeliveryStatus::Unsure)
        ->and(DB::table('jobs')->count())->toBe(0);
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
    $tries = miSmtpThrows(new TransportException('Connection to "mail.example.com:587" timed out.'));
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada));
    $job = (array) DB::table('jobs')->sole();
    unset($job['id']);

    miRunWorker();
    expect(miStatus())->toBe(KnowiiMailDeliveryStatus::Unsure)
        ->and($tries)->toHaveCount(1)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);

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
