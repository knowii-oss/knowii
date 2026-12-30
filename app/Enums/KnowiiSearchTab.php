<?php

namespace App\Enums;

/**
 * What the search page of a community shows alone (#123, ADR 0099), in the order of the page. The value is in the address (`kind=`)
 *
 * WARNING: aligned with SEARCH_KINDS (search.schema.ts)
 */
enum KnowiiSearchTab: string
{
    case Posts = 'posts';
    case Comments = 'comments';
    case Pages = 'pages';
    case Members = 'members';

    /**
     * The kind of its texts. Null: the members, who have their own words
     */
    public function kind(): ?KnowiiSearchKind
    {
        return match ($this) {
            self::Posts => KnowiiSearchKind::Post,
            self::Comments => KnowiiSearchKind::Comment,
            self::Pages => KnowiiSearchKind::Page,
            self::Members => null,
        };
    }
}
