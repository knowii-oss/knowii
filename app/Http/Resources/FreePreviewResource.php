<?php

namespace App\Http\Resources;

use App\ApiRoutes;
use App\Models\CourseMaterial;
use App\Models\LessonProgress;
use App\Models\Page;
use App\Models\User;
use App\Support\MentionLinks;
use App\Support\PreviewAccess;
use Illuminate\Http\Request;

/**
 * A free preview, as each member of the community reads it (#1881, ADR 0086, design 5.1). The list starts empty and each field
 * is here on purpose: never the Markdown, a position, a number of lessons, another lesson, the quiz or a permission.
 *
 * @mixin Page
 */
class FreePreviewResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: The fields MUST remain aligned with freePreviewSchema (free-preview.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var Page $page */
        $page = $this->resource;
        /** @var User $reader */
        $reader = $request->user();
        $type = PreviewAccess::typeOf($page->space);

        return [
            'cuid' => $page->cuid,
            'slug' => $page->slug,
            'title' => $page->title,
            'type' => $type,
            'body_html' => MentionLinks::forReader($page->body_html, $request, $page->community_id),
            'video' => $page->video(),
            'author' => $page->author?->toResource(AuthorResource::class),
            'created_at' => $page->created_at,
            'updated_at' => $page->updated_at,
            // Of this lesson: not the ones of its section or of the course
            'materials' => $page->materials()->get()->map(static fn (CourseMaterial $material): array => self::material($page, $material))->all(),
            'has_quiz' => $page->hasQuiz(),
            'done' => $type === 'lesson' && LessonProgress::query()->where('user_id', $reader->id)->where('page_id', $page->id)->exists(),
            'space' => PreviewAccess::spaceFor($reader, $page->space),
        ];
    }

    /**
     * @return array<string, int|string|null>
     */
    private static function material(Page $page, CourseMaterial $material): array
    {
        return [
            'cuid' => $material->cuid,
            'kind' => $material->kind->value,
            'title' => $material->title,
            // A link
            'url' => $material->url,
            // A file. Its address asks who reads the lesson at each download
            'file_name' => $material->file_name,
            'mime_type' => $material->mime_type,
            'size_bytes' => $material->size_bytes,
            'download_path' => $material->isFile() ? '/'.ApiRoutes::path(ApiRoutes::COMMUNITY_FREE_PREVIEW_MATERIAL_DOWNLOAD, [
                ApiRoutes::PARAM_COMMUNITY => $page->space->community->cuid,
                ApiRoutes::PARAM_PREVIEW_PAGE => $page->cuid,
                ApiRoutes::PARAM_MATERIAL => $material->cuid,
            ]) : null,
        ];
    }
}
