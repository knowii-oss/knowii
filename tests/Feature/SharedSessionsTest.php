<?php

use App\ApiRoutes;
use App\Contracts\Auth\EndsOtherSessions;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityVisibility;
use App\Http\Controllers\Inertia\InviteLinkController;
use App\Http\Controllers\Inertia\OpenIdConnectController;
use App\Http\Middleware\EndOutdatedSessions;
use App\Models\InviteLink;
use App\Models\User;
use App\Support\Sessions\SharedEncryptedStore;
use App\Support\Sessions\SharedSessions;
use App\Support\Sessions\SharedStore;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;

/*
 * The requests of one browser that run at the same time (#1391, ADR 0062): each one writes in the session only what it changed, so the
 * link, the page after the sign-in, a message for the next page and a proof stay as the last request that touched them left them.
 */

beforeEach(function () {
    config(['session.driver' => 'database']);
    $this->id = Str::random(40);
});

/**
 * A request of the browser of the test: it read the session, and it did not end yet
 */
function sessionOfARequest(?string $id = null): Store
{
    $session = (new SharedSessions(app()))->driver();
    $session->setId($id ?? test()->id);
    $session->start();

    return $session;
}

function errorsOfAForm(): ViewErrorBag
{
    return (new ViewErrorBag)->put('default', new MessageBag(['name' => 'The name is needed.']));
}

/**
 * @param  array<string, mixed>  $values
 */
function sessionHolds(array $values): void
{
    $session = sessionOfARequest();
    $session->put($values);
    $session->save();
}

test('a request that ends late takes nothing back of what another one wrote or removed', function (bool $isEncrypted) {
    config(['session.encrypt' => $isEncrypted]);
    sessionHolds(['url.intended' => '/community/a', 'proof' => ['at' => 1, 'user' => 'ada']]);
    $late = sessionOfARequest();
    expect($late)->toBeInstanceOf($isEncrypted ? SharedEncryptedStore::class : SharedStore::class);

    $other = sessionOfARequest();
    $other->put(InviteLinkController::SESSION_KEY, 'the hash of the link');
    $other->put('url.intended', '/invite');
    $other->forget('proof');
    $other->save();
    $late->put('mine', 'too');
    $late->save();

    $now = sessionOfARequest();
    expect($now->get(InviteLinkController::SESSION_KEY))->toBe('the hash of the link')
        ->and($now->get('url.intended'))->toBe('/invite')
        ->and($now->has('proof'))->toBeFalse()
        ->and($now->get('mine'))->toBe('too')
        ->and($now->token())->toBe($late->token());
})->with(['encrypted' => true, 'plain' => false]);

test('a request that writes the value that it read changes nothing, and for a changed value the last one wins', function () {
    sessionHolds(['version' => 1, 'place' => 'a']);
    $late = sessionOfARequest();
    $other = sessionOfARequest();
    $other->put(['version' => 2, 'place' => 'b']);
    $other->save();
    $late->put(['version' => 1, 'place' => 'c']);
    $late->save();

    expect(sessionOfARequest()->only(['version', 'place']))->toBe(['version' => 2, 'place' => 'c']);
});

test('a request removes the value that it read, and never a newer one', function (Closure $remove) {
    sessionHolds(['link' => 'old', 'gone' => 'old']);
    $late = sessionOfARequest();
    $other = sessionOfARequest();
    $other->put('link', 'new');
    $other->save();
    $remove($late, 'link');
    $remove($late, 'gone');
    $late->save();

    $now = sessionOfARequest();
    expect($now->get('link'))->toBe('new')->and($now->has('gone'))->toBeFalse();
})->with([
    'forget' => [fn (Store $session, string $key) => $session->forget([$key])],
    'pull' => [fn (Store $session, string $key) => $session->pull($key)],
    'remove' => [fn (Store $session, string $key) => $session->remove($key)],
]);

test('a message for the next page waits for that page, and then it goes', function () {
    sessionHolds(['flash' => 'none']);
    $late = sessionOfARequest();
    $form = sessionOfARequest();
    $form->flash('joined', 'You joined');
    $form->save();
    $late->flash('other', 'Saved');
    $late->save();

    $page = sessionOfARequest();
    expect($page->get('joined'))->toBe('You joined')->and($page->get('other'))->toBe('Saved');
    $page->save();

    $now = sessionOfARequest();
    expect($now->has('joined'))->toBeFalse()->and($now->has('other'))->toBeFalse()
        ->and($now->get('_flash'))->toBe(['old' => [], 'new' => []]);
});

