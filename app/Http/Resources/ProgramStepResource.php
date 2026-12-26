<?php

namespace App\Http\Resources;

use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiProgramStepType;
use App\Models\Page;
use App\Models\ProgramStep;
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
        $view = $step->view ?? ProgramStepView::closed($step->kind === KnowiiProgramStepKind::Link ? KnowiiProgramStepType::Link : KnowiiProgramStepType::Page);

        return [
            'cuid' => $step->cuid,
            'type' => $view->type->value,
            // The words of the program, else the title of an open target. Null for a closed step without words
            'title' => $step->title ?? $view->page?->title,
            'minutes' => $step->minutes,
            'required' => $step->required,
            'only_if' => $step->only_if,
            'can_open' => $view->isOpen,
            // No key for a closed step
            'target' => $this->when($view->isOpen, static fn (): array => $view->page === null ? ['type' => 'link', 'url' => (string) $step->url] : self::pageTarget($view->page)),
            // Only for a space that its managers show locked, to a person who sees it so (ADR 0082)
            'locked_space' => $this->whenNotNull($view->lockedSpace?->toResource(LockedSpaceResource::class)),
            // Of the reader of the answer only: what they did, and what came after their start
            'done' => $this->when($step->isDone !== null, fn () => $step->isDone),
            'is_new' => $this->when($step->isDone !== null, fn () => $step->isNew),
            // For the people who write the programs only: the title as they wrote it, the one of an open page (null for a
            // step that this person cannot open), and whether the target was deleted
            'own_title' => $this->when($step->readerManages, fn () => $step->title),
            'target_title' => $this->when($step->readerManages, fn () => $view->page?->title),
            'gone' => $this->when($step->readerManages, fn () => $view->isGone),
        ];
    }

    /**
     * What the address of the page needs
     *
     * @return array{type: string, cuid: string, slug: string, space: array{cuid: string, slug: string}}
     */
    private static function pageTarget(Page $page): array
    {
        return [
            'type' => 'page',
            'cuid' => $page->cuid,
            'slug' => $page->slug,
            'space' => ['cuid' => $page->space->cuid, 'slug' => $page->space->slug],
        ];
    }
}
