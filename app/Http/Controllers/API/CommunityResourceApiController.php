<?php

namespace App\Http\Controllers\API;

use App\Actions\Resources\CreateCommunityResource;
use App\Contracts\Resources\CreatesCommunityResources;
use App\Contracts\Resources\DeletesCommunityResources;
use App\Contracts\Resources\UpdatesCommunityResources;
use App\Enums\KnowiiCaptureStatus;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Jobs\CaptureCommunityResource;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Space;
use App\Support\Pagination;
use App\Support\SafeUrl;
use App\Support\TextKey;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Resources of the resources spaces (ADR 0015). Changes are delegated to the actions (ADR 0006).
 */
class CommunityResourceApiController extends Controller
{
    use ApiResponses;

    /**
     * List the resources of a resources space, newest first. Offset pagination (ADR 0011). Lists never carry the
     * captured content: get one resource for it.
     *
     * `can_open` of the `curator` says whether the member page of this person opens. A member of the community gets it; a
     * token needs the ability `communities:read` for it, as for the member list. Without it, the field is absent.
     */
    #[QueryParameter('limit', description: 'Number of resources (default 10, maximum 100)', type: 'int', example: 10)]
    #[QueryParameter('offset', description: 'Number of resources to skip (default 0)', type: 'int', example: 0)]
    final public function index(Request $request, Community $community, Space $space): JsonResponse
    {
        Gate::authorize('view', $space);

        $page = Pagination::fromRequest($request)->apply($space->resources()->with(['resource', 'curator'])->newestFirst());

        return self::success('Resources', $page['metadata'], $page['items']->toResourceCollection());
    }

    /**
     * Get a resource of a resources space, with its large field: the captured Markdown (ADR 0018).
     *
     * `can_open` of the `curator` says whether the member page of this person opens. A member of the community gets it; a
     * token needs the ability `communities:read` for it, as for the member list. Without it, the field is absent.
     */
    final public function show(Request $request, Community $community, Space $space, CommunityResource $resource): JsonResponse
    {
        Gate::authorize('view', $space);

        // The captured content is for the members of the community only (ADR 0018), also in a public space
        $relations = $request->user()?->belongsToCommunity($community) ? ['resource', 'curator', 'capture', 'space'] : ['resource', 'curator', 'space'];

        return self::success('Resource', null, $resource->load($relations)->toResource()->withLargeFields());
    }

    /**
     * Add a link to a resources space. The posting policy of the space decides who can add one. The answer comes at once
     * with the capture status "pending": a queued job captures the page and the space channel announces each change
     * (ADR 0018). In a public space (`visibility` public), anyone on the internet can read the resource without an
     * account, with the name, the username and the picture of the member who added it. The captured article stays for
     * the members of the community.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('name', description: 'Name of the resource in the community (3 to 64 characters). Empty: the title of the page. In a public space, anyone on the internet can read it, with the name and picture of the member who added it', required: false, type: 'string', example: 'How to take smart notes')]
    #[BodyParameter('url', description: 'Absolute http or https URL of the page', required: true, type: 'string', format: 'uri', example: 'https://example.com/some-article')]
    #[BodyParameter('level', description: 'beginner, intermediate, advanced, expert or unknown', required: true, type: 'string', example: 'beginner')]
    #[BodyParameter('description', description: 'Why the resource is useful (up to 255 characters)', required: false, type: 'string')]
    #[BodyParameter('type', description: 'article, video, audio, book, paper, tool or other. Empty: detected by the capture; a type given here stays', required: false, type: 'string', example: 'article')]
    #[BodyParameter('capture', description: 'false: keep only the link. Knowii never opens the page (capture status skipped); a capture can start later. Default true', required: false, type: 'boolean', example: false)]
    final public function store(Request $request, TextKey $key, Community $community, Space $space): JsonResponse
    {
        $resource = app(CreatesCommunityResources::class)->create(
            $request->user() ?? throw new AuthenticationException,
            $space,
            $request->only(['name', 'description', 'level', 'url', 'type', 'capture']),
            $key
        );

        return self::created(
            $resource->load(['resource', 'curator', 'capture', 'space'])->toResource()->withLargeFields(),
            'Resource created'
        );
    }

    /**
     * Delete a resource with its comments, reactions and captured content (#324): the curator, or a moderator of
     * the space; for a resource without a curator, also a member who manages the spaces. A person who did not add the resource must rank above the member who added it
     * (403), and names the rule that it breaks: that member reads the rule and the note in "Decisions about your content",
     * without the name of the person who deleted it. The curator gives no rule for their own resource (400).
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('ground', description: 'The rule that the resource breaks, required for the resource of another member: policy_illegal, policy_harassment, policy_minors, policy_personal_data, policy_impersonation, policy_spam, policy_malware, policy_rights or community_rules', required: false, type: 'string', example: 'policy_spam')]
    #[BodyParameter('note', description: 'A note to the member who added it, who reads it (up to 1,000 characters). Required with policy_illegal and community_rules', required: false, type: 'string')]
    final public function destroy(Request $request, Community $community, Space $space, CommunityResource $resource): Response
    {
        app(DeletesCommunityResources::class)->delete($request->user() ?? throw new AuthenticationException, $resource, $request->only(['ground', 'note']));

        return self::deleted();
    }

    /**
     * Start the capture of a resource again (ADR 0018): the curator, or a member who manages the spaces. Refused while
     * a capture runs. The answer comes at once with the status "pending".
     */
    final public function capture(Community $community, Space $space, CommunityResource $resource): JsonResponse
    {
        Gate::authorize('capture', $resource);

        if (in_array($resource->capture_status, [KnowiiCaptureStatus::Pending, KnowiiCaptureStatus::Capturing], true)) {
            throw new BusinessException('Knowii is already saving a copy of this page');
        }

        // A link added without capture (#1294): its address was never checked, and its name may still come from the URL
        $skipped = $resource->capture_status === KnowiiCaptureStatus::Skipped;
        $url = (string) $resource->resource->url;
        if ($skipped) {
            SafeUrl::assertPublic($url);
        }
        $nameFromPage = $skipped && $resource->name === CreateCommunityResource::nameFromUrl($url);

        $resource->update(['capture_status' => KnowiiCaptureStatus::Pending, 'capture_failure_reason' => null]);
        CaptureCommunityResource::dispatch($resource, $nameFromPage);

        return self::success('Capture started', null, $resource->load(['resource', 'curator', 'capture', 'space'])->toResource());
    }

    /**
     * Change the type or the level of a resource (#1246): the curator, or a member who manages the spaces. A type
     * chosen here stays when the page is captured again.
     */
    #[BodyParameter('type', description: 'article, video, audio, book, paper, tool or other', required: false, type: 'string', example: 'video')]
    #[BodyParameter('level', description: 'beginner, intermediate, advanced, expert or unknown', required: false, type: 'string', example: 'advanced')]
    final public function update(Request $request, Community $community, Space $space, CommunityResource $resource): JsonResponse
    {
        $updated = app(UpdatesCommunityResources::class)->update(
            $request->user() ?? throw new AuthenticationException,
            $resource,
            $request->only(['type', 'level'])
        );

        return self::success('Resource updated', null, $updated->load(['resource', 'curator', 'capture', 'space'])->toResource());
    }
}