test('a request that emptied the session, or that has a new one, writes all of it', function () {
    sessionHolds(['url.intended' => '/community/a']);
    $signIn = sessionOfARequest();
    $signOut = sessionOfARequest();
    $signIn->put('account', 'ada');
    $signIn->regenerate(true);
    $signIn->save();
    $late = sessionOfARequest($signIn->getId());
    expect($late->only(['url', 'account']))->toBe(['url' => ['intended' => '/community/a'], 'account' => 'ada']);

    // The session of before the sign-in stays away, also when a request of it ends now
    foreach ([1, 2] as $write) {
        $signOut->put('account', "ada {$write}");
        $signOut->save();
    }
    expect(DB::table('sessions')->where('payload', '!=', base64_encode('replaced'))->pluck('id')->all())->toBe([$signIn->getId()]);

    $late->flush();
    $late->put('account', 'ben');
    $late->save();
    $now = sessionOfARequest($signIn->getId());
    expect($now->get('account'))->toBe('ben')->and($now->has('url'))->toBeFalse();
});

test('a second write of one request keeps what came between', function () {
    $request = sessionOfARequest();
    $request->put('first', 1);
    $request->save();
    sessionHolds(['between' => 2]);
    $request->put('last', 3);
    $request->save();

    expect(sessionOfARequest()->only(['first', 'between', 'last']))->toBe(['first' => 1, 'between' => 2, 'last' => 3]);
});

test('a second write after a sign-in keeps what came between too', function () {
    sessionHolds(['start' => 0]);
    $signIn = sessionOfARequest();
    $signIn->regenerate(true);
    $signIn->save();
    $between = sessionOfARequest($signIn->getId());
    $between->put('between', 1);
    $between->save();
    $signIn->put('last', 2);
    $signIn->save();

    expect(sessionOfARequest($signIn->getId())->only(['start', 'between', 'last']))->toBe(['start' => 0, 'between' => 1, 'last' => 2]);
});

test('a second write of a request that emptied the session, or that has a new one, puts its changes on the session of now', function () {
    sessionHolds(['start' => 0]);
    $request = sessionOfARequest();
    $request->flush();
    $request->save();
    sessionHolds(['between' => 1]);
    $request->put('last', 2);
    $request->save();
    expect(sessionOfARequest()->only(['start', 'between', 'last']))->toBe(['between' => 1, 'last' => 2]);

    $request->regenerate(true);
    $request->save();
    DB::table('sessions')->delete();
    $request->put('last', 3);
    $request->save();
    expect(DB::table('sessions')->count())->toBe(0);
});

test('a value from before the start of the session, and one with the name of an enum, are changes of the request too', function () {
    sessionHolds(['start' => 0]);
    $request = (new SharedSessions(app()))->driver();
    $request->setId($this->id);
    $request->put('early', 1);
    $request->start();
    $request->put(KnowiiCommunityVisibility::Public, 2);
    $request->save();

    expect(sessionOfARequest()->only(['start', 'early', KnowiiCommunityVisibility::Public->value]))->toBe(['start' => 0, 'early' => 1, KnowiiCommunityVisibility::Public->value => 2]);
});

test('two first requests with one id make one session with both values', function () {
    $one = sessionOfARequest();
    $two = sessionOfARequest();
    $one->put('one', 1);
    $two->put('two', 2);
    $one->save();
    $two->save();

    expect(sessionOfARequest()->only(['one', 'two']))->toBe(['one' => 1, 'two' => 2])->and(DB::table('sessions')->count())->toBe(1);
});

test('a session that is over gives nothing to a request that ends after it', function () {
    sessionHolds(['url.intended' => '/community/a']);
    DB::table('sessions')->update(['last_activity' => now()->subMinutes(config()->integer('session.lifetime') + 1)->getTimestamp()]);
    sessionHolds(['mine' => 1]);

    expect(sessionOfARequest()->only(['url', 'mine']))->toBe(['mine' => 1]);
});

test('the same message once more waits for its page too, when another page took the first one away', function (Closure $say) {
    $form = sessionOfARequest();
    $form->flash('status', 'Saved');
    $form->flash('errors', errorsOfAForm());
    $form->save();
    $page = sessionOfARequest();
    $again = sessionOfARequest();
    $page->save();
    $say($again);
    $again->save();

    $next = sessionOfARequest();
    expect($next->get('status'))->toBe('Saved')->and($next->get('errors')->first('name'))->toBe('The name is needed.');
    $next->save();
    expect(sessionOfARequest()->hasAny(['status', 'errors']))->toBeFalse();
})->with([
    'said again' => [function (Store $session): void {
        $session->flash('status', 'Saved');
        $session->flash('errors', errorsOfAForm());
    }],
    'keep' => [fn (Store $session) => $session->keep(['status', 'errors'])],
    'reflash' => [fn (Store $session) => $session->reflash()],
]);

