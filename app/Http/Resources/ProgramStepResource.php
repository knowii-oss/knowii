<?php

namespace App\Http\Resources;

use App\Enums\KnowiiProgramStepType;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Page;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Support\ProgramStepView;
use Illuminate\Http\Request;

/**
 * A step of a program, for one reader (#1861, ADR 0085, point 2). What the reader gets of the target comes from
 * ProgramPaths. A closed step gives nothing of its target; a step that did not go through ProgramPaths is closed.
 *
 * @mixin ProgramStep
 */
class ProgramStepResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: aligned with programStepSchema (program.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var ProgramStep $step */
        $step = $this->resource;
        $view = $step->view ?? ProgramStepView::closed(ProgramStepView::typeOf($step->kind));
        $targetTitle = $view->target instanceof Page || $view->target instanceof Event ? $view->target->title : $view->target?->name;
        $event = $view->event();
        $resource = $view->target instanceof CommunityResource ? $view->target : null;
        $course = $view->course() === null ? null : $step->course;
        // A closed course says one thing, which is the person's own: how many lessons they did there
        $lessonsDone = $view->isOpen ? 0 : $step->course->done ?? 0;

        return [
            'cuid' => $step->cuid,
            'type' => $view->type->value,
            // The words of the program, else the title of an open target. Null for a closed step without words
            'title' => $step->title ?? $targetTitle,
            'minutes' => $step->minutes,
            'required' => $step->required,
            'only_if' => $step->only_if,
            'can_open' => $view->isOpen,
            // No key for a closed step
            'target' => $this->when($view->isOpen, static fn (): array => self::target($step, $view)),
            // What a person must know before they open the step: when the event is, how many lessons of the course are left. No
            // key for a closed step, which gives nothing of its target
            'event' => $this->whenNotNull($event === null ? null : self::event($event)),
            'course' => $this->whenNotNull($course === null ? null : ['lessons' => $course->lessons, 'done' => $course->done, 'new_lessons' => $course->newLessons]),
            'resource_type' => $this->whenNotNull($resource?->type->value),
            'lessons_done' => $this->when($lessonsDone > 0, $lessonsDone),
            // False: nobody can do it now, so it has no number and the totals leave it out. No key else
            'counts' => $this->when($step->isOnHold() || $view->isDraft(), false),
            // Only for a space that its managers show locked, to a person who sees it so (ADR 0082)
            'locked_space' => $this->whenNotNull($view->lockedSpace?->toResource(LockedSpaceResource::class)),
            // Of the reader of the answer only: what they did, and what came after their start
            'done' => $this->when($step->isDone !== null, fn () => $step->isDone),
            'is_new' => $this->when($step->isDone !== null, fn () => $step->isNew),
            // For the people who write the programs only: the title as they wrote it, the one of an open target (null for a
            // step that this person cannot open), and whether the target was deleted
            'own_title' => $this->when($step->readerManages, fn () => $step->title),
            'target_title' => $this->when($step->readerManages, fn () => $targetTitle),
            'gone' => $this->when($step->readerManages, fn () => $view->isGone),
        ];
    }

    /**
     * What the address of the step needs
     *
     * @return array<string, mixed>
     */
    private static function target(ProgramStep $step, ProgramStepView $view): array
    {
        $target = $view->target;
        if ($target === null) {
            return ['type' => 'link', 'url' => (string) $step->url];
        }
        if ($target instanceof Space) {
            return $view->type === KnowiiProgramStepType::Course && $step->course !== null
                ? $step->course->toTarget($target)
                : ['type' => 'space', 'cuid' => $target->cuid, 'slug' => $target->slug, 'space_type' => $target->type->value];
        }

        return [
            // The page of a lesson is a page too
            'type' => $target instanceof Page ? 'page' : $view->type->value,
            'cuid' => $target->cuid,
            'slug' => $target->slug,
            'space' => ['cuid' => $target->space->cuid, 'slug' => $target->space->slug],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function event(Event $event): array
    {
        return ['starts_at' => $event->starts_at, 'ends_at' => $event->ends_at, 'state' => $event->state->value, 'has_replay' => $event->replay_url !== null];
    }
}
