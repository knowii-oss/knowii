<?php

use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityVisibility;
use App\Http\Controllers\Inertia\InviteLinkController;
use App\Models\InviteLink;
use App\Support\Sessions\SharedEncryptedStore;
use App\Support\Sessions\SharedSessions;
use App\Support\Sessions\SharedStore;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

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
    $signOut->put('account', 'ada');
    $signOut->save();
    expect(DB::table('sessions')->pluck('id')->all())->toBe([$signIn->getId()]);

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
                '/^select "id" from "sessions".* for update$/',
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
    $c['community']->forceFill(['visibility' => KnowiiCommunityVisibility::Public, 'join_policy' => KnowiiCommunityJoinPolicy::Open])->save();
    $link = InviteLink::factory()->create(['community_id' => $c['community']->id]);
    // The other request opens the link while this one runs
    Route::middleware('web')->get('/_test/runs', function () use ($link): string {
        sessionHolds([InviteLinkController::SESSION_KEY => InviteLink::hashToken($link->token)]);

        return 'done';
    });
    sessionHolds(['start' => 0]);
    $cookies = [config()->string('session.cookie') => $this->id];

    browserWith($cookies)->get('/_test/runs')->assertOk();
    browserWith($cookies)->get('/invite')->assertOk()->assertSee($c['community']->name);
});
