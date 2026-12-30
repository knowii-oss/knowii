<?php

namespace App\Contracts\Search;

use App\Enums\KnowiiSearchKind;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\User;
use App\Support\Search\SearchPage;
use Illuminate\Auth\Access\AuthorizationException;

interface SearchesTexts
{
    /**
     * The texts of a community that hold the words of a question, for one of its members (#123, ADR 0099): only what this person can open
     * now. One page of results for each kind that is asked, by the number of the kind. The routes and the page use it.
     *
     * The answer comes at the next step of 100 ms, once for all the kinds.
     *
     * @param  non-empty-list<KnowiiSearchKind>  $kinds
     * @return array<int, SearchPage>
     *
     * @throws AuthorizationException The person is not a member
     * @throws BusinessException No word in the question, or the search took too long
     */
    public function search(User $reader, Community $community, string $question, array $kinds, int $limit, int $offset = 0): array;
}
