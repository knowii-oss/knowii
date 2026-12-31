<?php

use App\Http\Middleware\RefuseUnconfiguredInstance;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;

/*
 * The cookies belong to one host (ADR 0068). The session cookie belongs to the one host of the instance (`__Host-`
 * prefix, no domain), and so do the cookie `XSRF-TOKEN` and the cookie of "Remember me". In production, the instance
 * answers only with such a session cookie. The API allows requests with cookies from its own origin only.
 */

const ONE_HOST_NO_COOKIE = 'This instance is not configured. Set SESSION_COOKIE to a name that starts with __Host-, for example __Host-knowii_session, and leave SESSION_DOMAIN empty. See SELF_HOSTING.md, section "The cookies belong to one host".';
const ONE_HOST_NO_SECURE_COOKIE = 'This instance is not configured. The name of SESSION_COOKIE starts with __Host- or __Secure-: set SESSION_SECURE_COOKIE=true, and serve the instance over https. See SELF_HOSTING.md, section "The cookies belong to one host".';
const ONE_HOST_COOKIE_DOMAIN = 'This instance is not configured. The name of SESSION_COOKIE starts with __Host-: leave SESSION_DOMAIN empty, or use a name without the prefix. See SELF_HOSTING.md, section "The cookies belong to one host".';
const ONE_HOST_COOKIE_PATH = 'This instance is not configured. The name of SESSION_COOKIE starts with __Host-: set SESSION_PATH=/, or use a name without the prefix. See SELF_HOSTING.md, section "The cookies belong to one host".';
const ONE_HOST_OTHER_ORIGIN = 'https://other.example';

/**
 * The values of the keys of an example file of the environment, as texts ("KEY=" gives an empty text)
 *
 * @return array<string, string>
 */
function oneHostExampleValues(string $file): array
{
    $values = [];
    foreach (file(base_path($file), FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/\A([A-Z0-9_]+)=(.*)\z/', $line, $match) === 1) {
            $values[$match[1]] = $match[2];
        }
    }

    return $values;
}

/**
 * The application runs with the session values of the example file of production, as a new process reads them: the
 * session store, the cookies and the guards are built again
 */
function oneHostProductionValues(): void
{
    $example = oneHostExampleValues('.env.production.example');

    config([
        'session.cookie' => $example['SESSION_COOKIE'],
        'session.domain' => $example['SESSION_DOMAIN'],
        'session.path' => $example['SESSION_PATH'],
        'session.secure' => $example['SESSION_SECURE_COOKIE'] === 'true',
        'session.same_site' => 'lax',
    ]);

    foreach (['session', 'session.store', 'cookie'] as $service) {
        app()->forgetInstance($service);
    }
    app('auth')->forgetGuards();
}

/**
 * The `Set-Cookie` header of the answer for the cookie whose name starts with the given text, in lower case after the
 * value, or null
 */
function oneHostSetCookie(TestResponse $response, string $start): ?string
{
    foreach ($response->headers->all('set-cookie') as $header) {
        if (str_starts_with((string) $header, $start)) {
            [$pair, $attributes] = [...explode(';', (string) $header, 2), ''];

            return $pair.';'.strtolower($attributes);
        }
    }

    return null;
}

/**
 * The attributes of a `Set-Cookie` header, in lower case, without the value of the cookie
 *
 * @return list<string>
 */
function oneHostAttributes(?string $header): array
{
    expect($header)->not->toBeNull();

    $attributes = array_map(trim(...), explode(';', (string) $header));
    array_shift($attributes);

    return array_values(array_filter($attributes, static fn (string $attribute): bool => ! str_starts_with($attribute, 'expires=') && ! str_starts_with($attribute, 'max-age=')));
}

// ---------------------------------------------------------------------------------------------------------------------
// The cookies
// ---------------------------------------------------------------------------------------------------------------------

