<?php

namespace App\Http\Controllers\API;

use App\Contracts\Pages\TracksLessonProgress;
use App\Http\Controllers\Controller;
use App\Http\Resources\FreePreviewResource;
use App\Models\Community;
use App\Models\CourseMaterial;
use App\Models\Page;
use App\Models\User;
use App\Support\CourseMaterials;
use App\Support\Pagination;
use App\Support\PreviewAccess;
use App\Support\ProgramAccess;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Symfony\Component\HttpFoundation\Response;

/**
 * The free previews of a community (#1881, ADR 0086): the lessons and the pages that every member of the community reads, also
 * without access to their space. The space stays closed: nothing here tells of its other lessons. A page that is not a free
 * preview and one that does not exist give the same 404. A person who is not a member gets the 404 of the community.
 */
class FreePreviewApiController extends Controller
{
    use ApiResponses;

    /**
     * List the free previews of a community, in the order of its navigation.
     *
     * Each item has `cuid`, `slug`, `title`, `type` (`lesson` or `page`) and `space`: `name`, `slug`, `type` and `locked`, with
     * `cuid`, `emoji` and `space_group_cuid` too when the managers show the space with a lock to this member.
     *
     * @throws AuthenticationException
     */
    #[QueryParameter('space', description: 'The cuid of a space: only its free previews. A space without one, a closed space and an unknown space give an empty list', type: 'string', example: 'spcuid1')]
    #[QueryParameter('limit', description: 'Items per answer (1 to 100, default 20)', type: 'int', example: 20)]
    #[QueryParameter('offset', description: 'Items to skip', type: 'int', example: 0)]
    final public function index(Request $request, Community $community): JsonResponse
    {
        $user = self::user($request);
        ProgramAccess::ensureMember($user, $community);

        $space = $request->query('space');
        $query = PreviewAccess::readableBy($user, $community)->with(['space.accessGroups', 'space.spaceGroup.accessGroups']);
        if (is_string($space) && $space !== '') {
            $query->where('spaces.cuid', $space);
        }
        $page = Pagination::fromRequest($request)->apply($query);

        // A resource: an empty list stays a list
        return self::uncached(self::success('Free previews', $page['metadata'], new JsonResource(PreviewAccess::toList($user, $community, $page['items']))));
    }

    /**
     * Get a free preview.
     *
     * The fields: `cuid`, `slug`, `title`, `type`, `body_html`, `video`, `author`, `created_at`, `updated_at`, `materials` (the
     * files and the links of this lesson, each file with its `download_path`), `has_quiz` (the quiz is not a part of the
     * preview), `done` (your own mark on a lesson) and `space` (as in the list).
     */
    final public function show(Community $community, Page $previewPage): JsonResponse
    {
        return self::uncached(self::success('Free preview', null, $previewPage->toResource(FreePreviewResource::class)));
    }

    /**
     * Download a file of a free preview.
     *
     * A file of this lesson only: each other file gives 404. The answer is the file as an attachment, or a redirect to a
     * temporary address of the storage service (5 minutes). A link has no file: 404.
     */
    final public function download(Community $community, Page $previewPage, CourseMaterial $material): Response
    {
        return CourseMaterials::download($material);
    }

    /**
     * Mark a free lesson as done.
     *
     * Your own mark, the same one as in the course: it counts when you get access to the course. A repeat changes nothing.
     * 422 for a page that is not a lesson. Take it back with `DELETE /own-marks/{page}`.
     *
     * @throws AuthenticationException
     */
    final public function markDone(Request $request, Community $community, Page $previewPage): JsonResponse
    {
        app(TracksLessonProgress::class)->complete(self::user($request), $previewPage);

        return self::success('Lesson marked as done', null, ['done' => true]);
    }

    /**
     * A lesson that is closed again is closed at the next request: no copy stays
     */
    private static function uncached(JsonResponse $answer): JsonResponse
    {
        $answer->headers->set('Cache-Control', 'private, no-store');

        return $answer;
    }

    /**
     * @throws AuthenticationException
     */
    private static function user(Request $request): User
    {
        return $request->user() ?? throw new AuthenticationException;
    }
}
