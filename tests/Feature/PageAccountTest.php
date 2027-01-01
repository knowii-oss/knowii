<?php

use App\ApiRoutes;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Spaces\SpaceTreeChanged;
use App\Http\Middleware\AnswerOnlyTheAccountOfThePage;
use App\Http\Middleware\EndOutdatedSessions;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Comment;
use App\Models\Community;
use App\Models\Post;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Support\Header;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

/*
 * A page belongs to the account that opened it (ADR 0107): a request that names the account of its page is carried out for this account
 * only. The tests use real cookies, and the header that the page sends with each request.
 */

function pageAccountPerson(string $name): User
{
    return User::factory()->withUserProfile()->withPersonalCommunity()->create(['name' => $name])->fresh();
}

/**
 * The headers of a request of a page of this account
 *
 * @param  array<string, string>  $more
 * @return array<string, string>
 */
function pageOf(?User $account, array $more = []): array
{
    return [
        'Referer' => config('app.url'), 'Origin' => config('app.url'),
        ...($account === null ? [] : [AnswerOnlyTheAccountOfThePage::ACCOUNT_HEADER => $account->cuid]),
        ...$more,
    ];
}

/**
 * @param  array<string, string>  $more
 * @return array<string, string>
 */
function visitOf(?User $account, array $more = []): array
{
    return pageOf($account, [Header::INERTIA => 'true', Header::VERSION => (string) app(HandleInertiaRequests::class)->version(request()), 'Accept' => 'text/html, application/xhtml+xml', 'X-Requested-With' => 'XMLHttpRequest', ...$more]);
}

function expectRefusedFor(TestResponse $answer, ?string $name): void
{
    $answer->assertUnauthorized()->assertJsonPath('metadata.'.AnswerOnlyTheAccountOfThePage::SIGNED_IN_AS, $name);
    expect($answer->json('metadata'))->toHaveKey(AnswerOnlyTheAccountOfThePage::SIGNED_IN_AS);
    if ($name !== null) {
        $answer->assertJsonPath('category', 'business')->assertJsonPath('message', AnswerOnlyTheAccountOfThePage::WORDS);
    }
}

test('a comment of a page is written by the account of that page only', function () {
    Event::fake([SpaceTreeChanged::class]);
    ['community' => $community, 'member' => $ana, 'admin' => $cem] = communityWithMembers();
    $group = SpaceGroup::factory()->create(['community_id' => $community->id]);
    $post = Post::factory()->inSpace(Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Discussion]))->create();
    $address = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_POST_COMMENTS, [
        ApiRoutes::PARAM_COMMUNITY => $community->cuid, ApiRoutes::PARAM_SPACE => $post->space->cuid, ApiRoutes::PARAM_POST => $post->cuid,
    ]);
    $words = ['body' => 'Words of Ana'];
    $session = signInWithForm($cem)['session'];

    expectRefusedFor(browserWith($session)->withHeaders(pageOf($ana))->postJson($address, $words), $cem->name);
    expectRefusedFor(browserWith($session)->withHeaders(pageOf($ana))->getJson($address), $cem->name);
    expect(Comment::query()->count())->toBe(0);

    // The page of the account of the session, and a page that names nobody
    browserWith($session)->withHeaders(pageOf($cem))->postJson($address, $words)->assertCreated();
    browserWith($session)->withHeaders(pageOf(null))->postJson($address, $words)->assertCreated();
    expect(Comment::query()->pluck('author_id')->all())->toBe([$cem->id, $cem->id]);
});

test('a request for data of another account is refused on every kind of address', function (string $method, string $uri) {
    $ana = pageAccountPerson('Ana');
    $cem = signInWithForm(pageAccountPerson('Cem'))['session'];

    expectRefusedFor(browserWith($cem)->withHeaders(pageOf($ana))->json($method, $uri), 'Cem');
})->with([
    'the API' => ['GET', '/api/v1/user'],
    'an address of the API that everybody reads' => ['GET', '/api/v1/features'],
    'an address of the API that does not take this method for long' => ['POST', '/api/v1/markdown/preview'],
    'a route of Fortify' => ['GET', '/user/confirmed-password-status'],
    'the authorization of a live channel' => ['POST', '/broadcasting/auth'],
    'the sign-out' => ['POST', '/logout'],
    'the delete of the account' => ['DELETE', '/user'],
]);

test('the sign-out of a page of another account leaves the session as it is', function () {
    $ana = pageAccountPerson('Ana');
    $person = pageAccountPerson('Cem');
    $cem = signInWithForm($person)['session'];

    expectRefusedFor(browserWith($cem)->withHeaders(visitOf($ana))->post('/logout'), 'Cem');
    browserWith($cem)->get('/dashboard')->assertOk();
});

test('a visit to a whole page loads it in full for the account of now, and a part of a page is refused', function () {
    $ana = pageAccountPerson('Ana');
    $cem = signInWithForm(pageAccountPerson('Cem'))['session'];

    browserWith($cem)->withHeaders(visitOf($ana))->get('/notifications?a=1')
        ->assertStatus(409)->assertHeader(Header::LOCATION, url('/notifications?a=1'));

    expectRefusedFor(browserWith($cem)->withHeaders(visitOf($ana, [Header::PARTIAL_COMPONENT => 'Dashboard', Header::PARTIAL_ONLY => 'communities']))->get('/dashboard'), 'Cem');
    // Nobody asked for this load: the page stays, with what the person typed
    expectRefusedFor(browserWith($cem)->withHeaders(visitOf($ana, [AnswerOnlyTheAccountOfThePage::BACKGROUND_HEADER => 'true']))->get('/dashboard'), 'Cem');
    // A form keeps its words
    expectRefusedFor(browserWith($cem)->withHeaders(visitOf($ana))->put('/user/profile-information', ['name' => 'Ana B']), 'Cem');
});

