<?php

namespace App\Http\Controllers\Inertia;

use App\Contracts\Notifications\TracksSpaceVisits;
use App\Enums\KnowiiSpaceType;
use App\Http\Resources\FreePreviewResource;
use App\Models\Community;
use App\Models\Page;
use App\Support\AuthorLinks;
use App\Support\CommentThread;
use App\Support\CourseProgress;
use App\Support\LessonComments;
use App\Support\ProgramContext;
use App\Support\Quizzes;
use App\Support\SpaceAccess;
use App\Support\SpaceTree;
use App\Support\UnseenOnPage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Controller;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Inertia\Response;
use Laravel\Jetstream\Jetstream;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * A page of a page space (#1179), or a lesson of a course space (#1188), with links to the previous and the next one.
 * Sections are headings: they have no page, and the navigation skips them. A lesson also carries the outline of its
 * course (#1592): the list that the course page shows to the same reader. With a program that the reader started in the address
 * (`?program=`), the program is beside the page, in the place of the course (#1866). A member who does not read the space reads
 * a free lesson of it in a page of its own (#1881).
 */
class PageController extends Controller
{
    public function show(Request $request, string $communitySlug, string $spaceSlug, string $pageSlug): Response|SymfonyResponse
    {
        // The access to the space comes first: the type of a space that the reader cannot read never leaves
        [$community, $space, $free] = SpaceAccess::forPageOfSpace($request, $communitySlug, $spaceSlug, $pageSlug);
        if ($free !== null) {
            return $this->preview($request, $community, $free);
        }
        abort_unless(in_array($space->type, [KnowiiSpaceType::Pages, KnowiiSpaceType::Course], true), 404);

        // A member who opens the space has visited it: the dot of the navigation goes (#1476). Before the navigation is built
        if ($request->user() !== null) {
            app(TracksSpaceVisits::class)->visit($request->user(), $space);
        }

        // The same list as the course page (SpaceController): one query for any number of lessons
        $rows = $space->pages()->select(Page::LIST_COLUMNS)->withExists('quiz')->get();
        $pages = $rows->reject(fn (Page $page) => $page->isSection())->values();
        $index = $pages->search(fn (Page $page) => $page->slug === $pageSlug);
        $found = $index === false ? null : $pages->get($index);
        abort_if($found === null, 404);

        // The section of the page: the last section heading before it (#1188)
        $section = $rows->takeUntil(fn (Page $row) => $row->id === $found->id)->filter(fn (Page $row) => $row->isSection())->last();

        $page = $space->pages()->with('author')->findOrFail($found->id);
        // PageResource asks who manages the pages of the space: no query for it
        $rows->each(static fn (Page $row) => $row->setRelation('space', $space));
        $page->setRelation('space', $space);
        $neighbour = static fn (?Page $other) => $other === null ? null : ['title' => $other->title, 'slug' => $other->slug];

        $user = $request->user();
        $beside = ProgramContext::of($user, $community, $page, $request->query('program'));

        // Lessons of a course: whether the member marked it as done, and their progress in the course (#1304). The program has
        // its own progress, and it needs the one of the course when the step is the whole course (#1865)
        $progress = null;
        if (($beside->program === null || $beside->lessonId !== null) && $space->type === KnowiiSpaceType::Course && $user !== null && Gate::check('trackProgress', $space)) {
            $course = CourseProgress::for($user, $space);
            $progress = ['done' => in_array($page->cuid, $course['completed_lessons'], true), 'course' => $course];
        }

        $beside->followVisit($request);

        JsonResource::withoutWrapping();
        // The comments (#1440, ADR 0097): null when this reader has nothing to see, and their number only before the quiz
        $summary = LessonComments::summary($user, $page);
        $comments = $summary === null || $summary['state'] !== 'open' ? null : CommentThread::page($page, CommentThread::firstPage(), $user);
        // The authors of the comments, with one query (#1586)
        AuthorLinks::preload($request, $comments['items'] ?? []);

        // WARNING: aligned with the props of the page (Pages/SpacePages/Show.tsx)
        return Jetstream::inertia()->render($request, 'SpacePages/Show', [
            'community' => $community->toResource()->withLargeFields(),
            'space' => $space->toResource()->withLargeFields(),
            'spaceGroups' => SpaceTree::forNavigation($community, $request->user(), $request),
            // The Markdown source is for the reader who may edit the page (ADR 0044): every reader gets the HTML
            'page' => $page->toResource()->withLargeFields()->withSource(Gate::check('managePages', $space)),
            'previous' => $neighbour($pages->get($index - 1)),
            'next' => $neighbour($pages->get($index + 1)),
            'position' => ['current' => $index + 1, 'total' => $pages->count()],
            'section' => $section?->title,
            // Lessons of a course (#1592): the outline, titles only; null in a page space
            'pages' => $space->type === KnowiiSpaceType::Course ? $rows->toResourceCollection() : null,
            'progress' => $progress,
            // Lessons of a course (#1335): the quiz as this reader may see it, with their result; null without a quiz, and for
            // a visitor: the quiz is for signed-in people (#1387)
            'quiz' => $space->type === KnowiiSpaceType::Course && $user !== null ? Quizzes::for($user, $page) : null,
            ...$beside->toProps(),
            // The page loads the next comments (ADR 0073), and all of this again after the first answer to the quiz
            'comments' => $summary === null ? null : [
                ...$summary,
                'items' => $comments === null ? [] : $comments['items']->toResourceCollection(),
                'pagination' => $comments['metadata']['pagination'] ?? null,
            ],
            // The lines about this page: the client marks them as seen when the tab is visible (#1393). A partial reload has none
            'unseenNotifications' => static fn (): array => $comments === null ? [] : UnseenOnPage::of($user, $page, $comments['shown']),
            'permissions' => [
                'canManagePages' => Gate::check('managePages', $space),
                // The comments (#1440): a member who reads them, while they are on
                'canComment' => Gate::check('comment', $page),
                // Delete the comments of others, and their replies
                'canModerateComments' => Gate::check('moderate', $space),
                // The free preview (#1881) says who reads the page: it is not the right of the people who write it
                'canManageFreePreview' => Gate::check('manageFreePreview', $page),
            ],
        ]);
    }

    /**
     * A free lesson, for a member who does not read its space (#1881, ADR 0086, design 5.1): the lesson, its files and the
     * program that the reader started, and nothing else of the space. No visit of the space is written
     */
    private function preview(Request $request, Community $community, Page $page): SymfonyResponse
    {
        $beside = ProgramContext::of($request->user(), $community, $page, $request->query('program'), isPreview: true);
        $beside->followVisit($request);

        JsonResource::withoutWrapping();
        $lesson = $page->toResource(FreePreviewResource::class)->resolve($request);

        // WARNING: aligned with the props of the page (Pages/SpacePages/Preview.tsx)
        return Jetstream::inertia()->render($request, 'SpacePages/Preview', [
            'community' => $community->toResource()->withLargeFields(),
            'spaceGroups' => SpaceTree::forNavigation($community, $request->user(), $request),
            'page' => Arr::except($lesson, ['materials', 'has_quiz', 'done', 'space']),
            'materials' => $lesson['materials'],
            'hasQuiz' => $lesson['has_quiz'],
            'done' => $lesson['done'],
            'space' => $lesson['space'],
            ...$beside->toProps(),
        ])->toResponse($request);
    }
}