test('a kept message never takes the place of a newer one', function () {
    sessionHolds([]);
    $form = sessionOfARequest();
    $form->flash('status', 'Saved');
    $form->save();
    $keeps = sessionOfARequest();
    $other = sessionOfARequest();
    $other->flash('status', 'Sent');
    $other->save();
    $keeps->keep(['status']);
    $keeps->save();

    expect(sessionOfARequest()->get('status'))->toBe('Sent');
});

test('a session whose time ends while a request runs goes on with that request', function () {
    // One second is left: a slow machine takes none of it
    $this->freezeTime();
    sessionHolds(['account' => 'ada']);
    $this->travel(config()->integer('session.lifetime') * 60 - 1)->seconds();
    $request = sessionOfARequest();
    $this->travel(5)->seconds();
    $request->put('mine', 1);
    $request->save();

    $now = sessionOfARequest();
    expect($now->only(['account', 'mine']))->toBe(['account' => 'ada', 'mine' => 1])->and($now->token())->toBe($request->token());
});

test('a request of a sign-in that ended writes nothing in a new session with the same id', function () {
    $account = Auth::guard('web')->getName();
    sessionHolds([$account => 7]);
    $late = sessionOfARequest();
    $signOut = sessionOfARequest();
    $signOut->invalidate();
    $signOut->save();
    sessionHolds(['visitor' => 1]);
    $row = DB::table('sessions')->where('id', $this->id)->sole();

    $late->put('mine', 1);
    $late->save();
    expect(DB::table('sessions')->where('id', $this->id)->sole())->toEqual($row);
    $late->put('mine', 2);
    $late->save();
    expect(DB::table('sessions')->where('id', $this->id)->sole())->toEqual($row);
});

test('every method of the framework that changes the session is one that WritesOnlyItsChanges knows', function () {
    $store = new ReflectionClass(Store::class);
    $lines = file((string) $store->getFileName()) ?: [];
    $writers = collect($store->getMethods())
        ->filter(fn (ReflectionMethod $method): bool => $method->getFileName() === $store->getFileName() && str_contains(implode('', array_slice($lines, (int) $method->getStartLine() - 1, (int) $method->getEndLine() - (int) $method->getStartLine() + 1)), '$this->attributes'))
        ->map(fn (ReflectionMethod $method): string => $method->getName())->sort()->values()->all();

    // all, except, get, only and save read. A new name here: see whether WritesOnlyItsChanges has to notice its change
    expect($writers)->toBe(['all', 'except', 'flush', 'forget', 'get', 'loadSession', 'only', 'prepareErrorBagForSerialization', 'pull', 'put', 'remove', 'save']);
});

test('a write waits for the write of another request, and keeps it', function () {
    withoutTestTransaction(function (): void {
        try {
            sessionHolds(['start' => 0]);
            $late = null;
            changesAtTheSameMoment(
                function (): void {
                    sessionHolds(['link' => 'the hash']);
                },
                function () use (&$late): void {
                    // Read before the first one ended
                    $late ??= sessionOfARequest();
                    $late->put('late', 1);
                    $late->save();
                },
                '/^select \* from "sessions".* for update$/',
            );

            expect(sessionOfARequest()->only(['start', 'link', 'late']))->toBe(['start' => 0, 'link' => 'the hash', 'late' => 1]);
        } finally {
            DB::table('sessions')->delete();
        }
    });
});

test('the link that a person opens while another request of the page still runs works', function () {
    useSessionDriver('database');
    $c = communityWithMembers();
    $c['community']->forceFill(['name' => 'Writers Club', 'visibility' => KnowiiCommunityVisibility::Public, 'join_policy' => KnowiiCommunityJoinPolicy::Open])->save();
    $link = InviteLink::factory()->create(['community_id' => $c['community']->id]);
    // The other request opens the link while this one runs
    Route::middleware('web')->get('/_test/runs', function () use ($link): string {
        sessionHolds([InviteLinkController::SESSION_KEY => InviteLink::hashToken($link->token)]);

        return 'done';
    });
    sessionHolds(['start' => 0]);
    $cookies = [config()->string('session.cookie') => $this->id];

    browserWith($cookies)->get('/_test/runs')->assertOk();
    browserWith($cookies)->get('/invite')->assertOk()->assertSee('Writers Club');
});