test('the words for the next page wait for the full load', function () {
    Route::middleware('web')->get('/_test/say', static fn () => session()->flash('status', 'Saved'));
    Route::middleware('web')->get('/_test/read', static fn (): array => ['status' => session('status')]);
    $ana = pageAccountPerson('Ana');
    $cem = signInWithForm(pageAccountPerson('Cem'))['session'];

    browserWith($cem)->get('/_test/say')->assertOk();
    browserWith($cem)->withHeaders(visitOf($ana))->get('/dashboard')->assertStatus(409);
    browserWith($cem)->get('/_test/read')->assertExactJson(['status' => 'Saved']);
    // The next page has them, and no page after it
    browserWith($cem)->get('/_test/read')->assertExactJson(['status' => null]);
});

test('the page of a person who signed out gets no answer of a visitor from the API', function () {
    $ana = pageAccountPerson('Ana');

    foreach (['/api/v1/user', '/api/v1/features'] as $uri) {
        newBrowser();
        expectRefusedFor($this->withHeaders(pageOf($ana))->getJson($uri), null);
    }
    newBrowser();
    $this->withHeaders(pageOf(null))->getJson('/api/v1/features')->assertOk();
});

test('a page address keeps its own sign-in check when nobody is signed in', function () {
    $ana = pageAccountPerson('Ana');

    newBrowser();
    $this->withHeaders(visitOf($ana))->get('/dashboard')->assertRedirect(route('login'));
    // Nobody asked for this load: the page stays, with what the person typed
    newBrowser();
    expectRefusedFor($this->withHeaders(visitOf($ana, [AnswerOnlyTheAccountOfThePage::BACKGROUND_HEADER => 'true']))->get('/dashboard'), null);
    // The page after a sign-out, and the sign-in page that a part of a page leads to
    foreach (['/' => [], '/login' => [AnswerOnlyTheAccountOfThePage::BACKGROUND_HEADER => 'true', Header::PARTIAL_COMPONENT => 'Dashboard', Header::PARTIAL_ONLY => 'communities']] as $uri => $more) {
        newBrowser();
        $this->withHeaders(visitOf($ana, $more))->get($uri)->assertOk();
    }
});

test('a part of a page that visitors read is no answer for a person who signed out, and the whole page is one', function () {
    $ana = pageAccountPerson('Ana');
    $community = Community::factory()->create();
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Public]);
    $address = route('spaces.show', ['communitySlug' => $community->slug, 'spaceSlug' => $space->slug]);

    newBrowser();
    $page = $this->withHeaders(visitOf($ana))->get($address)->assertOk()->json('component');
    newBrowser();
    expectRefusedFor($this->withHeaders(visitOf($ana, [Header::PARTIAL_COMPONENT => $page, Header::PARTIAL_ONLY => 'community']))->get($address), null);
    // The page of a visitor names nobody
    newBrowser();
    $this->withHeaders(visitOf(null, [Header::PARTIAL_COMPONENT => $page, Header::PARTIAL_ONLY => 'community']))->get($address)->assertOk();
});

test('the sign-out of its own page works, and so does the page after it', function () {
    $ana = pageAccountPerson('Ana');
    $session = signInWithForm($ana)['session'];

    browserWith($session)->withHeaders(visitOf($ana))->post('/logout')->assertStatus(409)->assertHeader(Header::LOCATION);
    browserWith($session)->getJson('/user/confirmed-password-status')->assertUnauthorized();
});

test('a client with a token is its own account, whatever it names', function () {
    $ana = pageAccountPerson('Ana');
    $cem = pageAccountPerson('Cem');
    $token = $cem->createToken('a program', ['*'])->plainTextToken;

    foreach ([[], [AnswerOnlyTheAccountOfThePage::ACCOUNT_HEADER => $ana->cuid]] as $headers) {
        newBrowser();
        $this->withHeaders(['Authorization' => "Bearer {$token}", ...$headers])->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.cuid', $cem->cuid);
    }
});

test('every route with a session asks for the account of the page, after the end of an outdated session and before its other checks', function () {
    $wrong = [];
    $checked = 0;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $middleware = array_map(static fn (string $entry): string => explode(':', $entry, 2)[0], array_values(array_filter(app('router')->gatherRouteMiddleware($route), 'is_string')));
        if (array_intersect([StartSession::class, EnsureFrontendRequestsAreStateful::class], $middleware) === []) {
            continue;
        }
        $checked++;
        $ours = array_search(AnswerOnlyTheAccountOfThePage::class, $middleware, true);
        $ended = array_search(EndOutdatedSessions::class, $middleware, true);
        $signIn = array_find_key($middleware, static fn (string $name): bool => is_a($name, AuthenticatesRequests::class, true));
        if (! is_int($ours) || ! is_int($ended) || $ours !== $ended + 1 || ($signIn !== null && $ours > $signIn)) {
            $wrong[] = implode('|', $route->methods()).' '.$route->uri();
        }
    }

    expect($wrong)->toBe([])->and($checked)->toBeGreaterThan(250);
});
