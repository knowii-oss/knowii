<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Space;
use App\Models\User;
use App\Support\ErrorPages;
use App\Support\InstanceValues;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RouteOfTheRouter;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\View\ViewException;
use Inertia\Inertia;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * The page of an error, in every environment: the page `Error` of the application, or the page that needs no database and no
 * file of the front-end build (App\Support\ErrorPages)
 */

beforeEach(function () {
    config(['app.debug' => false]);
    Route::middleware('web')->any('/error-pages-test/{status}', static function (string $status) {
        $status === '419' ? throw new TokenMismatchException : abort((int) $status, 'WORDS-OF-THE-CODE');
    });
    Route::middleware('web')->get('/error-pages-failure', static fn () => throw new RuntimeException('WORDS-OF-THE-CODE'));
});

test('a webhook answers in JSON, whatever the call says that it accepts', function (string $accept) {
    config(['features.off' => ['rooms'], 'services.resend.webhook_secret' => null]);
    Exceptions::fake();
    $webhooks = collect(Route::getRoutes()->getRoutes())->filter(static fn (RouteOfTheRouter $route): bool => str_contains((string) $route->getName(), 'webhook') || str_starts_with($route->uri(), 'webhooks'));
    expect($webhooks->count())->toBeGreaterThan(2);

    foreach ($webhooks as $route) {
        $address = '/'.$route->uri();
        // This instance uses none of them: each one is an address that does not exist
        foreach (['POST', 'GET'] as $method) {
            $answer = $this->call($method, $address, server: ['HTTP_ACCEPT' => $accept])->assertNotFound()->assertHeader('Content-Type', 'application/json');
            expect($answer->json())->toBe($this->getJson('/api/v1/no-such-thing')->json(), $method.' '.$address);
            // Nothing of a page: its middleware says which headers of a visit it follows
            if ($method === 'POST') {
                $answer->assertHeaderMissing('Vary');
            }
        }
    }
    Exceptions::assertNothingReported();
})->with(['nothing' => [''], 'a page' => ['text/html,application/xhtml+xml'], 'everything' => ['*/*']]);

/**
 * The headers of a visit of the application
 *
 * @return array<string, string>
 */
function errorPagesVisit(): array
{
    return [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Requested-With' => 'XMLHttpRequest',
        'Accept' => 'text/html, application/xhtml+xml',
    ];
}

/**
 * The page that needs only the configuration: its title, "Skip to content", one sentence, "Try again" when the error can go
 * away, and one way back
 */
function errorPagesAssertPlainPage(TestResponse $response, int $status, ?string $tryAgain = null): void
{
    ['title' => $title, 'reason' => $reason] = ErrorPages::texts($status);
    $response->assertStatus($status);
    $html = (string) $response->getContent();

    expect($html)->toContain('<title>'.e($title).' - '.e((string) config('app.name')).'</title>')
        ->toContain('<h1 id="error-title">'.e($title).'</h1>')
        ->toContain('<p>'.e($reason).'</p>')
        ->toContain('<a class="skip" href="#main-content">Skip to content</a>')
        ->toContain('<main id="main-content"')
        ->toContain($tryAgain === null ? '<a href="/">Go to the home page</a>' : '<a href="/" class="second">Go to the home page</a>')
        ->toContain('<header><p>'.e((string) config('app.name')).'</p></header>')
        ->toContain('<meta name="robots" content="noindex, nofollow" />')
        ->not->toContain('WORDS-OF-THE-CODE')
        ->not->toContain('data-page')
        // No address: it can hold a secret
        ->not->toContain('error-pages-')
        ->and(substr_count($html, '<h1'))->toBe(1)
        ->and(substr_count($html, '<a '))->toBe($tryAgain === null ? 2 : 3)
        ->and(str_contains($html, '<a href="'.$tryAgain.'">Try again</a>'))->toBe($tryAgain !== null)
        // No other file: not one of the build, nor a picture
        ->and($html)->not->toMatch('/\ssrc=|<link|url\(|@import/')
        // No style outside the element that has the nonce
        ->not->toMatch('/\sstyle=/');

    $policy = (string) $response->headers->get('Content-Security-Policy');
    foreach (['style', 'script'] as $element) {
        expect(preg_match_all('/<'.$element.'[^>]*>/', $html, $tags))->toBe(1);
        expect(preg_match('/nonce="([^"]+)"/', $tags[0][0], $nonce))->toBe(1);
        expect(preg_match("/{$element}-src ([^;]*)/", $policy, $sources))->toBe(1);
        expect($sources[1])->toContain("'nonce-{$nonce[1]}'");
    }
}

