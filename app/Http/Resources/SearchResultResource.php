<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\HasAuthor;
use App\Models\Comment;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Page;
use App\Models\Post;
use App\Support\AuthorLinks;
use App\Support\Search\SearchResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * A result of the search of a community (#123, ADR 0099). Never the text in full: the route of the item gives it, and asks its own rule
 *
 * @mixin SearchResult
 */
class SearchResultResource extends AbstractKnowiiJsonResource
{
    use HasAuthor;

    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var SearchResult $result */
        $result = $this->resource;
        $item = $result->item;

        return [
            'cuid' => $item->cuid,
            'type' => match (true) {
                $item instanceof Post => 'post',
                $item instanceof Page => $result->pageType,
                $item instanceof Comment => 'comment',
            },
            // A comment has no address and no title of its own: they are the ones of `item`
            'slug' => $item instanceof Comment ? null : $item->slug,
            'title' => $item instanceof Comment ? null : $item->title,
            'title_parts' => $result->title,
            // Plain text in parts, never HTML. `match`: these words answer the question
            'extract' => $result->extract,
            // null when the author deleted their account
            'author' => self::authorOf($request, $item->community_id, $item->author),
            'created_at' => $item->created_at,
            'space' => $result->space,
            // What a comment is about
            'item' => $item instanceof Comment ? self::subject($item->subject(), $result->pageType) : null,
        ];
    }

    /**
     * @return array{type: string, cuid: string, slug: string, title: string, is_deleted: bool}
     */
    private static function subject(Post|CommunityResource|Event|Page $subject, ?string $pageType): array
    {
        // A deleted post stays as a marker while it has comments of other people: it has no title
        $isDeleted = $subject instanceof Post && $subject->isDeleted();

        return [
            'type' => match (true) {
                $subject instanceof Post => 'post',
                $subject instanceof CommunityResource => 'resource',
                $subject instanceof Event => 'event',
                $subject instanceof Page => (string) $pageType,
            },
            'cuid' => $subject->cuid,
            'slug' => $subject->slug,
            'title' => match (true) {
                $isDeleted => '',
                $subject instanceof CommunityResource => $subject->name,
                default => $subject->title,
            },
            'is_deleted' => $isDeleted,
        ];
    }

    /**
     * The reader and every author of the list are read once
     *
     * @param  list<SearchResult>  $resource
     */
    protected static function newCollection($resource): AnonymousResourceCollection
    {
        AuthorLinks::preload(request(), array_map(static fn (SearchResult $result): Post|Page|Comment => $result->item, $resource));

        return new AnonymousResourceCollection($resource, static::class);
    }
}
