<?php

namespace App\Support\Search;

/**
 * One page of the results of a kind (#123, ADR 0099)
 */
final readonly class SearchPage
{
    /**
     * @param  list<SearchResult>  $results
     * @param  int  $total  What the reader can open, SearchLists::MOST at most
     * @param  bool  $isCapped  There are more than that
     */
    public function __construct(public array $results, public int $total, public bool $isCapped) {}
}