test('each error has the page of the application, in every environment, for a visitor and for a signed-in person', function (string $environment) {
    configuredInstance();
    app()->detectEnvironment(static fn (): string => $environment);
    $user = User::factory()->withUserProfile()->create();

    foreach (array_keys(ErrorPages::TEXTS) as $status) {
        $this->get("/error-pages-test/{$status}")->assertStatus($status)
            ->assertInertia(fn ($page) => $page->component('Error')->where('status', $status)->where('auth.user', null)->has('instance')->has('legalPages'));
    }
    foreach (array_keys(ErrorPages::TEXTS) as $status) {
        $this->actingAs($user)->get("/error-pages-test/{$status}")->assertStatus($status)
            ->assertInertia(fn ($page) => $page->component('Error')->where('status', $status)->where('auth.user.cuid', $user->cuid));
    }
})->with(['local', 'testing', 'production']);

test('the page of an error holds nothing of the code', function () {
    foreach (['/error-pages-test/403', '/error-pages-test/404', '/error-pages-failure'] as $url) {
        expect((string) $this->get($url)->getContent())->not->toContain('WORDS-OF-THE-CODE');
    }
});

test('a developer keeps the report of the framework for a failure of the code, and gets the page of every other error', function () {
    config(['app.debug' => true]);
    app()->detectEnvironment(static fn (): string => 'local');

    expect((string) $this->get('/error-pages-failure')->assertStatus(500)->getContent())->toContain('WORDS-OF-THE-CODE');
    $this->get('/error-pages-test/404')->assertNotFound()->assertInertia(fn ($page) => $page->component('Error'));

    // Only a developer: the setting alone shows nothing in production
    configuredInstance();
    app()->detectEnvironment(static fn (): string => 'production');
    $this->get('/error-pages-failure')->assertStatus(500)->assertInertia(fn ($page) => $page->component('Error'));
});

test('without the files of the front-end build, each error has a page of its own', function (int $status) {
    $this->app->usePublicPath(sys_get_temp_dir().'/knowii-no-public-'.bin2hex(random_bytes(4)));

    errorPagesAssertPlainPage($this->get("/error-pages-test/{$status}"), $status, in_array($status, [403, 404], true) ? null : '');
})->with(array_keys(ErrorPages::TEXTS));

test('the log says why the application could not give its page', function () {
    Exceptions::fake();
    $this->app->usePublicPath(sys_get_temp_dir().'/knowii-no-public-'.bin2hex(random_bytes(4)));

    $this->get('/error-pages-test/404')->assertNotFound();

    Exceptions::assertReported(static fn (ViewException $failure): bool => str_contains($failure->getMessage(), 'manifest'));
});

test('the page of a failure that comes before the application asks for the encryption of the history only where the browser can do it', function (string $address, bool $encrypts) {
    config(['inertia.history.encrypt' => true]);
    $request = Request::create($address, server: ['HTTP_X_INERTIA' => 'true']);

    $page = json_decode((string) ErrorPages::answer($request, 503, new HttpException(503))->getContent(), true);

    expect($page['encryptHistory'] ?? false)->toBe($encrypts);
})->with([['https://knowii.example/plans', true], ['http://knowii.example/plans', false]]);

test('without a database, a failure has a page of its own', function () {
    $user = User::factory()->withUserProfile()->create();
    Route::middleware('web')->get('/error-pages-no-database', static function () {
        // From here on, each query fails
        DB::beforeExecuting(static fn () => throw new RuntimeException('No database'));
        abort(500);
    });

    errorPagesAssertPlainPage($this->actingAs($user)->get('/error-pages-no-database'), 500, '');
});

test('without a database, a visit of the application gets the page of a visitor, as an answer that the application can show', function () {
    $user = User::factory()->withUserProfile()->create();
    Route::middleware('web')->get('/error-pages-no-database', static function () {
        DB::beforeExecuting(static fn () => throw new RuntimeException('No database'));
        abort(503);
    });

    $this->actingAs($user)->get('/error-pages-no-database', errorPagesVisit())->assertStatus(503)
        ->assertHeader('X-Inertia', 'true')
        ->assertJsonPath('component', 'Error')
        ->assertJsonPath('props.status', 503)
        ->assertJsonPath('props.instance', InstanceValues::pageProp())
        ->assertJsonPath('props.communityOfReader', null)
        ->assertJsonMissingPath('props.auth');
});

test('the page of the framework for an error is the one of the application', function () {
    foreach (ErrorPages::TEXTS as $status => ['title' => $title]) {
        expect(view()->file(resource_path("views/errors/{$status}.blade.php"))->render())->toContain('<h1 id="error-title">'.e($title).'</h1>');
    }
});