// ---------------------------------------------------------------------------------------------------------------------
// The cookies of an answer
// ---------------------------------------------------------------------------------------------------------------------

/**
 * One request of the browser of the test, with something that happens while it runs, on a page or on a route of the API
 *
 * @param  ?Closure(): void  $meanwhile
 * @param  array<string, string>|null  $cookies  null: the browser has the id of the test
 */
function requestThatRuns(?Closure $meanwhile = null, ?array $cookies = null, string $group = 'web'): TestResponse
{
    useSessionDriver(config()->string('session.driver'));
    Route::middleware($group)->get('/_test/runs-'.$group, function () use ($meanwhile): string {
        $meanwhile?->__invoke();

        return 'done';
    });

    return browserWith($cookies ?? [config()->string('session.cookie') => test()->id])
        ->withHeaders(['Referer' => config('app.url')])->get('/_test/runs-'.$group)->assertOk();
}

/**
 * @return list<string> the names of the cookies of a session that the answer sends: `session` (of a visitor), `account` (of a sign-in) and
 *                      `token`, with "no " before the ones that it takes away
 */
function sessionCookiesSentBy(TestResponse $response): array
{
    $sent = [];
    foreach (['session' => config()->string('session.cookie'), 'account' => SharedSessions::accountCookie(), 'token' => 'XSRF-TOKEN'] as $word => $name) {
        $cookie = $response->getCookie($name, false);
        if ($cookie !== null) {
            $sent[] = $cookie->isCleared() ? "no {$word}" : $word;
        }
    }

    return $sent;
}

/**
 * Another request of the browser gives it a new id
 *
 * @param  array<string, mixed>  $values
 */
function sessionGetsANewId(array $values = []): string
{
    $session = sessionOfARequest();
    $session->regenerate(true);
    $session->put($values);
    $session->save();

    return $session->getId();
}

test('a request whose session was replaced leaves the browser the cookies of its new session, and writes nothing', function (array $before, bool $isOver, bool $isRead, string $group) {
    sessionHolds($before);
    if ($isOver) {
        DB::table('sessions')->update(['last_activity' => now()->subMinutes(config()->integer('session.lifetime') + 1)->getTimestamp()]);
    }
    $replace = function (): void {
        sessionGetsANewId();
        // The browser can send the old id more than once
        sessionHolds(['more' => 1]);
        session()->put('mine', 1);
        Cookie::queue(Cookie::forget(Auth::guard('web')->getRecallerName()));
    };
    if (! $isRead) {
        sessionGetsANewId();
    }
    $response = requestThatRuns($replace, group: $group);

    expect($response->headers->getCookies())->toBe([])
        ->and((array) DB::table('sessions')->where('id', $this->id)->sole())->toMatchArray(['user_id' => null, 'ip_address' => null, 'user_agent' => null, 'payload' => base64_encode('replaced')]);
})->with([
    'a visitor' => [[], false, true],
    'a signed-in person' => [['login_web_test' => 7], false, true],
    'a session whose time was over' => [[], true, true],
    'a request that the server reads after it' => [[], false, false],
])->with(['web', 'api']);

test('the id of before is free again after a minute', function () {
    $this->freezeTime();
    sessionHolds(['place' => 'a']);
    sessionGetsANewId();
    $this->travel(59)->seconds();
    expect(sessionCookiesSentBy(requestThatRuns()))->toBe([]);

    $this->travel(2)->seconds();
    expect(sessionCookiesSentBy(requestThatRuns()))->toBe(['session', 'token'])->and(sessionOfARequest()->all())->not->toHaveKey('place');
});

test('an answer gives the browser the session that it goes on with', function (Closure $cookies, ?Closure $meanwhile, string $group) {
    sessionHolds(['place' => 'a']);
    $response = requestThatRuns($meanwhile, $cookies($this->id), $group);

    expect(sessionCookiesSentBy($response))->toBe(['session', 'token']);
    $now = sessionOfARequest($response->getCookie(config()->string('session.cookie'))->getValue());
    expect($now->token())->toBe($response->getCookie('XSRF-TOKEN')->getValue());
})->with([
    'the same session' => [fn (string $id) => [config()->string('session.cookie') => $id], null],
    'a new id from the request itself' => [fn (string $id) => [config()->string('session.cookie') => $id], fn () => session()->regenerate(true)],
    'a sign-out by the request itself' => [fn (string $id) => [config()->string('session.cookie') => $id], fn () => [session()->invalidate(), session()->regenerateToken()]],
    'a first visit' => [fn () => [], null],
    'a cookie that is no id' => [fn () => [config()->string('session.cookie') => 'x'], null],
])->with(['web', 'api']);

