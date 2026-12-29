<?php

namespace App\Http\Middleware;

use App\ApiRoutes;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * An address of the administrators of the instance (`/api/v1/instance/...`, #1910, ADR 0090) exists for them only. Everybody else gets
 * the 404 of an address that matches no route, with the same body and the same headers: also when the refusal comes from the sign-in, the
 * form token or the method of the request, and also on an instance without plans.
 *
 * It is the last middleware of the application before the routes, so its 404 goes back the same way as the one of the router. It
 * trusts one thing only: the mark of RequireInstanceAdministrator. A route that forgets this check answers nobody, and its code runs all
 * the same: PlanGrantApiTest looks for the check on each route.
 */
class HideInstanceRoutes
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (self::isInstanceAddress($request) && $request->attributes->get(RequireInstanceAdministrator::PASSED_ATTRIBUTE) !== true) {
            throw new NotFoundHttpException;
        }

        return $response;
    }

    /**
     * It reads the path as the router does: with two slashes at the start, it is another address
     */
    public static function isInstanceAddress(Request $request): bool
    {
        return str_starts_with(rawurldecode($request->getPathInfo()), '/'.ApiRoutes::BASE_PATH.'/'.ApiRoutes::INSTANCE.'/');
    }
}
