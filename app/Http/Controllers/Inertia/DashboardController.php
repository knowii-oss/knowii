<?php

namespace App\Http\Controllers\Inertia;

use App\Support\OwnedCommunities;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Controller;
use Inertia\Response;
use Laravel\Jetstream\Jetstream;
use Laravel\Jetstream\RedirectsActions;

class DashboardController extends Controller
{
    use RedirectsActions;

    /**
     * Show the community management screen.
     */
    final public function show(Request $request): Response
    {

        // The communities of the user
        $communities = $request->user()?->allCommunities() ?? collect();

        // Disable wrapping for the data we return to the frontend from this controller
        // This lets us use the API Resources classes without the wrapping that is normally applied
        JsonResource::withoutWrapping();

        // WARNING: The props passed here must remain aligned with the props expected by the page
        return Jetstream::inertia()->render($request, 'Dashboard', [
            'communities' => $communities->toResourceCollection(),
            // The account owns the most shared communities that one account can own here (ADR 0077): the words that the
            // create dialog shows before the person types. Null while one more can be created
            'sharedCommunityLimit' => $request->user() === null ? null : OwnedCommunities::messageFor($request->user()),
        ]);
    }
}