test('a session whose time is over starts again with its id, and the browser gets its cookies', function () {
    sessionHolds(['place' => 'a']);
    DB::table('sessions')->update(['last_activity' => now()->subMinutes(config()->integer('session.lifetime') + 1)->getTimestamp()]);
    $response = requestThatRuns();

    expect(sessionCookiesSentBy($response))->toBe(['session', 'token'])->and(sessionOfARequest()->has('place'))->toBeFalse()
        ->and(sessionOfARequest()->token())->toBe($response->getCookie('XSRF-TOKEN')->getValue());
});

test('a session that the clean-up deleted starts again with its id', function () {
    $response = requestThatRuns();

    expect(sessionCookiesSentBy($response))->toBe(['session', 'token'])->and(sessionOfARequest()->token())->toBe($response->getCookie('XSRF-TOKEN')->getValue());
});

test('a session that is deleted while a request runs is not made again', function (array $before) {
    sessionHolds($before);
    $response = requestThatRuns(function (): void {
        DB::table('sessions')->delete();
        session()->put('mine', 1);
    });

    expect(sessionCookiesSentBy($response))->toBe([])->and(DB::table('sessions')->count())->toBe(0);
})->with(['a visitor' => [['place' => 'a']], 'a signed-in person' => [['login_web_test' => 7]]]);

test('a browser that has the cookies of its session gets them again only after a twelfth of their time', function (string $group) {
    $this->freezeTime();
    $cookies = fn (TestResponse $response): array => [config()->string('session.cookie') => $response->getCookie(config()->string('session.cookie'))->getValue(), 'XSRF-TOKEN' => $response->getCookie('XSRF-TOKEN')->getValue()];
    config(['session.lifetime' => 120]);
    $has = $cookies(requestThatRuns(null, [], $group));

    // An answer that a sign-in overtakes then has no cookies to bring back
    expect(sessionCookiesSentBy(requestThatRuns(null, $has, $group)))->toBe([]);
    $this->travel(599)->seconds();
    expect(sessionCookiesSentBy(requestThatRuns(null, $has, $group)))->toBe([]);
    $this->travel(1)->seconds();
    expect($cookies(requestThatRuns(null, $has, $group)))->toBe($has)
        ->and(sessionCookiesSentBy(requestThatRuns(null, $has, $group)))->toBe([]);

    // A browser that lost one of them, or whose session has another token by now, gets both at once
    expect(sessionCookiesSentBy(requestThatRuns(null, array_slice($has, 0, 1), $group)))->toBe(['session', 'token'])
        ->and(sessionCookiesSentBy(requestThatRuns(fn () => session()->regenerateToken(), $has, $group)))->toBe(['session', 'token'])
        ->and(sessionCookiesSentBy(requestThatRuns(null, $has, $group)))->toBe(['session', 'token'])
        ->and(sessionCookiesSentBy(requestThatRuns(fn () => session()->regenerate(true), $has, $group)))->toBe(['session', 'token']);
})->with(['web', 'api']);

test('a write in the middle of a request keeps the messages of this page and of the next one', function () {
    sessionHolds([]);
    tap(sessionOfARequest(), function (Store $form): void {
        $form->flash('status', 'Saved');
        $form->flash('errors', errorsOfAForm());
    })->save();
    $request = sessionOfARequest();
    $request->flash('next', 'Sent');
    $request->put('early', 1);
    $request->saveNow();

    expect(sessionOfARequest()->get('early'))->toBe(1)->and($request->isStarted())->toBeTrue()
        ->and($request->get('status'))->toBe('Saved')->and($request->get('errors')->first('name'))->toBe('The name is needed.');
    $request->save();
    $next = sessionOfARequest();
    expect($next->get('next'))->toBe('Sent')->and($next->hasAny(['status', 'errors']))->toBeFalse();
});

/**
 * A request that reads the session of the person before a change of their sessions, and their account after it
 *
 * @param  array<string, string>  $cookies
 */
