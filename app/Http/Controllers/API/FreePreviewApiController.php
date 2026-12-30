<?php

namespace App\Http\Controllers\API;

use App\Contracts\Pages\SetsFreePreviews;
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
use App\Support\ProgramPageAccess;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The free previews of a community (#1881, ADR 0086): the lessons and the pages that every member of the community reads, also
 * without access to their space. The space stays closed: nothing here tells of its other lessons. A page that is not a free
 * preview and one that does not exist give the same 404. A person who is not a member gets the 404 of the community.
 */
class FreePreviewApiController extends Controller
{
    use ApiResponses;

    private const string MESSAGE_WITH_ERRORS = 'array{message: string, errors: array<string, list<string>>}';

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
            // Bytes that are not text are the cuid of no space
            $query->where('spaces.cuid', mb_check_encoding($space, 'UTF-8') ? $space : '');
        }
        $page = Pagination::fromRequest($request)->apply($query);

        return self::uncached(self::successList('Free previews', PreviewAccess::toList($user, $community, $page['items']), $page['metadata']));
    }

    /**
     * Make several lessons and pages free previews, and close others.
     *
     * For the people who manage the spaces, for pages that they read themselves, also of several spaces. All changes are stored,
     * or none. A page that has the mark already stays as it is. The limit of 20 free previews counts what the whole request
     * leaves in a space, so one page can take the place of another one.
     *
     * The answer has each page in the order of the request: its `cuid` and its `page_access`, as on a step of
     * `GET /programs/{program}`.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('pages', description: 'The pages to change, 1 to 100, each one time: the `cuid`, and whether it is a free preview', required: true, type: 'list<array{cuid: string, free_preview: bool}>', example: [['cuid' => 'tz4a98xxat96iws9zmbrgj3a', 'free_preview' => true]])]
    #[OpenApiResponse(400, 'A field has another shape: `errors` holds the messages by field', type: self::MESSAGE_WITH_ERRORS)]
    #[OpenApiResponse(403, 'A member who does not manage the spaces, or a token without the ability `communities:write`', type: 'array{message: string}')]
    #[OpenApiResponse(422, 'Nothing was stored. `errors` holds the place of the page (`pages.1`): one that you cannot open and one that does not exist get the same message, and a page that every member reads already and a section are refused too. At `pages`: a space would have more than 20', type: self::MESSAGE_WITH_ERRORS)]
    final public function update(Request $request, Community $community): JsonResponse
    {
        $user = self::user($request);
        ProgramAccess::ensureMember($user, $community);
        $pages = app(SetsFreePreviews::class)->setMany($user, $community, $request->all());

        return self::successList('The free previews are saved', $pages->map(static fn (Page $page): array => ['cuid' => $page->cuid, 'page_access' => ProgramPageAccess::of($page)])->all());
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
     * A file of this lesson only: each other file gives 404. The answer is the file as an attachment. A link has no
     * file: 404.
     */
    #[OpenApiResponse(503, 'The place of this file does not answer. The file can be there, and `Retry-After` says when to ask again. `metadata.reason` is `storage_unavailable`', type: 'array{message: string, metadata: array{reason: string}}')]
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
