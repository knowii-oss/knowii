<?php

use App\Contracts\Auth\SendsMagicLinks;
use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Contracts\CommunityMembers\InvitesCommunityMembers;
use App\Contracts\Users\ChangesEmailAddresses;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Http\Controllers\Inertia\MagicLinkController;
use App\Mail\MailBudgetAlert;
use App\Mail\NewReports;
use App\Mail\NotificationMail;
use App\Models\Community;
use App\Models\NotificationEmailChoice;
use App\Models\User;
use App\Notifications\ResetPasswordLink;
use App\Notifications\VerifyEmailAddress;
use App\Support\MailStopLink;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\Mime\Email;
use Tests\Fixtures\Mail\TestNotificationMail;

/*
 * The one-click stop of a notification email (#1478, ADR 0054, RFC 8058): the signed stop link, its page, the one-click POST
 * of a mail program, the undo, and the headers and the footer of a notification mail.
 */

beforeEach(function () {
    Carbon::setTestNow(CarbonImmutable::parse('2026-11-23T10:00:00Z'));
    config(['mail.default' => 'array']);
    $this->ada = User::factory()->withUserProfile()->create(['email' => 'ada@example.com']);
});

afterEach(function () {
    Carbon::setTestNow();
});

function msChoices(): int
{
    return NotificationEmailChoice::query()->count();
}

/**
 * The path and the query of a signed address, for a request of the test
 */
function msPath(string $url): string
{
    return Str::after($url, config()->string('app.url'));
}

/**
 * The link of an email with these groups, for this account
 */
function msLink(User $user, KnowiiNotificationEmailGroup ...$groups): string
{
    return MailStopLink::for($user, array_values($groups))->address();
}

/**
 * The address of the page after an action of the page: the button of the page, or its undo
 */
function msNext(TestResponse $response): string
{
    $next = $response->assertOk()->json('next');

    return is_string($next) ? msPath($next) : '';
}

/**
 * The press of the button of the page: the path of the page after it
 */
function msPress(string $url): string
{
    return msNext(test()->post(msPath($url), ['source' => 'page']));
}

/**
 * What the page says, without the values that every page shares
 *
 * @return array<string, mixed>
 */
function msPage(string $path): array
{
    $props = [];
    test()->get($path)->assertInertia(function (AssertableInertia $page) use (&$props) {
        $page->component('Mail/Stop');
        $props = array_intersect_key($page->toArray()['props'], array_flip(['state', 'groups', 'stopUrl', 'undoUrl', 'ownAccount', 'communityCuid']));
    });

    return $props;
}

/**
 * The values of a page with the cuid of its account and its signatures taken out
 *
 * @param  array<string, mixed>  $page
 * @return array<string, mixed>
 */
function msWithoutAccount(array $page): array
{
    return array_map(static fn (mixed $value): mixed => is_string($value) ? preg_replace('/(user|signature)=[^&]+/', '$1=x', $value) : $value, $page);
}

