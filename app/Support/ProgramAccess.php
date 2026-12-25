<?php

namespace App\Support;

use App\ApiRoutes;
use App\Models\Community;
use App\Models\Program;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Gate;

/**
 * The answer for a program that a person does not see (#1861, ADR 0085): the one of a program that does not exist, for every
 * route of the programs.
 */
final class ProgramAccess
{
    /**
     * The binding of `{program}`: the program of the community of the route, when this reader sees it. The explicit bindings
     * run before the implicit ones, so nothing of the program is read before this check
     *
     * @throws ModelNotFoundException<Program>
     */
    public static function bindRoute(string $cuid, Route $route): Program
    {
        // The community of the route is still its cuid here
        $community = $route->parameter(ApiRoutes::PARAM_COMMUNITY);
        $communityCuid = $community instanceof Community ? $community->cuid : $community;
        $reader = request()->user();

        $program = is_string($communityCuid)
            ? Program::query()->where('cuid', $cuid)->whereRelation('community', 'cuid', $communityCuid)->with('community')->first()
            : null;
        if ($program === null || $reader === null || ! Gate::forUser($reader)->allows('view', $program)) {
            throw (new ModelNotFoundException)->setModel(Program::class, [$cuid]);
        }

        return $program;
    }

    /**
     * A person who is not a member of the community learns nothing of its programs, not even that a right is missing
     *
     * @throws ModelNotFoundException<Community>
     */
    public static function ensureMember(User $user, Community $community): void
    {
        if (! $user->belongsToCommunity($community)) {
            throw (new ModelNotFoundException)->setModel(Community::class, [$community->cuid]);
        }
    }

    /**
     * The list of the programs: for the members of a shared community
     *
     * @throws ModelNotFoundException<Community>
     */
    public static function ensureListIsVisible(User $user, Community $community): void
    {
        if (! Gate::forUser($user)->allows('viewAny', [Program::class, $community])) {
            throw (new ModelNotFoundException)->setModel(Community::class, [$community->cuid]);
        }
    }
}
