<?php

namespace App\Contracts\Search;

use App\Enums\KnowiiSearchTab;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\User;
use App\Support\Search\CommunitySearch;
use Illuminate\Auth\Access\AuthorizationException;

interface SearchesCommunity
{
    /**
     * The search page of a community (#123, ADR 0099): its posts, comments, lessons, pages and members that answer a question, for one of its
     * members. Only what this person can open now, as each route of the API gives it alone.
     *
     * It is one search: one limit of 2 seconds, and one step of 100 ms for the whole answer.
     *
     * @param  KnowiiSearchTab|null  $open  The kind that shows alone, with its first `shown` results; the others give their number. Null: the
     *                                      first results of each kind
     *
     * @throws AuthorizationException The person is not a member
     * @throws BusinessException No word in the question, or the search took too long
     */
    public function search(User $reader, Community $community, string $question, ?KnowiiSearchTab $open, int $shown): CommunitySearch;
}
