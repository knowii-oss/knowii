<?php

namespace App\Http\Controllers\Inertia;

use App\Constants;
use App\Http\Resources\LessonQuestionResource;
use App\Models\Community;
use App\Models\Space;
use App\Models\User;
use App\Support\LessonQuestions;
use App\Support\Pagination;
use App\Support\SpaceTree;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Response;
use Laravel\Jetstream\Jetstream;

/**
 * The page "Lesson comments" (#1440, ADR 0097): the comments of the lessons and of the pages that wait for an answer, for the
 * people who manage the pages of a space. The page only reads: the answers and "No answer needed" go through the API.
 */
class LessonCommentsController extends Controller
{
    /**
     * The query parameters that choose "No answer yet" or "All", and one course. WARNING: aligned with
     * LESSON_COMMENTS_VIEW_QUERY_PARAM and LESSON_COMMENTS_SPACE_QUERY_PARAM (constants.ts)
     */
    public const string VIEW_QUERY_PARAM = 'view';

    public const string SPACE_QUERY_PARAM = 'space';

    public function index(Request $request, string $communitySlug): Response
    {
        $community = Community::where('slug', $communitySlug)->firstOrFail();
        /** @var User $user */
        $user = $request->user();
        Gate::authorize('viewLessonQuestions', $community);

        $view = $request->query(self::VIEW_QUERY_PARAM) === LessonQuestions::ALL ? LessonQuestions::ALL : LessonQuestions::WAITING;
        $spaces = LessonQuestions::spaces($user, $community);
        // An address of before, whose course is not here any more, shows them all
        $chosen = $spaces->firstWhere('cuid', $request->query(self::SPACE_QUERY_PARAM));
        // Read once, by the props that ask for it
        $page = null;
        $firstPage = static function () use (&$page, $community, $spaces, $chosen, $view): array {
            return $page ??= LessonQuestions::page($community, $chosen === null ? $spaces : $spaces->where('id', $chosen->id), $view, new Pagination(Constants::LESSON_COMMENTS_PAGE_SIZE, 0));
        };

        JsonResource::withoutWrapping();

        // WARNING: aligned with the props of Pages/LessonComments/Index.tsx
        return Jetstream::inertia()->render($request, 'LessonComments/Index', [
            'community' => $community->toResource()->withLargeFields(),
            'spaceGroups' => static fn () => SpaceTree::forNavigation($community, $user, $request),
            'view' => $view,
            // The chosen course, and the ones to choose from
            'space' => $chosen?->cuid,
            'spaces' => static fn (): array => LessonQuestions::withComments($spaces)->map(static fn (Space $space): array => ['cuid' => $space->cuid, 'name' => $space->name, 'emoji' => $space->emoji ?? '', 'type' => $space->type->value])->values()->all(),
            'questions' => static fn () => LessonQuestionResource::collection($firstPage()['items']),
            // The offset of "Load more", null at the end of the list
            'nextOffset' => static fn () => $firstPage()['metadata']['pagination']['nextOffset'],
        ]);
    }
}
