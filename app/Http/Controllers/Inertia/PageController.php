<?php

namespace App\Http\Controllers\Inertia;

use App\Contracts\Notifications\TracksSpaceVisits;
use App\Contracts\Programs\FollowsPrograms;
use App\Enums\KnowiiSpaceType;
use App\Http\Resources\ProgramResource;
use App\Models\Page;
use App\Support\CourseProgress;
use App\Support\ProgramContext;
use App\Support\Quizzes;
use App\Support\SpaceAccess;
use App\Support\SpaceTree;
use App\Support\Visit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Response;
use Laravel\Jetstream\Jetstream;

use function Illuminate\Support\defer;

/**
 * A page of a page space (#1179), or a lesson of a course space (#1188), with links to the previous and the next one.
 * Sections are headings: they have no page, and the navigation skips them. A lesson also carries the outline of its
 * course (#1592): the list that the course page shows to the same reader. With a program that the reader started in the address
 * (`?program=`), the program is beside the page, in the place of the course (#1866).
 */
class PageController extends Controller
{
    public function show(Request $request, string $communitySlug, string $spaceSlug, string $pageSlug): Response
    {
        // The access to the space comes first: the type of a space that the reader cannot read never leaves
        [$community, $space] = SpaceAccess::forPage($request, $communitySlug, $spaceSlug);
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
        $neighbour = static fn (?Page $other) => $other === null ? null : ['title' => $other->title, 'slug' => $other->slug];

        $user = $request->user();
        $beside = ProgramContext::of($user, $community, $page, $request->query('program'));

        // Lessons of a course: whether the member marked it as done, and their progress in the course (#1304). The program has
        // its own progress
        $progress = null;
        if ($beside->program === null && $space->type === KnowiiSpaceType::Course && $user !== null && Gate::check('trackProgress', $space)) {
            $course = CourseProgress::for($user, $space);
            $progress = ['done' => in_array($page->cuid, $course['completed_lessons'], true), 'course' => $course];
        }

        if ($user !== null && $beside->program !== null && $beside->stepId !== null && Visit::isFull($request)) {
            [$program, $stepId] = [$beside->program, $beside->stepId];
            // After the answer, and only for a page that opened: the person does not wait for it, and its failure is not theirs
            defer(static fn () => app(FollowsPrograms::class)->visited($user, $program, $stepId));
        }

        JsonResource::withoutWrapping();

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
            // The program that the reader follows from step to step, with its path (#1866). A closure: a live event asks for it alone
            'program' => static fn (): ?ProgramResource => $beside->toResource(),
            // Without it: the started program that holds this page
            'inProgram' => $beside->line,
            'permissions' => [
                'canManagePages' => Gate::check('managePages', $space),
            ],
        ]);
    }
}
