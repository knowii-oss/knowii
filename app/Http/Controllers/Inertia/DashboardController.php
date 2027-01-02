<?php

namespace App\Http\Controllers\Inertia;

use App\Contracts\Communities\UpdatesGettingStarted;
use App\Http\Resources\GettingStartedResource;
use App\Http\Resources\UserCohortResource;
use App\Http\Resources\UserProgramResource;
use App\Models\User;
use App\Support\AccountPlaces;
use App\Support\CohortPages;
use App\Support\GettingStarted;
use App\Support\OwnedCommunities;
use App\Support\PlanGate;
use App\Support\UserPrograms;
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
            // What a new shared community is here, when nobody can choose it (#1910). Else the page has no such prop
            ...($newCommunity = PlanGate::newCommunity()) === null ? [] : ['new_community' => $newCommunity],
            // The "Getting started" card of the newest membership that has an open one, with its community, or null (#1398).
            // A closure: a reload of other props neither reads the steps nor finishes the card
            'gettingStarted' => static fn (): ?GettingStartedResource => self::gettingStarted($request->user()),
            // The programs of the last activity that the person goes on with (#1868), in all their communities. A person who started
            // none costs no query more: the user menu asked already
            'programs' => static fn (): array => ($user = $request->user()) !== null && AccountPlaces::of($request, $user)->hasPrograms
                ? UserPrograms::onDashboard($user)->toResourceCollection(UserProgramResource::class)->resolve($request) : [],
            // The places that somebody keeps for the person, and the cohort of each of their programs (#2063). One query for a person without one
            'cohorts' => static fn (): array => ($user = $request->user()) === null ? [] : CohortPages::ofPerson($user)->toResourceCollection(UserCohortResource::class)->resolve($request),
            'showCommunity' => static fn (): bool => ($user = $request->user()) !== null && AccountPlaces::of($request, $user)->communities > 1,
        ]);
    }

    private static function gettingStarted(?User $user): ?GettingStartedResource
    {
        $community = $user === null ? null : GettingStarted::newestOpenCommunity($user);
        if ($user === null || $community === null) {
            return null;
        }

        $card = app(UpdatesGettingStarted::class)->showOnPage($user, $community);

        return $card === null ? null : GettingStartedResource::make($card->withCommunity($community));
    }
}
