<?php

namespace App\Http\Controllers\API;

use App\Contracts\Spaces\CreatesSpaces;
use App\Contracts\Spaces\DeletesSpaces;
use App\Contracts\Spaces\ReordersSpaces;
use App\Contracts\Spaces\UpdatesSpaces;
use App\Http\Controllers\Controller;
use App\Models\Community;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Support\PreviewAccess;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Spaces of a community (#1173). Changes are delegated to the actions (ADR 0006).
 */
class SpaceApiController extends Controller
{
    use ApiResponses;

    private const array EDITABLE_FIELDS = ['name', 'description', 'emoji', 'visibility', 'posting_policy', 'space_group_cuid', 'access_groups', 'url', 'comments_enabled'];

    /**
     * Get a space. `position`, `access_groups`, `default_notification_level`, `show_locked` and `free_previews_count`
     * (how many of its lessons or pages every member of the community reads) are only in the answer of a person who manages
     * the spaces of the community.
     */
    final public function show(Community $community, Space $space): JsonResponse
    {
        Gate::authorize('view', $space);

        return self::success('Space', null, $space->load('accessGroups')->toResource());
    }

    /**
     * Create a space at the end of a space group, the first one of the navigation when the request names none. The type cannot
     * change later.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('name', description: 'Name of the space (2 to 64 characters)', required: true, type: 'string', example: 'Announcements')]
    #[BodyParameter('description', description: 'Short description (up to 255 characters)', required: false, type: 'string')]
    #[BodyParameter('emoji', description: 'One emoji shown in the navigation', required: false, type: 'string', example: '📣')]
    #[BodyParameter('visibility', description: 'public (anyone can read), members, or groups (the members of its access groups, the owner and the admins)', required: true, type: 'string', example: 'members')]
    #[BodyParameter('access_groups', description: 'Cuids of access groups of the community. Required with the groups visibility, unless the access groups of its space group open it (ADR 0041)', required: false, type: 'array', example: ['k2j4h6g8f0d2s4a6p8o0i2u4'])]
    #[BodyParameter('posting_policy', description: 'members or moderators (who can post). Not needed for a link space', required: true, type: 'string', example: 'members')]
    #[BodyParameter('space_group_cuid', description: 'Space group of the community. Without it, the space goes to the first space group of the navigation; a community without one gets a space group "Spaces". Required with the groups visibility', required: false, type: 'string')]
    #[BodyParameter('type', description: 'discussion, chat, pages, course, resources, events, or link (a navigation link to a page outside Knowii). Cannot change later', required: true, type: 'string', example: 'discussion')]
    #[BodyParameter('comments_enabled', description: 'Course and pages spaces only: whether members comment on the lessons or the pages. Without it, on for a course and off for a pages space. Off: nobody adds a comment, and the ones that are there stay readable', required: false, type: 'bool', example: true)]
    #[BodyParameter('url', description: 'Link spaces only, and required for them: the absolute http or https URL that the navigation opens', required: false, type: 'string', format: 'uri', example: 'https://example.com/book-a-call')]
    #[OpenApiResponse(403, 'A person without the right to manage the spaces, or a token without the ability `communities:write`. Or the plan of the community gives no more spaces: `metadata.reason` is then `limit_reached`. The owner and the admins (a token needs `communities:read` too) also get `limit` (`spaces`), `used`, `most`, the smallest `plan` that has a place for one more, or null, and `plan_url` when there is one. The spaces that are there stay as they are', type: 'array{message: string, metadata: array{reason: "limit_reached", limit?: "spaces", used?: int, most?: int, plan?: string|null, plan_url?: string}|null}')]
    #[OpenApiResponse(422, 'The community has the most spaces that a community can have, whatever its plan is', type: 'array{message: string}')]
    final public function store(Request $request, Community $community): JsonResponse
    {
        $input = $request->only([...self::EDITABLE_FIELDS, 'type']);

        $space = app(CreatesSpaces::class)->create($request->user() ?? throw new AuthenticationException, $community, $input);

        return self::created($space->load('accessGroups')->toResource(), 'Space created');
    }

    /**
     * Update some fields of a space. Sending space_group_cuid moves the space to the end of that group.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('name', description: 'Name of the space (2 to 64 characters)', required: false, type: 'string', example: 'Announcements')]
    #[BodyParameter('description', description: 'Short description (up to 255 characters)', required: false, type: 'string')]
    #[BodyParameter('emoji', description: 'One emoji shown in the navigation', required: false, type: 'string', example: '📣')]
    #[BodyParameter('visibility', description: 'public (anyone can read), members, or groups (the members of its access groups, the owner and the admins)', required: false, type: 'string', example: 'members')]
    #[BodyParameter('access_groups', description: 'Cuids of access groups of the community: replaces the groups of a groups space. An empty list is valid when the access groups of its space group open it (ADR 0041)', required: false, type: 'array', example: ['k2j4h6g8f0d2s4a6p8o0i2u4'])]
    #[BodyParameter('posting_policy', description: 'members or moderators (who can post)', required: false, type: 'string', example: 'members')]
    #[BodyParameter('space_group_cuid', description: 'Space group of the community. On update: moves the space to the end of that group', required: false, type: 'string')]
    #[BodyParameter('comments_enabled', description: 'Course and pages spaces only: whether members comment on the lessons or the pages. Off: nobody adds a comment, and the ones that are there stay readable', required: false, type: 'bool', example: true)]
    #[BodyParameter('url', description: 'Link spaces only: the absolute http or https URL that the navigation opens', required: false, type: 'string', format: 'uri', example: 'https://example.com/book-a-call')]
    #[BodyParameter('default_notification_level', description: 'What the members who did not choose get for this space: all (Everything, discussion spaces only, never a chat space) or mine (Only what is for me). null: the built-in default (Everything in a discussion space where only moderators post, Only what is for me elsewhere). The choice of a member always wins', required: false, type: 'string', example: 'mine')]
    final public function update(Request $request, Community $community, Space $space): JsonResponse
    {
        $input = $request->only([...self::EDITABLE_FIELDS, 'default_notification_level']);

        $space = app(UpdatesSpaces::class)->update($request->user() ?? throw new AuthenticationException, $space, $input);

        return self::success('Space updated', null, $space->load('accessGroups')->toResource());
    }

    /**
     * Delete a space and its content.
     *
     * @throws AuthenticationException
     */
    final public function destroy(Request $request, Community $community, Space $space): Response
    {
        app(DeletesSpaces::class)->delete($request->user() ?? throw new AuthenticationException, $space);

        return self::deleted();
    }

    /**
     * Set the order of the spaces of a space group.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('space_cuids', description: 'Every space of the group, once, in the new order', required: true, type: 'array<string>')]
    final public function reorder(Request $request, Community $community, SpaceGroup $spaceGroup): JsonResponse
    {
        $input = $request->only(['space_cuids']);

        $spaces = app(ReordersSpaces::class)->reorder($request->user() ?? throw new AuthenticationException, $spaceGroup, $input);
        // One query for the free previews of all of them (#1881)
        PreviewAccess::loadCounts($spaces->each(static fn (Space $space) => $space->setRelation('community', $community)));

        return self::success('Spaces reordered', null, $spaces->toResourceCollection());
    }
}
