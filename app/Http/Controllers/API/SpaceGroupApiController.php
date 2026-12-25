<?php

namespace App\Http\Controllers\API;

use App\Contracts\SpaceGroups\CreatesSpaceGroups;
use App\Contracts\SpaceGroups\DeletesSpaceGroups;
use App\Contracts\SpaceGroups\ReordersSpaceGroups;
use App\Contracts\SpaceGroups\SetsSpaceGroupAccessGroups;
use App\Contracts\SpaceGroups\UpdatesSpaceGroups;
use App\Enums\KnowiiApiResponseCategory;
use App\Enums\KnowiiApiResponseType;
use App\Http\Controllers\Controller;
use App\Models\Community;
use App\Models\SpaceGroup;
use App\Support\PublicCommunity;
use App\Support\SpaceTree;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Space groups of a community (#1173). Changes are delegated to the actions (ADR 0006).
 */
class SpaceGroupApiController extends Controller
{
    use ApiResponses;

    /**
     * The value of `include` that adds the spaces shown locked (#1421, ADR 0082)
     */
    public const string INCLUDE_LOCKED = 'locked';

    /**
     * List the space groups of the community with their spaces, limited to the spaces that the user reads. A visitor and a
     * signed-in person who is not a member get the public spaces only, without any chat space, when the community has
     * a public space (#1485, ADR 0044): 404 to a visitor and 403 to the signed-in person otherwise.
     *
     * The space groups, and the spaces of each one, are in the order of the navigation. `position` is only in the answer
     * of a person who manages the spaces of the community.
     *
     * With `include=locked`, a member gets the navigation (#1421, ADR 0082): the same list plus, in their place, the spaces
     * that the managers show locked and that the member cannot read. Such an entry has only `cuid`, `name`, `slug`,
     * `emoji`, `type`, `space_group_cuid` and `locked: true`; every other entry has `locked: false`. A space group that
     * holds only locked spaces is listed. For a member, another value of `include` is a 400. The parameter changes nothing
     * for a visitor and a person who is not a member: they get the public spaces, whatever it holds.
     *
     * @throws ValidationException
     */
    #[QueryParameter('include', description: 'locked: add the spaces that the managers show locked to the member, with their locked shape only. The one accepted value: another one is a 400 for a member', type: 'string', example: self::INCLUDE_LOCKED)]
    final public function index(Request $request, Community $community): JsonResponse
    {
        if (! PublicCommunity::isMember($request->user(), $community)) {
            PublicCommunity::ensureExists($community, $request);

            return self::success('Space groups', null, PublicCommunity::tree($community, $request->user())->toResourceCollection());
        }

        Gate::authorize('view', $community);

        $input = Validator::make($request->only(['include']), [
            'include' => ['sometimes', 'string', Rule::in([self::INCLUDE_LOCKED])],
        ])->validate();

        if (($input['include'] ?? null) === self::INCLUDE_LOCKED) {
            $navigation = SpaceTree::forNavigation($community, $request->user(), $request);

            // An empty navigation stays a JSON list
            return response()->json(new KnowiiApiResponse(KnowiiApiResponseCategory::Business, KnowiiApiResponseType::Success, 'Space groups', null, $navigation)->asList()->jsonSerialize());
        }

        $groups = SpaceTree::for($community, $request->user());

        return self::success('Space groups', null, $groups->toResourceCollection());
    }

    /**
     * Create a space group at the end of the navigation.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('name', description: 'Name of the space group (2 to 64 characters)', required: true, type: 'string', example: 'Start Here')]
    final public function store(Request $request, Community $community): JsonResponse
    {
        $input = $request->only(['name']);

        $spaceGroup = app(CreatesSpaceGroups::class)->create($request->user() ?? throw new AuthenticationException, $community, $input);

        return self::created($spaceGroup->toResource(), 'Space group created successfully');
    }

    /**
     * Rename a space group.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('name', description: 'Name of the space group (2 to 64 characters)', required: true, type: 'string', example: 'Start Here')]
    final public function update(Request $request, Community $community, SpaceGroup $spaceGroup): JsonResponse
    {
        $input = $request->only(['name']);

        $spaceGroup = app(UpdatesSpaceGroups::class)->update($request->user() ?? throw new AuthenticationException, $spaceGroup, $input);

        return self::success('Space group updated successfully', null, $spaceGroup->toResource());
    }

    /**
     * Delete an empty space group.
     *
     * @throws AuthenticationException
     */
    final public function destroy(Request $request, Community $community, SpaceGroup $spaceGroup): Response
    {
        app(DeletesSpaceGroups::class)->delete($request->user() ?? throw new AuthenticationException, $spaceGroup);

        return self::deleted();
    }

    /**
     * Set the order of all the space groups of the community.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('space_group_cuids', description: 'Every space group of the community, once, in the new order', required: true, type: 'array<string>')]
    final public function reorder(Request $request, Community $community): JsonResponse
    {
        $input = $request->only(['space_group_cuids']);

        $groups = app(ReordersSpaceGroups::class)->reorder($request->user() ?? throw new AuthenticationException, $community, $input);

        return self::success('Space groups reordered successfully', null, $groups->toResourceCollection());
    }

    /**
     * List the access groups that open the whole space group, by name (#1422, ADR 0041).
     */
    final public function accessGroups(Community $community, SpaceGroup $spaceGroup): JsonResponse
    {
        Gate::authorize('viewAccessGroups', $community);

        $groups = $spaceGroup->accessGroups()->withCount(['members', 'spaces', 'spaceGroups'])->orderBy('access_groups.name')->get();

        return self::success('Access groups of the space group', null, $groups->toResourceCollection());
    }

    /**
     * Replace the access groups that open the whole space group (#1422, ADR 0041). Their members read every space of
     * the group that has the groups visibility, the spaces added later included. An empty list removes every link.
     * Owner, admins, and moderators with the manage spaces right.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('access_groups', description: 'Cuids of the access groups of the community: replaces the current ones. An empty list removes them all', required: true, type: 'array<string>', example: ['k2j4h6g8f0d2s4a6p8o0i2u4'])]
    final public function setAccessGroups(Request $request, Community $community, SpaceGroup $spaceGroup): JsonResponse
    {
        $group = app(SetsSpaceGroupAccessGroups::class)->set($request->user() ?? throw new AuthenticationException, $spaceGroup, $request->only(['access_groups']));

        return self::success('Access groups of the space group saved', null, $group->accessGroups()->withCount(['members', 'spaces', 'spaceGroups'])->orderBy('access_groups.name')->get()->toResourceCollection());
    }
}