function requestAcrossTheChange(User $user, array $cookies, bool $isNewId, bool $isNewHash, string $address): TestResponse
{
    $browser = browserWith($cookies)->withHeaders(['Referer' => config('app.url')]);
    $isDone = false;
    User::retrieved(function (User $read) use ($user, $isNewId, $isNewHash, $cookies, &$isDone): void {
        if ($isDone || $read->id !== $user->id) {
            return;
        }
        $isDone = true;
        $values = ['session_version' => $user->sessionVersion() + 1, 'password' => $isNewHash ? Hash::make('password') : $user->password];
        User::query()->whereKey($user->id)->toBase()->update($values);
        $read->forceFill($values)->syncOriginal();
        $session = sessionOfARequest(reset($cookies));
        if ($isNewId) {
            $session->migrate(true);
        }
        $session->put(EndOutdatedSessions::SESSION_KEY, $values['session_version']);
        foreach (['web', 'sanctum'] as $guard) {
            $session->put("password_hash_{$guard}", Auth::guard('web')->hashPasswordForCookie($values['password']));
        }
        $session->save();
        test()->id = $session->getId();
    });

    try {
        return $browser->get($address);
    } finally {
        User::flushEventListeners();
        User::clearBootedModels();
    }
}

test('the end of the other sessions and the session that goes on are stored together', function (array $with, bool $hasPassword) {
    useSessionDriver('database');
    $user = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $cookies = signInWithForm($user)['session'];
    if (! $hasPassword) {
        User::query()->whereKey($user->id)->toBase()->update(['password' => null]);
    }
    Route::middleware('web')->get('/_test/ends', function () use ($with): array {
        $account = Auth::guard('web')->user();
        app(EndsOtherSessions::class)->endFor($account, $with);

        // What another request of the browser reads before this one ends
        return [sessionOfARequest(session()->getId())->get(EndOutdatedSessions::SESSION_KEY), $account->fresh()->sessionVersion()];
    });

    browserWith($cookies)->get('/_test/ends')->assertOk()->assertExactJson([1, 1]);
})->with([
    'the same id' => [[], true],
    'a new id' => [['password' => 'a new hash'], true],
    'an account without a password' => [[], false],
]);

test('the browser that changed its sessions stays signed in, whatever else it asked at that moment', function (bool $isNewId, bool $isNewHash, string $address) {
    useSessionDriver('database');
    $user = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $signIn = signInWithForm($user, remember: true);
    // The check of the password knows the session
    browserWith($signIn['session'])->withHeaders(['Referer' => config('app.url')])->get($address)->assertOk();

    $answer = requestAcrossTheChange($user, [...$signIn['session'], ...$signIn['remember']], $isNewId, $isNewHash, $address);

    $goesOn = [config()->string('session.cookie') => $this->id];
    $isAnswered = $answer->isOk();
    expect($isAnswered)->toBe(! $isNewId && ! $isNewHash)
        ->and($isAnswered ? [] : $answer->headers->getCookies())->toBe([]);
    browserWith($goesOn)->withHeaders(['Referer' => config('app.url')])->get($address)->assertOk();
})->with([
    'a second factor' => [false, false],
    'sign out of the other browsers' => [false, true],
    'a new password' => [true, true],
])->with([
    'a page' => '/user/profile',
    'the API' => fn () => ApiRoutes::path(ApiRoutes::USER),
]);

test('two first visits at once get a session each', function () {
    $ids = [];
    $second = null;
    $first = requestThatRuns(function () use (&$second): void {
        $second ??= tap((new SharedSessions(app()))->driver(), function (Store $session): void {
            $session->start();
            $session->save();
        });
    }, []);

    expect(sessionCookiesSentBy($first))->toBe(['session', 'token'])
        ->and(DB::table('sessions')->pluck('id')->sort()->values()->all())->toBe(collect([$second->getId(), $first->getCookie(config()->string('session.cookie'))->getValue()])->sort()->values()->all());
});

/**
 * What a browser holds after an answer to a first visit, which it sent without any cookie: the cookies of a visitor
 *
 * @return array<string, string>
 */
function cookiesOfAFirstVisit(string $address = '/login'): array
{
    $visit = browserWith([])->get($address);

    return [...sessionCookieOf($visit), 'XSRF-TOKEN' => (string) $visit->getCookie('XSRF-TOKEN')?->getValue()];
}

