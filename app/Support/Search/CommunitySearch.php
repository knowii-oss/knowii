<?php

namespace App\Support\Search;

use App\Enums\KnowiiSearchKind;
use App\Models\User;

/**
 * What a question finds in a community, for the search page (#123, ADR 0099)
 */
final readonly class CommunitySearch
{
    /**
     * @param  array<int, SearchPage>  $texts  By the number of the kind (KnowiiSearchKind)
     * @param  list<User>  $members
     * @param  int  $memberTotal  SearchLists::MOST at most
     * @param  bool  $isMemberCapped  There are more than that
     * @param  bool  $isCut  Only the first words of the question count
     */
    public function __construct(public array $texts, public array $members, public int $memberTotal, public bool $isMemberCapped, public bool $isCut) {}

    public function texts(KnowiiSearchKind $kind): SearchPage
    {
        return $this->texts[$kind->value];
    }

    public function isEmpty(): bool
    {
        return $this->memberTotal === 0 && array_all($this->texts, static fn (SearchPage $page): bool => $page->total === 0);
    }
}