function msOneClick(string $url, bool $multipart = false): TestResponse
{
    return $multipart
        ? test()->call('POST', msPath($url), ['List-Unsubscribe' => 'One-Click'], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=x'])
        : test()->call('POST', msPath($url), [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], 'List-Unsubscribe=One-Click');
}

/**
 * @return list<Email>
 */
function msSent(): array
{
    $transport = Mail::mailer('array')->getSymfonyTransport();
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

// The routes

test('three routes without a sign-in: the limit per IP address, then the signature (#1478)', function () {
    foreach (['mail.stop.show' => 'GET', 'mail.stop.store' => 'POST', 'mail.stop.undo' => 'POST'] as $name => $method) {
        $route = Route::getRoutes()->getByName($name);
        expect($route)->not->toBeNull();
        $middleware = app('router')->gatherRouteMiddleware($route);
        $throttle = collect($middleware)->search(fn ($m) => is_string($m) && str_starts_with($m, ThrottleRequests::class));
        $signed = collect($middleware)->search(fn ($m) => is_string($m) && str_starts_with($m, ValidateSignature::class));

        expect($route->methods())->toContain($method)
            ->and($route->parameterNames())->toBe([])
            ->and($route->gatherMiddleware())->toContain('throttle:mail-stop')
            ->and($throttle)->toBeInt()
            ->and($signed)->toBeInt()
            ->and($throttle)->toBeLessThan($signed);
        foreach ($middleware as $name) {
            expect(is_string($name) ? $name : '')->not->toStartWith('auth')->not->toStartWith('ability')->not->toStartWith('verified');
        }
        if ($method === 'POST') {
            expect($middleware)->not->toContain(PreventRequestForgery::class)
                ->and($middleware)->not->toContain(StartSession::class);
        }
    }
});

// The page

test('the GET shows the confirm state and changes nothing (#1478)', function () {
    $url = msLink($this->ada, KnowiiNotificationEmailGroup::RepliesAndMentions);

    $this->get(msPath($url))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Mail/Stop')
            ->where('state', 'confirm')
            ->where('groups', ['replies_and_mentions'])
            ->where('stopUrl', $url)
            ->where('undoUrl', null)
            ->where('ownAccount', false)
            ->where('communityCuid', null));

    expect(msChoices())->toBe(0);
});

test('a link gives the same answers for every account: a new one, one that stopped the group with the link or in the settings, and one that does not exist (#1393)', function () {
    [$replies, $messages] = [KnowiiNotificationEmailGroup::RepliesAndMentions, KnowiiNotificationEmailGroup::DirectMessages];
    [$stopped, $settings] = User::factory()->count(2)->create()->all();
    msOneClick(msLink($stopped, $replies, $messages))->assertStatus(200);
    foreach ([$replies, $messages] as $group) {
        NotificationEmailChoice::query()->create(['user_id' => $settings->id, 'group' => $group, 'state' => NotificationEmailChoice::STATE_OFF]);
    }
    $cuids = [$this->ada->cuid, $stopped->cuid, $settings->cuid, 'nosuchaccountaaaaaaaaaaa'];

    $answers = array_map(static function (string $cuid) use ($replies, $messages): array {
        $url = (new MailStopLink($cuid, [$replies, $messages], 'somecommunityaaaaaaaaaaa'))->address();
        $opened = msPage(msPath($url));
        $done = msPage($next = msPress($url));
        $again = msPage(msPath($url));
        $undone = msPage($after = msNext(test()->post(msPath((string) $done['undoUrl']))));

        return array_map(msWithoutAccount(...), [$opened, $done, $again, $undone, [$next, $after]]);
    }, $cuids);

    expect($answers[1])->toBe($answers[0])
        ->and($answers[2])->toBe($answers[0])
        ->and($answers[3])->toBe($answers[0])
        ->and(array_column(array_slice($answers[0], 0, 4), 'state'))->toBe(['confirm', 'done', 'confirm', 'undone'])
        ->and(array_column(array_slice($answers[0], 0, 4), 'groups'))->toBe(array_fill(0, 4, ['replies_and_mentions', 'direct_messages']))
        ->and(array_column(array_slice($answers[0], 0, 4), 'ownAccount'))->toBe(array_fill(0, 4, false))
        ->and(array_column(array_slice($answers[0], 0, 4), 'communityCuid'))->toBe(array_fill(0, 4, null));
});

test('the done state knows the reader who is signed in to the account of the link, and gives this reader the community (#1393)', function () {
    $link = new MailStopLink($this->ada->cuid, [KnowiiNotificationEmailGroup::Events], 'somecommunityaaaaaaaaaaa');
    $done = msPath($link->result(MailStopLink::RESULT_STOPPED, now()));
    $visitor = msPage($done);
    expect([$visitor['ownAccount'], $visitor['communityCuid']])->toBe([false, null]);

    // Another account reads what a visitor reads
    $this->actingAs(User::factory()->create());
    expect(msPage($done))->toBe($visitor);

    $this->actingAs($this->ada);
    expect(msPage($done))->toBe(array_replace($visitor, ['ownAccount' => true, 'communityCuid' => 'somecommunityaaaaaaaaaaa']))
        // An email about several communities
        ->and(msPage(msPath(MailStopLink::for($this->ada, [KnowiiNotificationEmailGroup::Events])->result(MailStopLink::RESULT_STOPPED, now()))))->toMatchArray(['ownAccount' => true, 'communityCuid' => null]);
    // Only the done state asks
    foreach ([$link->address(), $link->result(MailStopLink::RESULT_UNDONE, now())] as $url) {
        expect(msPage(msPath($url)))->toMatchArray(['ownAccount' => false, 'communityCuid' => null]);
    }

    // The API of the pause and of the community asks for a verified address
    $this->ada->forceFill(['email_verified_at' => null])->save();
    expect(msPage($done))->toBe($visitor);
});

test('the page names no person, no address and no community (#1478)', function () {
    $c = communityWithMembers();
    $member = $c['member'];

    $html = $this->get(msPath(msLink($member, KnowiiNotificationEmailGroup::ImportantNews)))->assertOk()->getContent();

    expect($html)->not->toContain($member->email)
        ->and($html)->not->toContain($member->name)
        ->and($html)->not->toContain($c['community']->name);
});

// The one-click POST

test('the one-click POST stops the group, answers 200 with an empty body, sets no cookie and needs no CSRF token (#1478)', function (bool $multipart) {
    $url = msLink($this->ada, KnowiiNotificationEmailGroup::DirectMessages);

    $response = msOneClick($url, $multipart);

    $response->assertStatus(200);
    expect($response->getContent())->toBe('')
        ->and($response->headers->getCookies())->toBe([])
        ->and(NotificationEmailChoice::query()->sole()->group)->toBe(KnowiiNotificationEmailGroup::DirectMessages);

    // A second POST changes nothing
    msOneClick($url, $multipart)->assertStatus(200);
    expect(msChoices())->toBe(1);
})->with(['urlencoded' => false, 'multipart' => true]);

test('the stop sets the group off whatever state its row held (#1478)', function () {
    NotificationEmailChoice::query()->create(['user_id' => $this->ada->id, 'group' => KnowiiNotificationEmailGroup::WeeklySummary, 'state' => 'weekly']);

    msOneClick(msLink($this->ada, KnowiiNotificationEmailGroup::WeeklySummary))->assertStatus(200);

    expect(NotificationEmailChoice::query()->sole()->state)->toBe(NotificationEmailChoice::STATE_OFF);
});

test('a signed-in session does not change the one-click POST (#1478)', function () {
    $this->actingAs(User::factory()->create());

    msOneClick(msLink($this->ada, KnowiiNotificationEmailGroup::Events))->assertStatus(200);

    expect(NotificationEmailChoice::query()->sole()->user_id)->toBe($this->ada->id);
});

// The POST of the page and the undo

test('the button of the page stops and gives the address of the done state; the undo turns the group on again (#1478, #1393)', function () {
    $group = KnowiiNotificationEmailGroup::WeeklySummary;
    $link = MailStopLink::for($this->ada, [$group]);

    $next = msPress($link->address());
    expect($next)->toBe(msPath($link->result(MailStopLink::RESULT_STOPPED, now())))
        ->and(msChoices())->toBe(1);

    $done = msPage($next);
    expect($done)->toBe(['state' => 'done', 'groups' => ['weekly_summary'], 'stopUrl' => null, 'undoUrl' => $link->undo(now()), 'ownAccount' => false, 'communityCuid' => null]);

    $next = msNext($this->post(msPath($link->undo(now()))));
    expect($next)->toBe(msPath($link->result(MailStopLink::RESULT_UNDONE, now())))
        ->and(msChoices())->toBe(0)
        ->and(msPage($next))->toBe(['state' => 'undone', 'groups' => ['weekly_summary'], 'stopUrl' => null, 'undoUrl' => null, 'ownAccount' => false, 'communityCuid' => null]);
});

test('the link of the email asks again after a stop, and the address of a result for 24 hours only (#1393)', function () {
    $link = MailStopLink::for($this->ada, [KnowiiNotificationEmailGroup::Events], $community = communityWithMembers()['community']);
    $confirm = ['state' => 'confirm', 'groups' => ['events'], 'stopUrl' => $link->address(), 'undoUrl' => null, 'ownAccount' => false, 'communityCuid' => null];
    expect($link->address())->toContain('community='.$community->cuid);

    $done = msPress($link->address());
    $undone = msPath($link->result(MailStopLink::RESULT_UNDONE, now()));
    expect(msPage(msPath($link->address())))->toBe($confirm);

    Carbon::setTestNow(CarbonImmutable::parse('2026-11-24T09:59:59Z'));
    expect(msPage($done)['state'])->toBe('done')
        ->and(msPage($undone)['state'])->toBe('undone');
    // "Undo" is for 24 hours after the stop, and not after the last look at the page
    expect(msPage($done)['undoUrl'])->toBe($link->undo(CarbonImmutable::parse('2026-11-23T10:00:00Z')));
    Carbon::setTestNow(CarbonImmutable::parse('2026-11-24T10:00:00Z'));
    expect(msPage($done))->toBe($confirm)
        ->and(msPage($undone))->toBe($confirm);

    // A result without a moment, or that does not exist
    foreach ([['result' => 'stopped'], ['result' => 'stopped', 'at' => 'now'], ['result' => 'nothing', 'at' => now()->getTimestamp()]] as $parameters) {
        $url = URL::signedRoute('mail.stop.show', ['user' => $this->ada->cuid, 'group' => 'events', 'community' => $community->cuid] + $parameters);
        expect(msPage(msPath($url)))->toBe($confirm);
    }
});

// Who stopped the group, and the state before (#1393, ADR 0084)

/**
 * The state and the state before of the row of a group, and whether a link stopped it. Null without a row
 *
 * @return array{string, string|null, bool}|null
 */
function msRow(User $user, KnowiiNotificationEmailGroup $group): ?array
{
    $row = NotificationEmailChoice::query()->where('user_id', $user->id)->where('group', $group->value)->first();

    return $row === null ? null : [$row->state, $row->state_before, $row->stopped_by_link_at !== null];
}

function msUndo(User $user, KnowiiNotificationEmailGroup ...$groups): TestResponse
{
    // The undo of a stop of this moment
    return test()->post(msPath(MailStopLink::for($user, array_values($groups))->undo(now())))->assertOk()->assertJsonStructure(['next']);
}

test('the undo gives back the state before the stop: the default, or another state (#1393)', function () {
    [$summary, $events] = [KnowiiNotificationEmailGroup::WeeklySummary, KnowiiNotificationEmailGroup::Events];
    NotificationEmailChoice::query()->create(['user_id' => $this->ada->id, 'group' => $summary, 'state' => 'weekly']);

    msOneClick(msLink($this->ada, $summary, $events))->assertStatus(200);
    expect(msRow($this->ada, $summary))->toBe(['off', 'weekly', true])
        ->and(msRow($this->ada, $events))->toBe(['off', null, true]);

    // A second click keeps the first state and the first moment
    Carbon::setTestNow(now()->addHour());
    msOneClick(msLink($this->ada, $summary, $events))->assertStatus(200);
    expect(msRow($this->ada, $summary))->toBe(['off', 'weekly', true])
        ->and(NotificationEmailChoice::query()->where('stopped_by_link_at', '2026-11-23 10:00:00')->count())->toBe(2);

    msUndo($this->ada, $summary, $events);
    expect(msRow($this->ada, $summary))->toBe(['weekly', null, false])
        ->and(msRow($this->ada, $events))->toBeNull();
});

test('the address after the undo holds the moment of the undo, and not the one of the stop: it shows the result for 24 hours from then (#1393)', function () {
    $link = MailStopLink::for($this->ada, [KnowiiNotificationEmailGroup::Events]);
    $done = msPage(msPress($link->address()));
    Carbon::setTestNow(CarbonImmutable::parse('2026-11-23T15:30:00Z'));

    $undone = msNext($this->post(msPath((string) $done['undoUrl'])));

    expect($undone)->toBe(msPath($link->result(MailStopLink::RESULT_UNDONE, CarbonImmutable::parse('2026-11-23T15:30:00Z'))));
    Carbon::setTestNow(CarbonImmutable::parse('2026-11-24T15:29:59Z'));
    expect(msPage($undone)['state'])->toBe('undone');
    Carbon::setTestNow(CarbonImmutable::parse('2026-11-24T15:30:00Z'));
    expect(msPage($undone)['state'])->toBe('confirm');
});

test('a group that is off in the settings stays off: a stop and an undo of a link do not change it (#1393)', function () {
    [$replies, $messages] = [KnowiiNotificationEmailGroup::RepliesAndMentions, KnowiiNotificationEmailGroup::DirectMessages];
    NotificationEmailChoice::query()->create(['user_id' => $this->ada->id, 'group' => $messages, 'state' => NotificationEmailChoice::STATE_OFF]);

    // A mail with both groups: the undo gives back the one that the link stopped
    msOneClick(msLink($this->ada, $replies, $messages))->assertStatus(200);
    expect(msRow($this->ada, $messages))->toBe(['off', null, false]);
    msUndo($this->ada, $replies, $messages);
    expect(msRow($this->ada, $messages))->toBe(['off', null, false])
        ->and(msRow($this->ada, $replies))->toBeNull();
});

test('the undo works for 24 hours after the stop: an old address answers 410, and an old stop stays (#1393)', function () {
    $group = KnowiiNotificationEmailGroup::Events;
    msOneClick(msLink($this->ada, $group))->assertStatus(200);
    $undo = MailStopLink::for($this->ada, [$group])->undo(now());

    Carbon::setTestNow(CarbonImmutable::parse('2026-11-24T10:00:00Z'));
    $response = $this->post(msPath($undo))->assertStatus(410);
    expect($response->getContent())->toBe('');
    // A second press now does not make the first stop younger
    msPress(msLink($this->ada, $group));
    msUndo($this->ada, $group);
    expect(msRow($this->ada, $group))->toBe(['off', null, true]);

    Carbon::setTestNow(CarbonImmutable::parse('2026-11-24T09:59:59Z'));
    msNext($this->post(msPath($undo)));
    expect(msRow($this->ada, $group))->toBeNull();
});

test('an old undo address answers the same when it has nothing to undo any more: the row decides in the 24 hours, the address after them (#1393)', function () {
    $undo = MailStopLink::for($this->ada, [KnowiiNotificationEmailGroup::Events])->undo(now());
    // The stop came back later than this address: the address is too old for it
    Carbon::setTestNow(CarbonImmutable::parse('2026-11-24T12:00:00Z'));
    msOneClick(msLink($this->ada, KnowiiNotificationEmailGroup::Events))->assertStatus(200);

    $this->post(msPath($undo))->assertStatus(410);

    expect(msRow($this->ada, KnowiiNotificationEmailGroup::Events))->toBe(['off', null, true]);
    // An undo address without a moment is not valid
    $this->post(msPath(URL::signedRoute('mail.stop.undo', ['user' => $this->ada->cuid, 'group' => 'events'])))->assertStatus(403);
});

test('an undo address that is used again, or after a new choice, does nothing (#1393)', function () {
    $group = KnowiiNotificationEmailGroup::WeeklySummary;
    msOneClick(msLink($this->ada, $group))->assertStatus(200);
    NotificationEmailChoice::query()->update(['state' => 'daily', 'stopped_by_link_at' => null, 'state_before' => null]);

    msUndo($this->ada, $group);

    expect(msRow($this->ada, $group))->toBe(['daily', null, false]);
});

test('the stop changes the account of the link only (#1393)', function () {
    $other = User::factory()->create();
    $group = KnowiiNotificationEmailGroup::Events;
    msOneClick(msLink($other, $group))->assertStatus(200);
    msOneClick(msLink($this->ada, $group))->assertStatus(200);

    msUndo($this->ada, $group);

    expect(msRow($this->ada, $group))->toBeNull()
        ->and(msRow($other, $group))->toBe(['off', null, true]);
});

test('one list of groups has one address, whatever the order in the link, and a link without an account is not valid (#1393)', function () {
    $address = MailStopLink::for($this->ada, [KnowiiNotificationEmailGroup::RepliesAndMentions, KnowiiNotificationEmailGroup::DirectMessages])->address();
    $other = URL::signedRoute('mail.stop.show', ['user' => $this->ada->cuid, 'group' => 'direct_messages,replies_and_mentions']);
    expect($other)->not->toBe($address)
        ->and(msPage(msPath($other))['groups'])->toBe(['replies_and_mentions', 'direct_messages'])
        ->and(msPage(msPath($other))['stopUrl'])->toBe($address);

    $this->get(msPath(URL::signedRoute('mail.stop.show', ['user' => '', 'group' => 'events'])))->assertForbidden();
});

test('a signed address with a group that does not exist is not valid (#1393)', function () {
    foreach (['events,nothing', '', 'events,'] as $value) {
        $url = URL::signedRoute('mail.stop.show', ['user' => $this->ada->cuid, 'group' => $value]);

        $this->get(msPath($url))->assertStatus(403)->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'invalid'));
        msOneClick($url)->assertStatus(403);
    }
    expect(msChoices())->toBe(0);
});