test('a first visit in another tab leaves a sign-in as it is, and the next answer leaves one session cookie', function (bool $isApi) {
    useSessionDriver('database');
    $user = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $signedIn = signInWithForm($user)['session'];
    $both = [...$signedIn, ...cookiesOfAFirstVisit()];
    $address = $isApi ? ApiRoutes::path(ApiRoutes::USER) : '/dashboard';

    $answer = browserWith($both)->withHeaders(['Referer' => config('app.url')])->get($address)->assertOk();

    expect(sessionCookiesSentBy($answer))->toBe(['no session', 'account', 'token'])->and(sessionCookieOf($answer))->toBe($signedIn);
    $token = ['XSRF-TOKEN' => $answer->getCookie('XSRF-TOKEN')->getValue()];
    expect(sessionCookiesSentBy(browserWith([...$signedIn, ...$token])->withHeaders(['Referer' => config('app.url')])->get($address)->assertOk()))->toBe([])
        // The cookie of the visitor alone came back: it goes away again
        ->and(sessionCookiesSentBy(browserWith([...$both, ...$token])->withHeaders(['Referer' => config('app.url')])->get($address)->assertOk()))->toBe(['no session', 'account', 'token']);
})->with(['a page' => false, 'the API' => true]);

test('a session from before the two names goes on, and its next answer gives it the name of a sign-in', function () {
    useSessionDriver('database');
    $user = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $signedIn = signInWithForm($user)['session'];
    $earlier = [config()->string('session.cookie') => reset($signedIn)];

    $answer = browserWith($earlier)->get('/dashboard')->assertOk();

    expect(sessionCookiesSentBy($answer))->toBe(['no session', 'account', 'token'])->and(sessionCookieOf($answer))->toBe($signedIn);
});

test('the cookie of a sign-in goes away with the first answer after its session', function () {
    $answer = requestThatRuns(null, [SharedSessions::accountCookie() => $this->id, config()->string('session.cookie') => Str::random(40)]);

    expect(sessionCookiesSentBy($answer))->toBe(['session', 'no account', 'token']);
});

test('an invite link that a visitor opens while the person signs in with another tab works', function () {
    useSessionDriver('database');
    $c = communityWithMembers();
    $c['community']->forceFill(['name' => 'Writers Club', 'visibility' => KnowiiCommunityVisibility::Public, 'join_policy' => KnowiiCommunityJoinPolicy::Open])->save();
    $link = InviteLink::factory()->create(['community_id' => $c['community']->id]);
    $user = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $signedIn = signInWithForm($user)['session'];
    $both = [...$signedIn, ...cookiesOfAFirstVisit('/invite/'.$link->token)];

    // Another page of the person can be the first one that has both cookies
    browserWith($both)->get('/dashboard')->assertOk();
    browserWith($signedIn)->get('/invite')->assertOk()->assertSee('Writers Club');
    browserWith([...$signedIn, ...cookiesOfAFirstVisit()])->get('/invite')->assertOk()->assertSee('Writers Club');
    browserWith($signedIn)->post('/invite', ['community' => $c['community']->cuid])->assertSessionHasNoErrors();
    expect(DB::table('community_members')->where('community_id', $c['community']->id)->where('user_id', $user->id)->exists())->toBeTrue();
});

test('a first visit in another tab leaves a sign-in between its two steps as it is', function (array $step) {
    sessionHolds([]);
    $answer = requestThatRuns(fn () => session()->put($step));
    expect(sessionCookiesSentBy($answer))->toBe(['no session', 'account', 'token']);

    $next = requestThatRuns(null, [...sessionCookieOf($answer), ...cookiesOfAFirstVisit()]);
    expect(sessionCookieOf($next))->toBe(sessionCookieOf($answer));
    // The person leaves the sign-in: a visitor again, with the same session
    $left = requestThatRuns(fn () => session()->forget(array_keys($step)), sessionCookieOf($next));
    expect(sessionCookiesSentBy($left))->toBe(['session', 'no account', 'token'])->and(array_values(sessionCookieOf($left)))->toBe([$this->id]);
})->with(['the second factor' => [['login.id' => 7]], 'the provider' => [[OpenIdConnectController::SESSION_KEY => ['state' => 'a']]]]);

test('with another driver, each answer sends the cookies as the framework does', function () {
    config(['session.driver' => 'array']);

    expect(sessionCookiesSentBy(requestThatRuns()))->toBe(['session', 'token']);
});

test('a person stays signed in, and stays signed out, when a page of before answers last', function () {
    useSessionDriver('database');
    $user = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $before = sessionCookieOf(browserWith([])->get('/login'));
    $signIn = browserWith($before)->post('/login', ['email' => $user->email, 'password' => 'password']);
    $signedIn = sessionCookieOf($signIn);
    expect(sessionCookiesSentBy($signIn))->toBe(['no session', 'account', 'token'])->and(array_values($signedIn))->not->toBe(array_values($before))
        ->and(browserWith($before)->get('/login')->assertOk()->headers->getCookies())->toBe([]);

    $signOut = browserWith($signedIn)->post('/logout');
    $signedOut = sessionCookieOf($signOut);
    expect(sessionCookiesSentBy($signOut))->toBe(['session', 'no account', 'token'])->and(array_values($signedOut))->not->toBe(array_values($signedIn))
        ->and(browserWith($signedIn)->get('/login')->assertOk()->headers->getCookies())->toBe([]);
    browserWith($signedOut)->get('/dashboard')->assertRedirect(route('login'));
});

