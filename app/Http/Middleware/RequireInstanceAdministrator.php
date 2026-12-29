<?php

namespace App\Http\Middleware;

use App\Support\InstanceAdministrators;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The routes of the administrators of the instance (#1910, ADR 0090) ask who the person is, right after the sign-in: before the
 * ability of a token, the limits and the item of the address. An ability limits a token, never a person: a session and a token with
 * every ability pass each check of an ability. The mark on the request opens the address (HideInstanceRoutes).
 */
class RequireInstanceAdministrator
{
    /**
     * Request attribute: an administrator of the instance is here
     */
    public const string PASSED_ATTRIBUTE = 'knowii.instance_administrator';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! InstanceAdministrators::has($request->user())) {
            throw new NotFoundHttpException;
        }
        $request->attributes->set(self::PASSED_ATTRIBUTE, true);

        return $next($request);
    }
}
