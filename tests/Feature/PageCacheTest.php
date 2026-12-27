<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/*
 * What the browser keeps of a page (App\Http\Middleware\KeepPagesOutOfTheBrowserCache)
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
