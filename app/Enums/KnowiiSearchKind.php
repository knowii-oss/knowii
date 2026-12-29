<?php

namespace App\Enums;

use App\Models\Comment;
use App\Models\Page;
use App\Models\Post;

/**
 * What a row of the search is about (`search_entries.kind`, #123, ADR 0099). The number is stored
 */
enum KnowiiSearchKind: int
{
    case Post = 1;
    // A page of a page space, or a lesson of a course. Never a section: it has no page to open
    case Page = 2;
    case Comment = 3;

    public static function of(Post|Page|Comment $item): self
    {
        return match (true) {
            $item instanceof Post => self::Post,
            $item instanceof Page => self::Page,
            $item instanceof Comment => self::Comment,
        };
    }

    /**
     * The table of the items
     *
     * @return 'posts'|'pages'|'comments'
     */
    public function table(): string
    {
        return match ($this) {
            self::Post => 'posts',
            self::Page => 'pages',
            self::Comment => 'comments',
        };
    }

    /**
     * The column of `search_entries` that names the item
     *
     * @return 'post_id'|'page_id'|'comment_id'
     */
    public function column(): string
    {
        return match ($this) {
            self::Post => 'post_id',
            self::Page => 'page_id',
            self::Comment => 'comment_id',
        };
    }
}
