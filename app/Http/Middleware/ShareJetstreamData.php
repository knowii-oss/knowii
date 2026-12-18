<?php

namespace App\Http\Middleware;

use App\Http\Resources\PageAccountResource;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Laravel\Jetstream\Http\Middleware\ShareInertiaData;
use Symfony\Component\HttpFoundation\Response;

/**
 * The shared data of Jetstream, with the account of the page as an API resource (ADR 0005): `auth.user` is
 * PageAccountResource, never the model with the relations that the request loaded on it. Jetstream resolves its
 * middleware from the container: JetstreamServiceProvider binds this class in its place. It runs early in the `web` group,
 * so an error page that comes before HandleInertiaRequests has the same account.
 */
class ShareJetstreamData extends ShareInertiaData
{
    /**
     * @param  Request  $request
     * @param  callable  $next
     * @return Response
     */
    public function handle($request, $next)
    {
        return parent::handle($request, static function (Request $request) use ($next) {
            Inertia::share('auth', [
                // Read when the answer is built, for the account of that moment
                'user' => static function () use ($request) {
                    $user = $request->user();

                    return $user instanceof User ? PageAccountResource::make($user)->resolve($request) : null;
                },
            ]);

            return $next($request);
        });
    }
}
