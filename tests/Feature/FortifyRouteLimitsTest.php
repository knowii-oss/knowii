<?php

use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Http\Request;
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
    'password.confirm.store' => ['throttle:confirm-password'],
];

test('the routes of Fortify have only the limits of the list', function () {
    $limits = [];
    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        /** @var Route $route */
        $controller = $route->getAction('controller');
        if (! is_string($controller) || (! str_starts_with($controller, 'Laravel\\Fortify\\') && ! str_starts_with($controller, 'Laravel\\Passkeys\\'))) {
            continue;
        }

        $throttles = array_values(array_filter(
            $route->gatherMiddleware(),
            static fn ($middleware): bool => is_string($middleware) && str_starts_with($middleware, 'throttle:'),
        ));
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

test('the confirmation of the password has no limit of the route: its tries count in App\Support\PasswordTries (ADR 0067)', function () {
    $limiter = RateLimiter::limiter('confirm-password');

    expect(config('fortify.limiters.confirm-password'))->toBe('confirm-password')
        ->and($limiter)->not->toBeNull()
        ->and($limiter(Request::create('/user/confirm-password', 'POST')))->toBeInstanceOf(Unlimited::class);
});