// A link that is not valid

test('a changed user or group gives 403: the page in its not valid state for the GET, an empty body for a POST, and nothing changes (#1478)', function (string $from, string $to, string $route) {
    $url = $route === 'undo'
        ? MailStopLink::for($this->ada, [KnowiiNotificationEmailGroup::Events])->undo(now())
        : msLink($this->ada, KnowiiNotificationEmailGroup::Events);
    NotificationEmailChoice::query()->create(['user_id' => $this->ada->id, 'group' => KnowiiNotificationEmailGroup::Events, 'state' => NotificationEmailChoice::STATE_OFF]);
    $changed = str_replace($from, $to, $url);
    expect($changed)->not->toBe($url);

    if ($route === 'show') {
        $this->get(msPath($changed))
            ->assertStatus(403)
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Mail/Stop')->where('state', 'invalid')->where('groups', []));
        $response = msOneClick($changed);
    } else {
        $response = $this->post(msPath($changed));
    }

    $response->assertStatus(403);
    expect($response->getContent())->toBe('')
        ->and(NotificationEmailChoice::query()->sole()->state)->toBe('off');
})->with([
    'the user' => ['user=', 'user=x', 'show'],
    'the group' => ['group=events', 'group=important_news', 'show'],
    'the group of the undo' => ['group=events', 'group=important_news', 'undo'],
    'the signature' => ['signature=', 'signature=0', 'show'],
]);