test('the example files leave the session domain empty, and production names the session cookie with the __Host- prefix', function () {
    $production = oneHostExampleValues('.env.production.example');
    $development = oneHostExampleValues('.env.example');

    expect($production['SESSION_DOMAIN'])->toBe('')
        ->and($production['SESSION_COOKIE'])->toBe('__Host-knowii_session')
        ->and($production['SESSION_SECURE_COOKIE'])->toBe('true')
        ->and($production['SESSION_PATH'])->toBe('/')
        ->and($production)->not->toHaveKey('SESSION_ALLOW_DOMAIN_COOKIE')
        // Plain http cannot use the prefix: the development name has none
        ->and($development['SESSION_DOMAIN'])->toBe('')
        ->and($development['SESSION_COOKIE'])->toBe('knowii_session')
        ->and($development)->not->toHaveKey('SESSION_ALLOW_DOMAIN_COOKIE');
});

test('with the production values, the session cookie and XSRF-TOKEN belong to the one host', function () {
    oneHostProductionValues();

    $response = $this->get('/login')->assertOk();

    // No domain, https only, SameSite=Lax and the path "/" (a __Host- cookie needs it). Only the session cookie is HttpOnly:
    // the front end reads XSRF-TOKEN, which keeps its name
    expect(oneHostAttributes(oneHostSetCookie($response, '__Host-knowii_session=')))->toBe(['path=/', 'secure', 'httponly', 'samesite=lax'])
        ->and(oneHostAttributes(oneHostSetCookie($response, 'XSRF-TOKEN=')))->toBe(['path=/', 'secure', 'samesite=lax']);

    foreach ($response->headers->all('set-cookie') as $header) {
        expect(strtolower((string) $header))->not->toContain('domain=');
    }
});

test('with the production values, the cookie of "Remember me" belongs to the one host', function () {
    oneHostProductionValues();
    $user = User::factory()->withUserProfile()->withPersonalCommunity()->create();

    $response = $this->post('/login', ['email' => $user->email, 'password' => 'password', 'remember' => 'on'])->assertRedirect();
    $this->assertAuthenticatedAs($user);

    expect(oneHostAttributes(oneHostSetCookie($response, 'remember_web_')))->toBe(['path=/', 'secure', 'httponly', 'samesite=lax'])
        ->and(oneHostAttributes(oneHostSetCookie($response, '__Host-knowii_session=')))->toBe(['path=/', 'secure', 'httponly', 'samesite=lax']);

    foreach ($response->headers->all('set-cookie') as $header) {
        expect(strtolower((string) $header))->not->toContain('domain=');
    }
});

