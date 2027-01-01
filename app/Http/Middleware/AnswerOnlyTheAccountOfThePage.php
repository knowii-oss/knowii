<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Traits\ApiResponses;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Support\Header;
use Symfony\Component\HttpFoundation\Response;

/**
 * A page belongs to the account that opened it (ADR 0107). Each request of a page of the application names that account in a header, and
 * it is carried out for that account only: for a page of Ana, the session of Cem in the same browser is the end of her sign-in.
 *
 * 1. The session has another account: 401, with the name of that account for the person who reads the page. A visit to a whole page is
 *    a link to it: the browser loads it in full, and it is a page of the account of now.
 * 2. Nobody is signed in: 401 on the API, also where visitors read, for a part of a page that visitors read, and for a load that no
 *    person asked for. Another page address keeps its own sign-in check.
 *
 * A request without the header goes on as before: a page of a visitor, a link that the browser opens, a client with a token. It comes
 * right after the end of an outdated session and before every other check of the route (the priority list of bootstrap/app.php):
 * PageAccountTest looks for it on each route that has a session.
 */
class AnswerOnlyTheAccountOfThePage
{
    use ApiResponses;

    /**
     * The cuid of the account of the page.
     *
     * WARNING: aligned with PAGE_ACCOUNT_HEADER (page-account.ts)
     */
    public const string ACCOUNT_HEADER = 'X-Knowii-Account';

    /**
     * On a load that no person asked for: the open page stays, whatever the answer.
     *
     * WARNING: aligned with BACKGROUND_HEADER (page-account.ts)
     */
    public const string BACKGROUND_HEADER = 'X-Knowii-Background';

    /**
     * The key of the metadata of the refusal: the name of the account of the session, null when nobody is signed in.
     *
     * WARNING: aligned with SIGNED_IN_AS (page-account.ts)
     */
    public const string SIGNED_IN_AS = 'signed_in_as';

    public const string WORDS = 'Nothing was sent or loaded: this page was opened with another account.';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $account = $request->headers->get(self::ACCOUNT_HEADER);
        if ($account === null) {
            return $next($request);
        }
        $user = $request->hasSession() ? Auth::guard('web')->user() : null;
        if ($user instanceof User) {
            return $user->cuid === $account ? $next($request) : self::ofAnotherAccount($request, $user);
        }

        // A token names its own account
        return $request->bearerToken() === null && self::isForTheOpenPage($request) ? self::refusal('Unauthenticated.', null) : $next($request);
    }

    private static function ofAnotherAccount(Request $request, User $user): Response
    {
        if (! self::isForAWholePage($request)) {
            return self::refusal(self::WORDS, $user->name);
        }
        // The words that wait for the next page wait for the full load
        $request->session()->reflash();

        return Inertia::location($request->fullUrl());
    }

    private static function isForAWholePage(Request $request): bool
    {
        return $request->isMethod('GET') && $request->hasHeader(Header::INERTIA)
            && ! $request->hasHeader(Header::PARTIAL_COMPONENT) && ! $request->hasHeader(self::BACKGROUND_HEADER);
    }

    private static function isForTheOpenPage(Request $request): bool
    {
        return $request->is('api/*')
            // The sign-in page is where the end of an outdated session leads to
            || ($request->hasHeader(self::BACKGROUND_HEADER) && ! $request->routeIs('login'))
            || ($request->hasHeader(Header::PARTIAL_COMPONENT) && in_array('auth.optional', $request->route()?->gatherMiddleware() ?? [], true));
    }

    private static function refusal(string $words, ?string $signedInAs): JsonResponse
    {
        return self::authenticationIssue($words, [self::SIGNED_IN_AS => $signedInAs]);
    }
}
