<?php

namespace App\Support\Search;

use App\Http\Resources\SearchResultResource;
use App\Models\Comment;
use App\Models\Page;
use App\Models\Post;
use App\Support\PreviewAccess;

/**
 * One result of a search (#123, ADR 0099): a text that the reader can open, with the parts of it that match
 *
 * @phpstan-import-type Parts from SearchExtract
 * @phpstan-import-type PreviewSpace from PreviewAccess
 *
 * @phpstan-type OpenSpace array{cuid: string, name: string, slug: string, emoji: string, type: \App\Enums\KnowiiSpaceType, locked: false}
 */
final readonly class SearchResult
{
    /**
     * @param  Parts|null  $title  Null: a comment has none
     * @param  Parts  $extract
     * @param  OpenSpace|PreviewSpace  $space  For a free preview of a closed space, only what its page says of it
     * @param  'lesson'|'page'|null  $pageType  The word of a page, or of the page of a comment
     */
    public function __construct(public Post|Page|Comment $item, public ?array $title, public array $extract, public array $space, public ?string $pageType) {}

    public function toResource(): SearchResultResource
    {
        return new SearchResultResource($this);
    }
}