test('with the production values, the cookie of a sign-in has the prefix and the attributes of the other one, also when it goes away', function () {
    oneHostProductionValues();
    useSessionDriver('database');
    $user = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $attributes = ['path=/', 'secure', 'httponly', 'samesite=lax'];
    $visit = sessionCookieOf(browserWith([])->get('https://localhost/login'));

    $signIn = browserWith($visit)->post('https://localhost/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();
    expect(oneHostAttributes(oneHostSetCookie($signIn, '__Host-knowii_session_account=')))->toBe($attributes)
        ->and(oneHostAttributes(oneHostSetCookie($signIn, '__Host-knowii_session=')))->toBe($attributes);

    $signOut = browserWith(sessionCookieOf($signIn))->post('https://localhost/logout')->assertRedirect();
    expect(oneHostAttributes(oneHostSetCookie($signOut, '__Host-knowii_session_account=')))->toBe($attributes)
        ->and(oneHostAttributes(oneHostSetCookie($signOut, '__Host-knowii_session=')))->toBe($attributes);
});

// ---------------------------------------------------------------------------------------------------------------------
// The check of the production values
// ---------------------------------------------------------------------------------------------------------------------

test('in production, an instance whose session cookie does not belong to its one host answers 503 on every address', function (?string $name, ?string $domain) {
    configuredInstance();
    config(['session.cookie' => $name, 'session.domain' => $domain]);
    $this->app->detectEnvironment(fn () => 'production');

    foreach (['/up', '/', '/login'] as $address) {
        $response = $this->get($address)->assertStatus(503)->assertHeader('Content-Type', 'text/plain; charset=UTF-8');

        expect($response->getContent())->toBe(ONE_HOST_NO_COOKIE)
            ->and($response->headers->get('Cache-Control'))->toContain('no-store')
            ->and($response->headers->all('set-cookie'))->toBe([]);
    }
    $this->getJson('/api/v1/ping')->assertStatus(503);
})->with([
    'a session domain: the host of the instance' => ['__Host-knowii_session', 'app.example.com'],
    'a session domain: the domain above the instance' => ['__Host-knowii_session', 'example.com'],
    'a name with the __Secure- prefix' => ['__Secure-knowii_session', null],
    'a name without a prefix' => ['knowii_session', null],
    'the prefix in another letter case' => ['__host-knowii_session', null],
    'the prefix is not at the start' => ['knowii__Host-session', null],
    'no name' => [null, null],
    'both' => ['__Secure-knowii_session', 'app.example.com'],
]);

test('in production, an instance whose session cookie belongs to its one host answers', function (?string $domain) {
    configuredInstance();
    config(['session.cookie' => '__Host-knowii_session', 'session.domain' => $domain]);
    $this->app->detectEnvironment(fn () => 'production');

    $this->get('/up')->assertOk();
})->with(['no session domain' => [null], 'an empty session domain (SESSION_DOMAIN= in .env)' => ['']]);

test('the message of the check names the two values and the section of the guide', function () {
    expect(RefuseUnconfiguredInstance::NO_ONE_HOST_COOKIE_MESSAGE)->toBe(ONE_HOST_NO_COOKIE)
        ->and((string) file_get_contents(base_path('SELF_HOSTING.md')))->toContain("\n### The cookies belong to one host\n")
        ->toContain('`SESSION_ALLOW_DOMAIN_COOKIE=true`');
});

test('one switch lets an instance share its session cookie with the other hosts of its domain', function () {
    configuredInstance();
    config(['session.cookie' => '__Secure-knowii_session', 'session.domain' => 'example.com', 'session.allow_domain_cookie' => true]);
    $this->app->detectEnvironment(fn () => 'production');

    $this->get('/up')->assertOk();

    // Only the value true is the switch
    config(['session.allow_domain_cookie' => 'true']);
    $this->get('/up')->assertStatus(503);
});

test('the switch is off unless the environment turns it on', function () {
    $load = static function (?string $value): mixed {
        $value === null ? putenv('SESSION_ALLOW_DOMAIN_COOKIE') : putenv("SESSION_ALLOW_DOMAIN_COOKIE={$value}");
        unset($_ENV['SESSION_ALLOW_DOMAIN_COOKIE'], $_SERVER['SESSION_ALLOW_DOMAIN_COOKIE']);

        return (require config_path('session.php'))['allow_domain_cookie'];
    };

    try {
        expect($load(null))->toBeFalse()
            ->and($load(''))->toBeFalse()
            ->and($load('false'))->toBeFalse()
            ->and($load('0'))->toBeFalse()
            ->and($load('no'))->toBeFalse()
            ->and($load('anything'))->toBeFalse()
            ->and($load('true'))->toBeTrue()
            ->and($load('1'))->toBeTrue();
    } finally {
        putenv('SESSION_ALLOW_DOMAIN_COOKIE');
    }

    expect(config('session.allow_domain_cookie'))->toBeFalse();
});

test('Symfony refuses a session cookie with a prefix that needs the flag "secure", without it', function (string $name) {
    expect(fn () => new Cookie($name, 'value', secure: false))->toThrow(InvalidArgumentException::class);
})->with(['__Host-knowii_session', '__Secure-knowii_session']);

test('in every environment, a session cookie with a prefix that needs the flag "secure", without it, answers 503 on every address', function (string $environment, string $name, mixed $secure) {
    configuredInstance();
    config(['session.cookie' => $name, 'session.secure' => $secure]);
    $this->app->detectEnvironment(fn () => $environment);

    foreach (['/up', '/', '/login'] as $address) {
        $response = $this->get($address)->assertStatus(503)->assertHeader('Content-Type', 'text/plain; charset=UTF-8');

        expect($response->getContent())->toBe(ONE_HOST_NO_SECURE_COOKIE)
            ->and($response->headers->get('Cache-Control'))->toContain('no-store')
            ->and($response->headers->all('set-cookie'))->toBe([]);
    }
    $this->getJson('/api/v1/ping')->assertStatus(503);
})->with(['production', 'testing', 'local'])->with([
    'the __Host- prefix, SESSION_SECURE_COOKIE=false' => ['__Host-knowii_session', false],
    'the __Host- prefix, no SESSION_SECURE_COOKIE' => ['__Host-knowii_session', null],
    'the __Host- prefix, SESSION_SECURE_COOKIE=0' => ['__Host-knowii_session', '0'],
    'the __Host- prefix, an empty SESSION_SECURE_COOKIE' => ['__Host-knowii_session', ''],
    'the __Host- prefix, SESSION_SECURE_COOKIE=1: only true counts' => ['__Host-knowii_session', '1'],
    'the __Secure- prefix, SESSION_SECURE_COOKIE=false' => ['__Secure-knowii_session', false],
]);

test('a session cookie with a prefix that needs the flag "secure", with it, answers', function (string $environment) {
    configuredInstance();
    config(['session.secure' => true]);
    $this->app->detectEnvironment(fn () => $environment);

    $this->get('/up')->assertOk();
})->with(['production', 'testing', 'local']);

test('Symfony refuses a session cookie with the prefix "__Host-" and a domain, or a path other than "/"', function () {
    expect(fn () => new Cookie('__Host-knowii_session', 'value', path: '/', domain: 'example.com', secure: true))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new Cookie('__Host-knowii_session', 'value', path: '/app', secure: true))->toThrow(InvalidArgumentException::class);
});

