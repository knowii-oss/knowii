<?php

namespace App\Http\Controllers\Inertia;

use App\Enums\KnowiiNoAccessKind;
use App\Enums\KnowiiProgramState;
use App\Http\Resources\ProgramResource;
use App\Models\Community;
use App\Models\Program;
use App\Models\User;
use App\Support\CommunityRoles;
use App\Support\NoAccess;
use App\Support\ProgramAccess;
use App\Support\ProgramPaths;
use App\Support\SpaceTree;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Response;
use Laravel\Jetstream\Jetstream;

/**
 * The pages of the programs (#1862, ADR 0085), to read: the catalog of a community and the page of one program. A person who
 * is not a member gets the answer of the member directory. A member gets a missing page for a draft, for a program that does
 * not exist and in a personal community.
 *
 * Every prop is a closure: a reload after a live event builds only the props that it asks for.
 */
class ProgramController extends Controller
{
    /**
     * The published programs, in the order of the managers, with their numbers and without their steps. The people who write
     * the programs get the drafts too.
     */
    public function index(Request $request, string $communitySlug): Response
    {
        [$community, $reader] = self::open($request, $communitySlug);
        ProgramAccess::ensureListIsVisible($reader, $community);
        // Two props ask for it, and a reload can ask for one of them: the role is read when the first one asks
        $known = null;
        $canManage = static function () use (&$known, $reader, $community): bool {
            return $known ??= self::manages($reader, $community);
        };

        // WARNING: aligned with the props of Pages/Programs/Index.tsx
        return Jetstream::inertia()->render($request, 'Programs/Index', [
            ...self::shell($request, $community),
            'programs' => static function () use ($community, $canManage): ResourceCollection {
                $manages = $canManage();
                $states = $manages ? [KnowiiProgramState::Published, KnowiiProgramState::Draft] : [KnowiiProgramState::Published];
                $programs = $community->programs()->whereIn('state', $states)->orderBy('position')->orderBy('id')->get();
                ProgramPaths::counts($programs);
                $programs->each(static function (Program $program) use ($manages): void {
                    $program->readerManages = $manages;
                });

                return $programs->toResourceCollection();
            },
            'canManage' => $canManage,
        ]);
    }

    /**
     * One program with its path, as this reader gets it: a closed step gives nothing of its target.
     */
    public function show(Request $request, string $communitySlug, string $programSlug): Response
    {
        [$community, $reader] = self::open($request, $communitySlug);
        // The role of the reader is read once, for the page and for its steps
        [$manages, $program] = CommunityRoles::withKnownReader($reader, $community, static fn (): array => [
            self::manages($reader, $community),
            ProgramAccess::findBySlug($reader, $community, $programSlug),
        ]);

        // WARNING: aligned with the props of Pages/Programs/Show.tsx
        return Jetstream::inertia()->render($request, 'Programs/Show', [
            ...self::shell($request, $community),
            'program' => static function () use ($reader, $program, $manages): ProgramResource {
                ProgramPaths::load($reader, new Collection([$program]), $manages);

                return $program->toResource();
            },
        ]);
    }

    /**
     * The community of the address and its reader, after the check that every page of a community makes
     *
     * @return array{Community, User}
     */
    private static function open(Request $request, string $communitySlug): array
    {
        $community = Community::where('slug', $communitySlug)->firstOrFail();
        NoAccess::authorizeView($request, $community, $community, KnowiiNoAccessKind::Community);
        /** @var User $reader The route needs an account */
        $reader = $request->user();
        JsonResource::withoutWrapping();

        return [$community, $reader];
    }

    /**
     * @return array<string, \Closure>
     */
    private static function shell(Request $request, Community $community): array
    {
        return [
            'community' => static fn () => $community->toResource()->withLargeFields(),
            'spaceGroups' => static fn () => SpaceTree::forNavigation($community, $request->user(), $request),
        ];
    }

    private static function manages(User $reader, Community $community): bool
    {
        return Gate::forUser($reader)->allows('manage', [Program::class, $community]);
    }
}