test('the not valid state is the page in production too, not the general error page (#1478)', function () {
    configuredInstance();
    app()->detectEnvironment(fn () => 'production');

    $this->get('/mail/stop?user=x&group=events&signature=0')
        ->assertStatus(403)
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Mail/Stop')->where('state', 'invalid'));
    expect($this->call('POST', '/mail/stop?user=x&group=events&signature=0')->getContent())->toBe('');
});

test('a valid link of an account that does not exist writes nothing (#1478)', function () {
    $link = new MailStopLink('nosuchaccountaaaaaaaaaaa', [KnowiiNotificationEmailGroup::Events]);

    msOneClick($link->address())->assertStatus(200);
    msPress($link->address());
    msNext($this->post(msPath($link->undo(now()))));

    expect(msChoices())->toBe(0);
});

test('the three routes share a limit per IP address: the 601st call in a minute gives 429, also with bad signatures (#1478, #1393)', function () {
    // 597 calls of this address before, then one of each route
    RateLimiter::increment(md5('mail-stop'.'mail-stop:127.0.0.1'), 60, 597);
    $this->get('/mail/stop?user=x&group=events&signature=bad1')->assertStatus(403);
    $this->call('POST', '/mail/stop?user=x&group=events&signature=bad2')->assertStatus(403);
    $this->call('POST', '/mail/stop/undo?user=x&group=events&signature=bad3')->assertStatus(403);

    $this->get('/mail/stop?user=x&group=events&signature=bad4')->assertStatus(429);
    msOneClick(msLink($this->ada, KnowiiNotificationEmailGroup::Events))->assertStatus(429);
    expect(msChoices())->toBe(0);
});

