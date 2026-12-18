<?php

use App\Constants;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route as RouteFacade;

/*
 * The routes of Fortify have only the limits that the application chose: a limiter of the application, or a limit of Fortify
 * that is known. A new Fortify can put a limit of its own on a route (1.45 did it on the confirmation of the password); this
 * test then fails, and the limit gets a limiter of the application (config `fortify.limiters.*`) or goes into the list.
 */

// The route name, and its limits in the order of the middleware
const FORTIFY_ROUTE_LIMITS = [
    'login.store' => ['throttle:login'],
    'password.email' => ['throttle:password-reset'],
    'password.update' => ['throttle:password-update'],
    'register.store' => ['throttle:sign-up'],
    // The limit of Fortify for the check of the address (`fortify.limiters.verification`, 6 requests a minute)
    'verification.verify' => ['throttle:6,1'],
    'verification.send' => ['throttle:6,1'],
    // A limit per account (ADR 0067)
    'password.confirm.store' => ['throttle:confirm-password'],
];

/**
 * The limits among the middleware of a route, as they are written, in their order: every middleware that is the limit of
 * the framework (ThrottleRequests, ThrottleRequestsWithRedis or another class under it), by its alias (`throttle:login`,
 * `throttle`), by its class name, with or without parameters, or inside a middleware group
 *
 * @param  array<mixed>  $middleware
 * @return list<string>
 */
function fortifyRouteThrottles(array $middleware): array
{
    $router = app('router');
    $aliases = $router->getMiddleware();
    $groups = $router->getMiddlewareGroups();

    $throttles = [];
    foreach ($middleware as $entry) {
        if (! is_string($entry)) {
            continue;
        }
        $name = explode(':', $entry, 2)[0];
        if (isset($groups[$name])) {
            array_push($throttles, ...fortifyRouteThrottles($groups[$name]));

            continue;
        }
        $class = $aliases[$name] ?? $name;
        if (is_string($class) && is_a($class, ThrottleRequests::class, true)) {
            $throttles[] = $entry;
        }
    }

    return $throttles;
}

test('the guard sees a limit in each form', function () {
    expect(fortifyRouteThrottles([
        'web',
        'guest:web',
        'throttle:login',
        'throttle',
        ThrottleRequests::class,
        ThrottleRequests::class.':6,1',
        ThrottleRequests::using('login'),
        ThrottleRequestsWithRedis::class,
        ThrottleRequestsWithRedis::class.':10,1',
        'signed',
    ]))->toBe([
        'throttle:login',
        'throttle',
        ThrottleRequests::class,
        ThrottleRequests::class.':6,1',
        ThrottleRequests::class.':login',
        ThrottleRequestsWithRedis::class,
        ThrottleRequestsWithRedis::class.':10,1',
    ]);
});

test('the routes of Fortify have only the limits of the list', function () {
    $limits = [];
    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        /** @var Route $route */
        $controller = $route->getAction('controller');
        if (! is_string($controller) || (! str_starts_with($controller, 'Laravel\\Fortify\\') && ! str_starts_with($controller, 'Laravel\\Passkeys\\'))) {
            continue;
        }

        $throttles = fortifyRouteThrottles($route->gatherMiddleware());
        if ($throttles !== []) {
            $limits[$route->getName() ?? implode('|', $route->methods()).' '.$route->uri()] = $throttles;
        }
    }

    ksort($limits);
    $expected = FORTIFY_ROUTE_LIMITS;
    ksort($expected);

    expect($limits)->toBe($expected);
});

test('every named limiter of the routes of Fortify is a limiter of the application', function () {
    foreach (FORTIFY_ROUTE_LIMITS as $name => $throttles) {
        foreach ($throttles as $throttle) {
            $limiter = substr($throttle, strlen('throttle:'));
            if (preg_match('/^\d+(,\d+)?$/', $limiter) === 1) {
                continue;
            }

            expect(RateLimiter::limiter($limiter))->not->toBeNull("{$name}: no limiter {$limiter}");
        }
    }
});

test('the confirmation of the password has a limit per account: its wrong tries count in App\Support\PasswordTries (ADR 0067)', function () {
    $limiter = RateLimiter::limiter('confirm-password');
    $user = User::factory()->create();
    $request = Request::create('/user/confirm-password', 'POST');
    $request->setUserResolver(static fn (): User => $user);

    expect(config('fortify.limiters.confirm-password'))->toBe('confirm-password')
        ->and($limiter)->not->toBeNull();
    $limit = $limiter($request);
    expect($limit)->toBeInstanceOf(Limit::class)->not->toBeInstanceOf(Unlimited::class)
        ->and($limit->maxAttempts)->toBe(Constants::PASSWORD_CONFIRMATIONS_PER_ACCOUNT_PER_MINUTE)
        ->and($limit->decaySeconds)->toBe(60)
        ->and($limit->key)->toBe('confirm-password:account:'.$user->cuid);
});
