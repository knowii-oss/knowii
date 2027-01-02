<?php

namespace App\Http\Controllers\Inertia;

use App\Http\Resources\UserCohortResource;
use App\Http\Resources\UserProgramResource;
use App\Models\User;
use App\Support\AccountPlaces;
use App\Support\CohortPages;
use App\Support\Pagination;
use App\Support\UserPrograms;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Routing\Controller;
use Inertia\Response;
use Laravel\Jetstream\Jetstream;

/**
 * The page "Your programs" (#1868, design 6.4): what the person started, in all their communities. The first page of the list comes with
 * the page, and more load from `GET user/programs`. Without a start, it names the communities that have a program.
 */
class MyProgramsController extends Controller
{
    final public function index(Request $request): Response
    {
        /** @var User $user The route needs an account */
        $user = $request->user();
        JsonResource::withoutWrapping();

        // WARNING: aligned with the props of Pages/Programs/Mine.tsx
        return Jetstream::inertia()->render($request, 'Programs/Mine', [
            'programs' => static function () use ($request, $user): array {
                $page = (new Pagination(UserPrograms::PER_PAGE, 0))->apply(UserPrograms::query($user));

                return [
                    'items' => UserPrograms::load($user, $page['items'])->toResourceCollection(UserProgramResource::class)->resolve($request),
                    'pagination' => $page['metadata']['pagination'],
                ];
            },
            // The line of the cohort in the card of its program (#2063)
            'cohorts' => static fn (): ResourceCollection => CohortPages::ofPerson($user)->toResourceCollection(UserCohortResource::class),
            // The name of the community on each program, for a person who is in several
            'showCommunity' => static fn (): bool => AccountPlaces::of($request, $user)->communities > 1,
            'communities' => static fn (): array => AccountPlaces::of($request, $user)->hasPrograms ? [] : UserPrograms::placesToStart($user),
        ]);
    }
}