test('in every environment, a session cookie with the prefix "__Host-" and a domain or a path other than "/" answers 503 on every address', function (string $environment, array $values, string $message) {
    configuredInstance();
    // The switch lets production reach the rules of the prefix with a domain; without it, the check of one host answers first
    config(['session.allow_domain_cookie' => true, ...$values]);
    $this->app->detectEnvironment(fn () => $environment);

    foreach (['/up', '/', '/login'] as $address) {
        $response = $this->get($address)->assertStatus(503)->assertHeader('Content-Type', 'text/plain; charset=UTF-8');

        expect($response->getContent())->toBe($message)
            ->and($response->headers->all('set-cookie'))->toBe([]);
    }
    $this->getJson('/api/v1/ping')->assertStatus(503);
})->with(['production', 'testing', 'local'])->with([
    'a session domain: the host of the instance' => [['session.domain' => 'app.example.com'], ONE_HOST_COOKIE_DOMAIN],
    'a session domain: the domain above the instance' => [['session.domain' => 'example.com'], ONE_HOST_COOKIE_DOMAIN],
    'the path /app' => [['session.path' => '/app'], ONE_HOST_COOKIE_PATH],
    'the path /app/' => [['session.path' => '/app/'], ONE_HOST_COOKIE_PATH],
]);

test('a session cookie with the prefix "__Host-" answers with no path, or with the path "/"', function (?string $path) {
    configuredInstance();
    config(['session.path' => $path]);
    $this->app->detectEnvironment(fn () => 'production');

    $this->get('/up')->assertOk();
})->with(['no path' => [null], 'an empty path' => [''], 'the path /' => ['/']]);

test('a session cookie without a prefix may have a domain and a path outside production', function () {
    config(['session.cookie' => 'knowii_session', 'session.domain' => 'localhost', 'session.path' => '/app']);

    $this->get('/up')->assertOk();
});

test('the messages of the rules of the prefix "__Host-" name the value to change and the section of the guide', function () {
    expect(RefuseUnconfiguredInstance::HOST_COOKIE_DOMAIN_MESSAGE)->toBe(ONE_HOST_COOKIE_DOMAIN)
        ->and(RefuseUnconfiguredInstance::HOST_COOKIE_PATH_MESSAGE)->toBe(ONE_HOST_COOKIE_PATH);
});

