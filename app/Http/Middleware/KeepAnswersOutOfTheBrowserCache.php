<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Support\Header;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the browser and the caches between keep of an answer. Two rules:
 *
 * 1. A page (a full page or an Inertia answer) and a JSON answer for a person who is signed in, with the session or with a
 *    token, are never stored (`no-store`). "Back" to a page that loaded in full asks the server again, and the server decides
 *    who reads it. The pages that the application changes by itself are in the history of the tab, encrypted
 *    (App\Support\BrowserHistory).
 * 2. An answer with a part of a page is another answer than the full page (`Vary`), also for a visitor.
 *
 * A file, an image and each answer for a visitor keep their own rules. First in the web group and in the group of the API:
 * an error or a refusal that another middleware gives comes back through it too.
 */
class KeepAnswersOutOfTheBrowserCache
{
    /**
     * What a request asks of a page, in a visit of the application
     */
    private const array PARTS_OF_A_PAGE = [Header::INERTIA, Header::PARTIAL_COMPONENT, Header::PARTIAL_ONLY, Header::PARTIAL_EXCEPT];

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        // An answer that names no type is a page: it gets `text/html` when it is sent (the page of an error comes so)
        $type = $response->headers->get('Content-Type') ?? ($response->isEmpty() ? '' : 'text/html');
        $isPage = str_starts_with($type, 'text/html') || $response->headers->has(Header::INERTIA);
        if ($isPage) {
            $named = $response->getVary();
            $response->setVary(array_values(array_filter(self::PARTS_OF_A_PAGE, static fn (string $header): bool => ! in_array($header, $named, true))), false);
        }
        // `application/json`, and the types that are JSON too (`application/problem+json`)
        if (($isPage || preg_match('#^[^;]*[/+]json\b#i', $type) === 1) && self::isSignedIn($request)) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }

    /**
     * Without a question to the database: the page of its failure comes here too
     */
    private static function isSignedIn(Request $request): bool
    {
        $session = Auth::guard('web');

        return $session->hasUser()
            // The guard that the sign-in check of the route chose: it found the account by the session or by a token
            || Auth::guard()->hasUser()
            || ($request->hasSession() && $request->session()->has($session->getName()));
    }
}
