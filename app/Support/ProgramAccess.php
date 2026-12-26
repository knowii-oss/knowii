<?php

namespace App\Support;

use App\ApiRoutes;
use App\Enums\KnowiiProgramState;
use App\Http\Controllers\API\ProgramProgressApiController;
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
     * run before the implicit ones, so nothing of the program is read before this check. The membership comes first: for a
     * person who is not a member, each program and an address of nothing take the same queries (#1883). A person who started a program can
     * leave it whatever its state: their start and their marks are their own, also while it is a draft again (#1864)
     *
     * @throws ModelNotFoundException<Program>
     */
    public static function bindRoute(string $cuid, Route $route): Program
    {
        // The community of the route is still its cuid here
        $parameter = $route->parameter(ApiRoutes::PARAM_COMMUNITY);
        $community = is_string($parameter) ? Community::query()->where('cuid', $parameter)->first() : $parameter;
        $reader = request()->user();

        if (! $community instanceof Community || $reader === null || ! $reader->belongsToCommunity($community)) {
            throw (new ModelNotFoundException)->setModel(Program::class, [$cuid]);
        }

        $program = Program::query()->where('community_id', $community->id)->where('cuid', $cuid)->first()?->setRelation('community', $community);
        if ($program === null || ! (Gate::forUser($reader)->allows('view', $program) || self::leavesTheirStart($reader, $program, $route))) {
            throw (new ModelNotFoundException)->setModel(Program::class, [$cuid]);
        }

        return $program;
    }

    private static function leavesTheirStart(User $reader, Program $program, Route $route): bool
    {
        return $route->getActionName() === ProgramProgressApiController::class.'@leave'
            && $program->enrolments()->where('user_id', $reader->id)->exists();
    }

    /**
     * The program of a page: by its slug in the community of the address, when this reader sees it
     *
     * @throws ModelNotFoundException<Program>
     */
    public static function findBySlug(User $reader, Community $community, string $slug): Program
    {
        $program = Program::query()->where('community_id', $community->id)->where('slug', $slug)->first()?->setRelation('community', $community);
        if ($program === null || ! Gate::forUser($reader)->allows('view', $program)) {
            throw (new ModelNotFoundException)->setModel(Program::class, [$slug]);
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
     * Whether the pages of the community show the way to its programs (#1862): a program is there for the member. The people
     * who write the programs always have it, without a query for the programs
     */
    public static function showsPrograms(User $member, Community $community): bool
    {
        $gate = Gate::forUser($member);

        return $gate->allows('viewAny', [Program::class, $community])
            && ($gate->allows('manage', [Program::class, $community])
                || $community->programs()->where('state', KnowiiProgramState::Published)->exists());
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