test('a mailbox provider stops the emails of 200 members from one address in one minute (#1393)', function () {
    $users = User::factory()->count(200)->create();

    foreach ($users as $user) {
        msOneClick(msLink($user, KnowiiNotificationEmailGroup::RepliesAndMentions))->assertStatus(200);
    }

    expect(msChoices())->toBe(200);
});

test('one link has a limit of its own, from any address: the 11th call in a minute gives 429, and another link works (#1393)', function () {
    $url = msLink($this->ada, KnowiiNotificationEmailGroup::Events);
    for ($i = 0; $i < 10; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.$i]);
        msOneClick($url)->assertStatus(200);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.99']);
    msOneClick($url)->assertStatus(429);
    msOneClick(msLink($this->ada, KnowiiNotificationEmailGroup::DirectMessages))->assertStatus(200);
});

test('a link of another key of the application works while that key is a previous key (#1478)', function () {
    $url = msLink($this->ada, KnowiiNotificationEmailGroup::Events);
    $old = config()->string('app.key');
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$old]]);

    msOneClick($url)->assertStatus(200);
});

// The headers and the footer

test('a notification mail has the one-click headers: the signed link of its group, from APP_URL, equal to its footer link (#1478)', function () {
    config(['queue.default' => 'database']);
    Mail::to($this->ada)->queue(new TestNotificationMail('Hello', $this->ada, KnowiiNotificationEmailGroup::Events));

    // The queued job holds no link
    $payload = (string) DB::table('jobs')->where('queue', 'mail')->value('payload');
    expect($payload)->not->toContain('mail/stop')->and($payload)->not->toContain('signature=');

    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'mail', '--sleep' => 0]);

    $message = msSent()[0];
    $link = msLink($this->ada, KnowiiNotificationEmailGroup::Events);
    expect($message->getHeaders()->get('List-Unsubscribe')?->getBodyAsString())->toBe('<'.$link.'>')
        ->and($message->getHeaders()->get('List-Unsubscribe-Post')?->getBodyAsString())->toBe('List-Unsubscribe=One-Click')
        ->and($link)->toStartWith(config()->string('app.url').'/mail/stop?')
        ->and((string) $message->getHtmlBody())->toContain('href="'.e($link).'"')
        ->and((string) $message->getTextBody())->toContain('Stop emails like this: '.$link);
});

