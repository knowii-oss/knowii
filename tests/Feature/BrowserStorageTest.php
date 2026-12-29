<?php

use App\ApiRoutes;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepAnswersOutOfTheBrowserCache;
use App\Http\Middleware\RequireSecondFactorCode;
use App\Models\User;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/*
 * What the browser keeps of a page and of a JSON answer (App\Http\Middleware\KeepAnswersOutOfTheBrowserCache)
 */

/**
 * @param  array<string, string>  $more
 * @return array<string, string>
 */
function pageCacheVisit(array $more = []): array
{
    return ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()), 'X-Requested-With' => 'XMLHttpRequest', ...$more];
}

function pageCacheIsStored(TestResponse $response): bool
{
    return ! str_contains((string) $response->headers->get('Cache-Control'), 'no-store');
}

beforeEach(function () {
    config(['app.debug' => false]);
    $this->user = User::factory()->create();
    Route::middleware('web')->group(static function (): void {
        Route::get('/page-cache/late', static fn () => throw new TokenMismatchException);
        Route::get('/page-cache/failure', static fn () => throw new RuntimeException('A failure'));
        Route::get('/page-cache/file', static fn () => response('%PDF', 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, max-age=60']));
    });
});

test('the browser stores no page of a person who is signed in', function (string $address, int $status) {
    foreach ([[], pageCacheVisit()] as $headers) {
        $answer = $this->actingAs($this->user)->get($address, $headers);
        expect($answer->status())->toBe($status)
            ->and(pageCacheIsStored($answer))->toBeFalse();
    }
})->with([
    'a page of the member' => ['/dashboard', 200],
    'a page that visitors read too' => ['/contact', 200],
    'an address without a page' => ['/no-such-page', 404],
    'a failure' => ['/page-cache/failure', 500],
]);

test('the browser stores no part of a page of a person who is signed in', function () {
    $answer = $this->actingAs($this->user)->get('/dashboard', pageCacheVisit(['X-Inertia-Partial-Component' => 'Dashboard', 'X-Inertia-Partial-Data' => 'errors']));
    expect($answer->assertOk()->headers->get('X-Inertia'))->toBe('true')
        ->and(pageCacheIsStored($answer))->toBeFalse();
});

test('the browser stores no page that the session of a browser opens, also when the page is refused before it runs', function () {
    signInWithForm($this->user);
    expect(pageCacheIsStored($this->get('/dashboard')->assertOk()))->toBeFalse();

    // The session names the person before any code asks who it is
    app('auth')->forgetGuards();
    expect(pageCacheIsStored($this->get('/page-cache/late')->assertStatus(419)))->toBeFalse();
});

test('a page of a visitor and a file keep their own rules', function () {
    expect(pageCacheIsStored($this->get('/contact')->assertOk()))->toBeTrue()
        ->and(pageCacheIsStored($this->get('/login')->assertOk()))->toBeTrue()
        ->and($this->get('/robots.txt')->headers->get('Cache-Control'))->toContain('public')
        ->and($this->actingAs($this->user)->get('/robots.txt')->headers->get('Cache-Control'))->toContain('public')
        ->and($this->get('/page-cache/file')->headers->get('Cache-Control'))->toContain('max-age=60')->not->toContain('no-store')
        ->and($this->get('/page-cache/file')->getVary())->not->toContain('X-Inertia-Partial-Data');
});

test('a part of a page is another answer than the page, for every reader', function () {
    $headers = ['X-Inertia', 'X-Inertia-Partial-Component', 'X-Inertia-Partial-Data', 'X-Inertia-Partial-Except'];
    $answers = [
        $this->get('/contact'),
        $this->get('/contact', pageCacheVisit()),
        $this->get('/no-such-page'),
        $this->actingAs($this->user)->get('/dashboard'),
    ];
    foreach ($answers as $answer) {
        expect(array_diff($headers, $answer->getVary()))->toBe([]);
    }
});

test('the sign-out tells the browser to forget the files that it keeps of the application', function () {
    $answer = $this->actingAs($this->user)->post('/logout', [], pageCacheVisit());
    expect($answer->assertStatus(409)->headers->get('Clear-Site-Data'))->toBe('"cache"')
        ->and($this->actingAs($this->user)->post('/logout')->assertRedirect()->headers->get('Clear-Site-Data'))->toBe('"cache"')
        ->and($this->get('/login')->headers->has('Clear-Site-Data'))->toBeFalse();
});

/**
 * The routes with a sign-in middleware, read from the router: also the ones that visitors read
 *
 * @return list<RoutingRoute>
 */
function signedInRoutes(): array
{
    return array_values(array_filter(Route::getRoutes()->getRoutes(), static fn (RoutingRoute $route): bool => array_filter(
        app('router')->gatherRouteMiddleware($route),
        static fn (mixed $entry): bool => is_string($entry) && is_a(explode(':', $entry, 2)[0], AuthenticatesRequests::class, true),
    ) !== []));
}

/**
 * One request in a new browser: with the session of the person, or with a token
 */
function signedInAsk(User $user, string $address, ?string $token): TestResponse
{
    newBrowser();
    cache()->store()->flush();
    if ($token === null) {
        test()->actingAs(User::query()->findOrFail($user->id))->withSession(['auth.password_confirmed_at' => time()]);
    }

    return test()->getJson($address, $token === null ? [] : ['Authorization' => 'Bearer '.$token]);
}

test('each route with a sign-in has the rule of storage around the other middleware', function () {
    $without = [];
    foreach (signedInRoutes() as $route) {
        $middleware = array_values(array_filter(app('router')->gatherRouteMiddleware($route), is_string(...)));
        $rule = array_search(KeepAnswersOutOfTheBrowserCache::class, $middleware, true);
        $signIn = array_key_first(array_filter($middleware, static fn (string $entry): bool => is_a(explode(':', $entry, 2)[0], AuthenticatesRequests::class, true)));
        if ($rule === false || $rule > $signIn) {
            $without[] = implode('|', $route->methods()).' '.$route->uri();
        }
    }
    expect($without)->toBe([]);
});

test('the browser stores no JSON answer for a person who is signed in, on any route that they read', function (bool $withToken) {
    // The routes of the live rooms (#1931) and of the plans (#1910) are there too
    roomsConfigured();
    plansConfigured();
    $member = communityWithMembers();
    $token = $withToken ? $member['member']->createToken('storage', ['*'])->plainTextToken : null;
    $values = [ApiRoutes::PARAM_COMMUNITY => $member['community']->cuid, 'communitySlug' => $member['community']->slug];
    $stored = [];
    $read = 0;
    foreach (signedInRoutes() as $route) {
        // A page takes the session only (ADR 0022)
        if (! in_array('GET', $route->methods(), true) || ($withToken && ! str_starts_with($route->uri(), 'api/'))) {
            continue;
        }
        // A route of the administrators of the instance does not exist for this person: it answers as an unknown address, with the
        // same headers. An administrator gets "no-store" (#1910, PlanGrantApiTest)
        if (str_starts_with($route->uri(), 'api/v1/instance/')) {
            continue;
        }
        $address = '/'.preg_replace_callback('/\{(\w+)\??\}/', static fn (array $m): string => $values[$m[1]] ?? hiddenMissingCuid(), $route->uri());
        $answer = signedInAsk($member['member'], $address, $token);
        if (! str_contains((string) $answer->headers->get('Content-Type'), 'json')) {
            // Only a page or a redirect: the API answers JSON on each address here, also for an item that does not exist
            expect($route->uri())->not->toStartWith('api/');

            continue;
        }
        $read += $answer->isOk() ? 1 : 0;
        if (pageCacheIsStored($answer)) {
            $stored[] = $answer->status().' '.$route->uri();
        }
    }
    expect($stored)->toBe([])
        ->and($read)->toBeGreaterThan(20);
})->with(['with the session' => [false], 'with a token' => [true]]);

test('the browser stores no answer about the second factor or the proof of the password', function (string $address) {
    $user = User::factory()->create();
    $user->forceFill([
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_recovery_codes' => encrypt(json_encode(['one-code'], JSON_THROW_ON_ERROR)),
        'two_factor_confirmed_at' => now(),
    ])->save();

    // Refused without the proof of the password, and answered with it
    $this->actingAs($user);
    expect(pageCacheIsStored($this->getJson($address)))->toBeFalse();
    $this->withoutMiddleware(RequireSecondFactorCode::class)->withSession(['auth.password_confirmed_at' => time()]);
    expect(pageCacheIsStored($this->getJson($address)->assertOk()))->toBeFalse();
})->with(['/user/two-factor-recovery-codes', '/user/two-factor-secret-key', '/user/two-factor-qr-code', '/user/confirmed-password-status', '/user/confirmed-two-factor-code-status', '/user/action-proof']);

test('a JSON answer for a visitor keeps its own rule', function () {
    Route::middleware('api')->get('/api/page-cache/open', static fn () => response()->json(['data' => []], 200, ['Cache-Control' => 'public, max-age=60']));
    Route::middleware('web')->get('/page-cache/open', static fn () => response()->json(['data' => []], 200, ['Cache-Control' => 'public, max-age=60']));

    foreach (['/api/page-cache/open', '/page-cache/open'] as $address) {
        expect($this->getJson($address)->assertOk()->headers->get('Cache-Control'))->toContain('max-age=60')->not->toContain('no-store')
            ->and($this->getJson($address)->getVary())->not->toContain('X-Inertia-Partial-Data');
    }
});

test('each way to know the person is enough by itself: the session, the guard of the pages, the guard of the route', function (string $way) {
    // The middleware alone: an answer that comes before any other middleware asked who the person is
    $request = Request::create('/dashboard');
    $request->setLaravelSession(app('session')->driver());
    Auth::shouldUse('sanctum');
    match ($way) {
        'the session' => $request->session()->put(Auth::guard('web')->getName(), $this->user->id),
        'the guard of the pages' => Auth::guard('web')->setUser($this->user),
        'the guard of the route' => Auth::guard('sanctum')->setUser($this->user),
        'nobody' => null,
    };
    $answer = (new KeepAnswersOutOfTheBrowserCache)->handle($request, static fn (): Response => new Response('A page'));

    expect(str_contains((string) $answer->headers->get('Cache-Control'), 'no-store'))->toBe($way !== 'nobody')
        ->and($answer->getVary())->toBe(['X-Inertia', 'X-Inertia-Partial-Component', 'X-Inertia-Partial-Data', 'X-Inertia-Partial-Except']);
})->with(['the session', 'the guard of the pages', 'the guard of the route', 'nobody']);
