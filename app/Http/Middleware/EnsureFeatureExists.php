<?php

namespace App\Http\Middleware;

use App\Enums\KnowiiFeature;
use App\Support\Features;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Pipeline;
use Laravel\Jetstream\Http\Middleware\ShareInertiaData;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The routes of a feature that this instance does not have (#1908, ADR 0087): `feature:<name>` answers 404, as an address that
 * does not exist, for everybody. The routes stay registered, because the image caches them.
 *
 * It runs before the sign-in check, the abilities, the limits and the bindings of the route (the priority list of
 * bootstrap/app.php), so a visitor gets the 404 too and nothing of the address is read.
 */
class EnsureFeatureExists
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $name): Response
    {
        if (Features::exists(KnowiiFeature::from($name))) {
            return $next($request);
        }

        $refuse = static fn (): never => throw new NotFoundHttpException;
        if ($request->is('api/*')) {
            $refuse();
        }

        // The page of the error shows the menu of a signed-in person from the shared data. Its middleware comes later, so it runs
        // here first, and the one of the header for the search engines: the same page and the same headers as for an address that
        // matches no route. The pipeline of the router makes the answer of the error, so that they see it. A webhook has no page: its
        // error is JSON (AnswerRefusalsInJson::ADDRESSES), and it gets the header alone
        $ofThePage = $request->is(...AnswerRefusalsInJson::ADDRESSES) ? [] : [ShareInertiaData::class, HandleInertiaRequests::class];
        /** @var Response $response */
        $response = app(Pipeline::class)->send($request)->through([...$ofThePage, AddRobotsHeader::class])->then($refuse);

        return $response;
    }
}
