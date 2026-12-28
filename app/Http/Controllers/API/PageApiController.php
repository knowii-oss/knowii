<?php

namespace App\Http\Controllers\API;

use App\Constants;
use App\Contracts\Pages\CreatesPages;
use App\Contracts\Pages\DeletesPages;
use App\Contracts\Pages\ReordersPages;
use App\Contracts\Pages\UpdatesPages;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Community;
use App\Models\Page;
use App\Models\Space;
use App\Support\Pagination;
use App\Traits\ApiResponses;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The pages of a page space (#1179). Members who can read the space read its pages; the owner, the admins and the
 * moderators manage them.
 */
class PageApiController extends Controller
{
    use ApiResponses;

    /**
     * List the pages of a page space, in their order. Lists carry the titles only: get one page for its text. Paged with
     * `limit` and `offset`; without a limit, every page of the space (a space holds at most 500 pages).
     * The mark of a free preview (every member of the community reads the page) is only in the answer of a person who manages
     * the pages.
     */
    #[QueryParameter('limit', description: 'Pages per answer (1 to 500, default 500)', type: 'int', example: 500)]
    #[QueryParameter('offset', description: 'Pages to skip (0 to 500, default 0)', type: 'int', example: 0)]
    final public function index(Request $request, Community $community, Space $space): JsonResponse
    {
        Gate::authorize('view', $space);
        self::assertPageSpace($space);

        $pagination = Pagination::fromRequest($request, Constants::MAX_PAGES_PER_SPACE, Constants::MAX_PAGES_PER_SPACE, Constants::MAX_PAGES_PER_SPACE);
        $page = $pagination->apply($space->pages()->select(Page::LIST_COLUMNS)->withExists('quiz'));

        return self::success('Pages', $page['metadata'], $page['items']->toResourceCollection());
    }

    /**
     * Get a page with its HTML. A member of the community also gets its Markdown (`body`), which the editor needs; for a
     * visitor and a person who is not a member it is null (ADR 0044).
     *
     * `comments` says how you find its comments: `state` is `open`, or `after_quiz` when you must answer the quiz of the lesson
     * first; `off_by` is null when you can add one, `space` when the comments of the whole space are off, and `lesson` when only
     * the ones of this page are; `count` is their number. It is null when there is nothing for you.
     */
    final public function show(Community $community, Space $space, Page $page): JsonResponse
    {
        Gate::authorize('view', $space);

        return self::success('Page', null, $page->setRelation('space', $space)->load('author')->toResource()->withLargeFields()->withComments());
    }

    /**
     * Add a page at the end of a page space. In a public space (`visibility` public), anyone on the internet can read
     * the page without an account, with the name, the username and the picture of its author.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('title', description: 'Title of the page (3 to 200 characters). In a public space, anyone on the internet can read it, with the name and picture of the author', required: true, type: 'string', example: 'Start here')]
    #[BodyParameter('body', description: 'Text of the page in Markdown (up to 50 000 characters). Not for a section. In a public space, anyone on the internet can read it, with the name and picture of the author', required: true, type: 'string', example: 'Welcome! Read these pages in order.')]
    #[BodyParameter('kind', description: 'page (default; a lesson in a course space) or section (a heading for the pages after it, a title only)', required: false, type: 'string', example: 'page')]
    #[BodyParameter('video_url', description: 'Lessons of a course space only: the address of a YouTube or Vimeo video', required: false, type: 'string', format: 'uri', example: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ')]
    final public function store(Request $request, Community $community, Space $space): JsonResponse
    {
        self::assertPageSpace($space);
        $page = app(CreatesPages::class)->create($request->user() ?? throw new AuthenticationException, $space, $request->only(['title', 'body', 'kind', 'video_url']));

        return self::created($page->load('author')->toResource()->withLargeFields(), 'Page created');
    }

    /**
     * Change the title or the text of a page. The slug stays.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('title', description: 'Title of the page (3 to 200 characters)', required: false, type: 'string')]
    #[BodyParameter('body', description: 'Text of the page in Markdown', required: false, type: 'string')]
    #[BodyParameter('video_url', description: 'Lessons of a course space only: a YouTube or Vimeo address; empty removes the video', required: false, type: 'string', format: 'uri')]
    final public function update(Request $request, Community $community, Space $space, Page $page): JsonResponse
    {
        $page = app(UpdatesPages::class)->update($request->user() ?? throw new AuthenticationException, $page, $request->only(['title', 'body', 'video_url']));

        return self::success('Page updated', null, $page->load('author')->toResource()->withLargeFields());
    }

    /**
     * Delete a page.
     *
     * @throws AuthenticationException
     */
    final public function destroy(Request $request, Community $community, Space $space, Page $page): JsonResponse
    {
        app(DeletesPages::class)->delete($request->user() ?? throw new AuthenticationException, $page);

        return self::success('Page deleted');
    }

    /**
     * Put the pages of a page space in a new order: the cuids of every page of the space, once.
     *
     * @throws AuthenticationException
     */
    #[BodyParameter('pages', description: 'The cuids of every page of the space, in the new order', required: true, type: 'array', example: ['pgcuid1', 'pgcuid2'])]
    final public function reorder(Request $request, Community $community, Space $space): JsonResponse
    {
        self::assertPageSpace($space);
        app(ReordersPages::class)->reorder($request->user() ?? throw new AuthenticationException, $space, $request->only(['pages']));

        return self::success('Pages reordered', null, $space->pages()->withExists('quiz')->get()->toResourceCollection());
    }

    private static function assertPageSpace(Space $space): void
    {
        if (! $space->type->holdsPages()) {
            throw new BusinessException('Pages only exist in page spaces and course spaces');
        }
    }
}