test('the server and the application say the same words, and the page without the application has its colors', function () {
    $texts = (string) file_get_contents(base_path('apps/knowii/src/Components/Errors/error-texts.ts'));
    foreach (ErrorPages::TEXTS as $status => ['title' => $title, 'reason' => $reason]) {
        expect($texts)->toContain("{$status}: { title: '{$title}', reason: '{$reason}' }");
    }

    $page = (string) file_get_contents(resource_path('views/errors/page.blade.php'));
    $styles = (string) file_get_contents(base_path('apps/knowii/src/styles.css'));
    preg_match_all('/--[a-z-]+: (#[0-9a-f]{6}|rgb\([^)]*\));/', $page, $colors);
    expect(count($colors[1]))->toBeGreaterThan(20)
        // The theme that the person chose, or else the one of the system
        ->and($page)->toContain("getItem('knowii-theme')")->toContain('@media (prefers-color-scheme: light)')
        ->and((string) file_get_contents(resource_path('views/app.blade.php')))->toContain("getItem('knowii-theme')");
    foreach (array_unique($colors[1]) as $color) {
        expect($styles)->toContain($color);
    }
});

test('a form of the application that comes too late goes back to its page, which says so', function (string $method) {
    $user = User::factory()->withUserProfile()->create();

    $response = $this->actingAs($user)->from('/dashboard')->call($method, '/error-pages-test/419', server: $this->transformHeadersToServerVars(errorPagesVisit()));

    // A 303: the browser asks for the page with GET, also after a DELETE
    $response->assertStatus(303)->assertRedirect('/dashboard')
        ->assertSessionHasErrors([ErrorPages::EXPIRED_FORM_ERROR => ErrorPages::EXPIRED_FORM_MESSAGE]);
})->with(['POST', 'PUT', 'DELETE']);

test('the code that comes too late in the set-up of the second factor says to start the set-up again, which has ended', function () {
    $user = User::factory()->withUserProfile()->create();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    $this->get('/user/profile')->assertOk();
    $this->post('/user/two-factor-authentication')->assertRedirect();
    // The page with the code to scan
    $this->get('/user/profile')->assertOk();
    expect($user->fresh()?->two_factor_secret)->not->toBeNull();
    // The framework does not ask for the token of a form in tests
    app()->bind(PreventRequestForgery::class, static fn (): PreventRequestForgery => new class(app(), app('encrypter')) extends PreventRequestForgery
    {
        protected function runningUnitTests(): bool
        {
            return false;
        }
    });

    // Jetstream reads the clock of the system
    $this->withSession(['two_factor_confirming_at' => time() - 60]);
    $this->from('/user/profile')->post('/user/confirmed-two-factor-authentication', ['code' => '123456'], errorPagesVisit())
        ->assertStatus(303)->assertRedirect('/user/profile')
        ->assertSessionHasErrors([ErrorPages::EXPIRED_FORM_ERROR => ErrorPages::EXPIRED_SET_UP_MESSAGE]);

    $this->get('/user/profile')->assertOk();
    expect($user->fresh()?->two_factor_secret)->toBeNull();
});

test('a form that comes after the end of the session is an error of the form, on the sign-in page', function () {
    $this->from('/user/profile')->put('/user/password', [], errorPagesVisit())
        ->assertRedirect('/login')
        ->assertSessionHasErrors([ErrorPages::EXPIRED_FORM_ERROR => ErrorPages::EXPIRED_FORM_MESSAGE]);

    // The page of the form asks for a sign-in too: the error goes on to the sign-in page
    $this->get('/user/profile', errorPagesVisit())->assertRedirect('/login')->assertSessionHas('errors');
});

test('the page of a limit says when the person can try again', function () {
    RateLimiter::for('error-pages', static fn (Request $request): Limit => Limit::perMinute(1)->by('error-pages'));
    Route::middleware(['web', 'throttle:error-pages'])->get('/error-pages-limit', static fn () => 'ok');

    $this->get('/error-pages-limit')->assertOk();
    $response = $this->get('/error-pages-limit')->assertStatus(429)->assertInertia(fn ($page) => $page->component('Error')->where('status', 429));

    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and($response->headers->get('X-RateLimit-Limit'))->toBe('1');
});

test('the shared props of the application stay when it can give its page', function () {
    $this->get('/error-pages-test/500')->assertStatus(500);

    expect(Inertia::getShared())->toHaveKey('legalPages');
});

test('"Try again" is on the page of an error that can go away, and goes to the same address or to the page of the form', function () {
    $sender = url('/contact?topic=help');
    foreach ([403 => null, 404 => null, 419 => '', 429 => '', 500 => '', 503 => ''] as $status => $address) {
        $this->get("/error-pages-test/{$status}")->assertInertia(fn ($page) => $page->where('tryAgain', $address));
        // The address of a form can have no page of its own
        $this->post("/error-pages-test/{$status}", [], ['Referer' => $sender])->assertStatus($status)
            ->assertInertia(fn ($page) => $page->where('tryAgain', $address === null ? null : $sender));
    }
});