test('the footer: the links as a list, then the operator and the postal address; the plain text in the same order (#1478)', function () {
    config(['legal.operator' => 'Example Operator SRL', 'legal.postal_address' => '1 Example Street, 1000 Brussels, Belgium']);

    Mail::to($this->ada)->send(new TestNotificationMail('Hello', $this->ada));

    $message = msSent()[0];
    $html = (string) $message->getHtmlBody();
    $settings = route('profile.notifications');
    expect($html)->toMatch('#<ul>\s*<li><a href="[^"]+">Stop emails like this</a></li>\s*<li><a href="'.preg_quote($settings, '#').'">Settings</a></li>\s*</ul>\s*<p>Example Operator SRL, 1 Example Street, 1000 Brussels, Belgium</p>#');

    $lines = array_values(array_filter(explode("\n", (string) $message->getTextBody()), fn (string $line) => trim($line) !== ''));
    expect($lines)->toBe([
        'Hello',
        'Stop emails like this: '.msLink($this->ada, KnowiiNotificationEmailGroup::RepliesAndMentions),
        'Settings: '.$settings,
        'Example Operator SRL, 1 Example Street, 1000 Brussels, Belgium',
    ]);

    config(['legal.postal_address' => '']);
    Mail::to($this->ada)->send(new TestNotificationMail('Hello', $this->ada));
    expect((string) msSent()[1]->getHtmlBody())->toContain('<p>Example Operator SRL</p>');
});