test('the switch of the domain does not turn the check of the flag "secure" off', function () {
    configuredInstance();
    config(['session.cookie' => '__Secure-knowii_session', 'session.domain' => 'example.com', 'session.allow_domain_cookie' => true, 'session.secure' => false]);
    $this->app->detectEnvironment(fn () => 'production');

    expect($this->get('/up')->assertStatus(503)->getContent())->toBe(ONE_HOST_NO_SECURE_COOKIE);
});

test('a session cookie without a prefix needs no flag "secure" outside production', function () {
    config(['session.cookie' => 'knowii_session', 'session.secure' => false]);

    $this->get('/up')->assertOk();
});

test('the message of the check of the flag "secure" names the two values and the section of the guide', function () {
    expect(RefuseUnconfiguredInstance::NO_SECURE_COOKIE_MESSAGE)->toBe(ONE_HOST_NO_SECURE_COOKIE)
        ->and((string) file_get_contents(base_path('SELF_HOSTING.md')))->toContain("\n### The cookies belong to one host\n")
        ->toContain('the name of `SESSION_COOKIE` starts with `__Host-` or `__Secure-` and `SESSION_SECURE_COOKIE` is not `true`');
});

test('outside production, the instance answers with the development name of the session cookie', function (string $environment) {
    config(['session.cookie' => 'knowii_session', 'session.domain' => 'localhost']);
    $this->app->detectEnvironment(fn () => $environment);

    $this->get('/up')->assertOk();
})->with(['testing', 'local']);

// ---------------------------------------------------------------------------------------------------------------------
// The API allows requests with cookies from its own origin only
// ---------------------------------------------------------------------------------------------------------------------

test('the API names no origin that may send cookies', function () {
    expect(config('cors.supports_credentials'))->toBeFalse();

    // The question of a browser before a request of another origin
    $preflight = $this->call('OPTIONS', '/api/v1/user', server: [
        'HTTP_ORIGIN' => ONE_HOST_OTHER_ORIGIN,
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization, content-type',
    ]);
    $preflight->assertNoContent();
    expect($preflight->headers->has('Access-Control-Allow-Credentials'))->toBeFalse()
        ->and($preflight->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and($preflight->headers->get('Access-Control-Allow-Headers'))->toBe('authorization, content-type');

    // A simple request of another origin, of a visitor
    foreach (['/api/v1/ping' => 200, '/api/v1/user' => 401] as $address => $status) {
        $response = $this->call('GET', $address, server: ['HTTP_ORIGIN' => ONE_HOST_OTHER_ORIGIN, 'HTTP_ACCEPT' => 'application/json']);

        expect($response->getStatusCode())->toBe($status)
            ->and($response->headers->has('Access-Control-Allow-Credentials'))->toBeFalse()
            ->and($response->headers->get('Access-Control-Allow-Origin'))->toBe('*');
    }
});

test('a token in the Authorization header still works from another origin', function () {
    $user = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $token = $user->createToken('Script', ['user:read'])->plainTextToken;

    $response = $this->withToken($token)->getJson('/api/v1/user', ['Origin' => ONE_HOST_OTHER_ORIGIN, 'Referer' => ONE_HOST_OTHER_ORIGIN.'/page'])->assertOk();

    expect($response->headers->has('Access-Control-Allow-Credentials'))->toBeFalse()
        ->and($response->headers->get('Access-Control-Allow-Origin'))->toBe('*');
});

test('a page of the application still calls the API with its session', function () {
    $user = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $origin = rtrim(config()->string('app.url'), '/');

    $response = $this->actingAs($user)->getJson('/api/v1/user', ['Origin' => $origin, 'Referer' => $origin.'/dashboard'])->assertOk();

    expect($response->headers->has('Access-Control-Allow-Credentials'))->toBeFalse();
});