test('the page of an error says whether it answers the form itself, or the page that the form led to', function (int $status) {
    Route::middleware('web')->post('/error-pages-form', static fn () => redirect("/error-pages-test/{$status}"));

    $this->post("/error-pages-test/{$status}")->assertInertia(fn ($page) => $page->where('isOfForm', true));
    $this->followingRedirects()->post('/error-pages-form')->assertStatus($status)
        ->assertInertia(fn ($page) => $page->component('Error')->where('isOfForm', false));
})->with([403, 404, 429, 500, 503]);

test('"Try again" never leaves the instance', function (string $sender) {
    $this->post('/error-pages-test/500', [], ['Referer' => $sender])->assertInertia(fn ($page) => $page->where('tryAgain', null));

    $this->app->usePublicPath(sys_get_temp_dir().'/knowii-no-public-'.bin2hex(random_bytes(4)));
    errorPagesAssertPlainPage($this->post('/error-pages-test/500', [], ['Referer' => $sender]), 500);
})->with(['', 'https://other.example/contact', 'javascript:alert(1)', fn (): string => url('/').'.other.example/contact', fn (): string => url('/').'@other.example/contact']);

test('the plain page of a form goes back to the page of the form', function () {
    $this->app->usePublicPath(sys_get_temp_dir().'/knowii-no-public-'.bin2hex(random_bytes(4)));

    errorPagesAssertPlainPage($this->post('/error-pages-test/419', [], ['Referer' => url('/contact')]), 419, url('/contact'));
    // The address is a text of the browser: never code of the page
    $sender = url('/contact').'?a="><b>x';
    errorPagesAssertPlainPage($this->post('/error-pages-test/419', [], ['Referer' => $sender]), 419, e($sender));
});

test('a member has a way back to the community of the address, and nobody else', function () {
    $c = communityWithMembers();
    $community = $c['community'];
    $home = "/community/{$community->slug}";
    $wayBack = ['name' => $community->name, 'slug' => $community->slug];

    foreach (['owner', 'member'] as $reader) {
        foreach (["{$home}/no-such-part", "{$home}/space/no-such-space"] as $url) {
            $this->actingAs($c[$reader])->get($url)->assertNotFound()
                ->assertInertia(fn ($page) => $page->component('Error')->where('communityOfReader', $wayBack));
        }
    }
    // Outside a community, also when the address holds its name, and in one that does not exist
    foreach (['/no-such-page', "/no-such-page/{$community->slug}", '/community', '/community/no-such-community/members'] as $url) {
        $this->actingAs($c['member'])->get($url)->assertNotFound()->assertInertia(fn ($page) => $page->where('communityOfReader', null));
    }
});

test('an error that can go away has no way back to the community: "Try again" is the way on', function () {
    $c = communityWithMembers();
    Route::middleware('web')->get('/community/{community}/error-pages-failure', static fn () => abort(500));

    $this->actingAs($c['member'])->get("/community/{$c['community']->slug}/error-pages-failure")->assertStatus(500)
        ->assertInertia(fn ($page) => $page->where('tryAgain', '')->where('communityOfReader', null));
});

test('for a person who is not a member, an address in a community and one in a community that does not exist give the same page', function (?string $reader) {
    $c = communityWithMembers();
    $answerOf = function (string $slug) use ($c, $reader): array {
        $client = $reader === null ? $this : $this->actingAs($c[$reader]);
        $answer = $client->get("/community/{$slug}/no-such-part", errorPagesVisit())->assertNotFound();

        // Only the address that the person asked for is another one
        return json_decode(str_replace($slug, 'SLUG', (string) $answer->getContent()), true);
    };

    $answer = $answerOf($c['community']->slug);
    expect($answer['props']['communityOfReader'])->toBeNull()
        ->and($answer)->toEqual($answerOf('no-such-community'));
})->with([null, 'outsider']);

test('a hidden space gives a member the way back to the community, and no word about the space', function () {
    $c = communityWithMembers();
    $space = Space::factory()->create(['community_id' => $c['community']->id, 'visibility' => 'groups', 'show_locked' => false, 'name' => 'SECRET-SPACE-NAME']);

    $response = $this->actingAs($c['member'])->get("/community/{$c['community']->slug}/space/{$space->slug}")->assertForbidden();

    $response->assertInertia(fn ($page) => $page->component('Error')->where('communityOfReader.slug', $c['community']->slug));
    expect((string) $response->getContent())->not->toContain('SECRET-SPACE-NAME');
});

test('the words of a maintenance have the name of the instance', function () {
    config(['app.name' => 'Harbour & Co']);

    expect(ErrorPages::texts(503)['reason'])->toBe('Harbour & Co is under maintenance. Come back in a few minutes.');
    $this->get('/error-pages-test/503')->assertInertia(fn ($page) => $page->where('instanceName', 'Harbour & Co'));
});
