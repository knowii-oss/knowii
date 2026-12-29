<?php

namespace App\Http\Resources;

use App\Support\AuthorLinks;
use App\Support\LessonQuestion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * A thread of the list of the lesson comments, for the people who manage the pages of its space (#1440, ADR 0097)
 *
 * @mixin LessonQuestion
 */
class LessonQuestionResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: The fields MUST remain aligned with lessonQuestionSchema (lesson-question.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var LessonQuestion $question */
        $question = $this->resource;

        return [
            'comment' => $question->comment->toResource(),
            'page' => ['cuid' => $question->page->cuid, 'slug' => $question->page->slug, 'title' => $question->page->title],
            'space' => ['cuid' => $question->space->cuid, 'slug' => $question->space->slug, 'name' => $question->space->name, 'emoji' => $question->space->emoji ?? ''],
            'replies_count' => $question->repliesCount,
            // The last comment of the thread, when the person who started it wrote it: they wrote again
            'last_words' => $question->lastWords?->toResource(),
            'answered_by_team' => $question->isAnsweredByTheTeam,
            'settled' => $question->isSettled,
            'waiting' => $question->isWaiting,
            // The comments of the page are on
            'can_reply' => $question->canReply,
        ];
    }

    /**
     * The reader and every author of the list are read once
     *
     * @param  list<LessonQuestion>  $resource
     */
    protected static function newCollection($resource): AnonymousResourceCollection
    {
        $comments = [];
        foreach ($resource as $question) {
            // With its parent, which the resource of a reply names
            $question->lastWords?->setRelation('parent', $question->comment);
            array_push($comments, ...array_filter([$question->comment, $question->lastWords]));
        }
        AuthorLinks::preload(request(), $comments);

        return new AnonymousResourceCollection($resource, static::class);
    }
}