test('a mail with two groups has one stop link for each in its footer, and its header stops both (#1393)', function () {
    $community = Community::factory()->create();
    Mail::to($this->ada)->send(new TestNotificationMail('Hello', $this->ada, KnowiiNotificationEmailGroup::DirectMessages, KnowiiNotificationEmailGroup::RepliesAndMentions, $community));

    $message = msSent()[0];
    $link = fn (KnowiiNotificationEmailGroup ...$groups): string => MailStopLink::for($this->ada, array_values($groups), $community)->address();
    [$replies, $messages] = [KnowiiNotificationEmailGroup::RepliesAndMentions, KnowiiNotificationEmailGroup::DirectMessages];
    expect($message->getHeaders()->get('List-Unsubscribe')?->getBodyAsString())->toBe('<'.$link($replies, $messages).'>')
        ->and((string) $message->getTextBody())->toContain('Stop emails about replies and mentions: '.$link($replies)."\n".'Stop emails about direct messages: '.$link($messages)."\nSettings: ")
        ->and((string) $message->getHtmlBody())->toContain('<a href="'.e($link($messages)).'">Stop emails about direct messages</a>')
        ->and((string) $message->getTextBody())->not->toContain('Stop emails like this');
});

test('no other mail has the one-click headers: every mail class that is not a notification mail, the email about new reports (#1480), and the two notifications (#1478)', function () {
    foreach (glob(dirname(__DIR__, 2).'/app/Mail/*.php') ?: [] as $file) {
        $class = 'App\\Mail\\'.basename($file, '.php');
        // The email about new reports has no group, so it has nothing to stop
        if ($class === NotificationMail::class || (is_subclass_of($class, NotificationMail::class) && $class !== NewReports::class)) {
            continue;
        }
        $reflection = new ReflectionClass($class);
        if ($reflection->isAbstract()) {
            // A base has no mail of its own: the classes that extend it are in this folder too
            continue;
        }
        $mail = $reflection->newInstanceWithoutConstructor();
        $headers = method_exists($mail, 'headers') ? $mail->headers()->text : [];
        expect(array_keys($headers))->not->toContain('List-Unsubscribe')->not->toContain('List-Unsubscribe-Post');
    }

    // Each of them, sent as the application sends it
    $c = communityWithMembers();
    $unverified = User::factory()->unverified()->create(['email' => 'grace@example.com']);
    app(SendsMagicLinks::class)->send(['email' => 'ada@example.com']);
    app(InvitesCommunityMembers::class)->invite($c['owner'], $c['community'], ['email' => 'new@example.com', 'role' => KnowiiCommunityMemberRole::Member->value]);
    app(TransfersCommunityOwnership::class)->transfer($c['owner'], $c['community'], ['member' => $c['admin']->cuid, 'password' => 'password']);
    app(ChangesEmailAddresses::class)->request($this->ada, 'ada.new@example.com');
    Mail::to('ops@example.com')->send(new MailBudgetAlert(CarbonImmutable::parse('2026-11-01'), 80, 100, 80, 'count', 95, null));
    $unverified->notify(new VerifyEmailAddress);
    $this->ada->notify(new ResetPasswordLink('a-token'));
    Password::broker();

    $sent = msSent();
    expect(count($sent))->toBe(7);
    foreach ($sent as $message) {
        expect($message->getHeaders()->has('List-Unsubscribe'))->toBeFalse()
            ->and($message->getHeaders()->has('List-Unsubscribe-Post'))->toBeFalse();
    }
});

test('the stop link and the headers work with the mailer log and smtp, without the provider (#1478)', function (string $mailer) {
    config(['mail.default' => $mailer, 'services.resend.webhook_secret' => '']);

    msOneClick(msLink($this->ada, KnowiiNotificationEmailGroup::Events))->assertStatus(200);
    expect(msChoices())->toBe(1)
        ->and((new TestNotificationMail('Hello', $this->ada))->headers()->text)->toHaveKey('List-Unsubscribe');
})->with(['log', 'smtp']);

// The sign-in form

test('the answer of the sign-in link form has the help line, the same for every address (#1478)', function () {
    $response = $this->post('/login/link', ['email' => 'nobody@example.com']);

    expect(session('status'))->toEndWith("\n".MagicLinkController::HELP_LINE)
        ->and(MagicLinkController::HELP_LINE)->toBe('No email after a few minutes? Look in your spam folder, then ask again. An address that refused our mail before can need a second try.');
    $response->assertRedirect(route('login'));
});
