<?php

namespace App\Http\Controllers\API;

use App\Contracts\Communities\UpdatesOnboarding;
use App\Exceptions\ConflictException;
use App\Http\Controllers\Controller;
use App\Http\Resources\OnboardingResource;
use App\Models\Community;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The setting "New members" of a community (#1398, ADR 0083): the access groups that every new member gets and the
 * landing space. The owner and the admins read and replace it; the routes answer as the other settings of a community.
 * The change is delegated to the action (ADR 0006).
 */
class OnboardingApiController extends Controller
{
    use ApiResponses;

    /**
     * Read the setting "New members" (owner and admins): `access_groups`, the groups that every new member gets, by name
     * (`cuid`, `name`, `fed_by_rule`, always false: a group that an entitlement rule feeds is never marked), and
     * `landing_space` (`cuid`, `name`, `slug`, `type`, `visibility`), or null for the community home.
     */
    final public function show(Community $community): JsonResponse
    {
        Gate::authorize('manageOnboarding', $community);

        return self::success('Setting of new members', null, self::setting($community));
    }

    /**
     * Replace the setting "New members" (owner and admins). Both fields are required: the request replaces the setting.
     * It applies to the joins from now on and changes nothing for the members who are already here. A personal API token
     * also needs `groups:write` when the list of groups differs from the stored one. Never for a personal community (400).
     * A group that is not of the community, a group that an entitlement rule feeds (400 on its place in the list,
     * `access_groups.0`), a space that is not of the community or a link space (400 on `landing_space`) are refused.
     *
     * `expected` is optional: the setting that you read before the change. When the stored setting is no longer that one,
     * nothing is saved, and the 409 holds the stored setting in `data`, as the 200 does. Without it, the request replaces
     * whatever is stored.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('access_groups', description: 'Cuids of access groups of the community that every new member gets: replaces the list. A duplicate counts once. A group that an entitlement rule feeds is refused', required: true, type: 'array<string>', example: ['tz4a98xxat96iws9zmbrgj3a'])]
    #[BodyParameter('landing_space', description: 'Cuid of the space of the community where a new member lands after a join (not a link space). Null: the community home', required: true, type: 'string|null', example: 'q8kspacewelcome000000001')]
    #[BodyParameter('expected', description: 'The setting that you read before the change: `access_groups` (cuids, in any order) and `landing_space` (a cuid, or null), both required in it. The request answers 409 when the stored setting is another one', required: false, type: 'array{access_groups: list<string>, landing_space: string|null}', example: ['access_groups' => [], 'landing_space' => null])]
    #[OpenApiResponse(409, 'The stored setting is not the `expected` one: nothing was saved, and `data` holds the stored setting', type: 'array{message: string, data: '.OnboardingResource::class.'}')]
    final public function update(Request $request, Community $community): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;
        try {
            $community = app(UpdatesOnboarding::class)->update($user, $community, $request->only(['access_groups', 'landing_space', 'expected']));
        } catch (ConflictException $e) {
            // The setting of now, read again: the client shows it and lets the person decide
            return self::conflictIssue($e->getMessage(), metadata: $e->getMetadata(), data: self::setting($community->refresh()));
        }

        return self::success('Setting of new members saved', null, self::setting($community));
    }

    private static function setting(Community $community): OnboardingResource
    {
        $community->load([
            'newMemberAccessGroups' => static fn (HasMany $query) => $query->withExists('rules')->orderByRaw('lower(name)')->orderBy('id'),
            'landingSpace',
        ]);

        return $community->toResource(OnboardingResource::class);
    }
}