test('the row of a session names the account that it signs in, and no account after a sign-out or a deletion', function (string $way) {
    useSessionDriver('database');
    $user = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $cookies = signInWithForm($user)['session'];
    $row = fn (array $cookies): object => DB::table('sessions')->where('id', reset($cookies))->sole();
    expect($row($cookies)->user_id)->toBe($user->id);

    $browser = browserWith($cookies)->withHeaders(['Referer' => config('app.url')]);
    $answer = match ($way) {
        'sign-out' => $browser->post('/logout'),
        'the page' => $browser->delete('/user', ['password' => 'password']),
        'the API' => $browser->deleteJson(ApiRoutes::path(ApiRoutes::USER), ['password' => 'password']),
    };

    expect($answer->isSuccessful() || $answer->isRedirect())->toBeTrue()
        ->and($user->fresh() === null)->toBe($way !== 'sign-out')
        ->and($row(sessionCookieOf($answer))->user_id)->toBeNull();
})->with(['sign-out', 'the page', 'the API']);

test('the sentence after the deletion of an account waits for the first page, also when a page of before answers last (#1910)', function () {
    useSessionDriver('database');
    $cookies = signInWithForm(User::factory()->withUserProfile()->withPersonalCommunity()->create())['session'];
    $deleted = sessionCookieOf(browserWith($cookies)->delete('/user', ['password' => 'password']));
    expect(sessionCookiesSentBy(browserWith($cookies)->get('/')->assertInertia(fn ($page) => $page->where('accountDeleted', false))))->toBe([]);
    browserWith($deleted)->get('/')->assertInertia(fn ($page) => $page->component('Welcome')->where('accountDeleted', true));
    browserWith($deleted)->get('/')->assertInertia(fn ($page) => $page->where('accountDeleted', false));
});

test('a new password that ends after the sign-out of its browser signs nobody in again', function () {
    useSessionDriver('database');
    $user = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $cookies = signInWithForm($user)['session'];
    $this->id = reset($cookies);
    Route::middleware('web')->get('/_test/ends', function (): string {
        $account = Auth::guard('web')->user();
        // The sign-out in another tab
        $signOut = sessionOfARequest();
        $signOut->invalidate();
        $signOut->save();
        app(EndsOtherSessions::class)->endFor($account, ['password' => 'a new hash']);

        return 'done';
    });

    $answer = browserWith($cookies)->get('/_test/ends')->assertOk();
    expect($answer->headers->getCookies())->toBe([])->and($user->fresh()->password)->toBe('a new hash')
        // The session of after the sign-out is the only one
        ->and(DB::table('sessions')->where('payload', '!=', base64_encode('replaced'))->count())->toBe(1);
});

test('a cookie of a sign-in that nobody can read counts as none', function () {
    useSessionDriver('database');
    $user = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $earlier = [config()->string('session.cookie') => array_first(signInWithForm($user)['session'])];

    browserWith($earlier)->withUnencryptedCookie(SharedSessions::accountCookie(), 'not-a-value-of-this-server')->get('/dashboard')->assertOk();
    $this->assertAuthenticatedAs($user);
});

test('the link that the person opened last wins, also when they opened another one as a signed-in person', function () {
    useSessionDriver('database');
    $links = [];
    foreach (['Writers Club', 'Readers Club'] as $name) {
        $community = communityWithMembers()['community'];
        $community->forceFill(['name' => $name, 'visibility' => KnowiiCommunityVisibility::Public, 'join_policy' => KnowiiCommunityJoinPolicy::Open])->save();
        $links[] = '/invite/'.InviteLink::factory()->create(['community_id' => $community->id])->token;
    }
    $signedIn = signInWithForm(User::factory()->withUserProfile()->withPersonalCommunity()->create())['session'];
    browserWith($signedIn)->get($links[0])->assertRedirect();

    browserWith([...$signedIn, ...cookiesOfAFirstVisit($links[1])])->get('/invite')->assertOk()->assertSee('Readers Club')->assertDontSee('Writers Club');
});
