<?php

namespace App\Actions\Search;

use App\Constants;
use App\Contracts\Search\SearchesCommunity;
use App\Enums\KnowiiSearchTab;
use App\Models\Community;
use App\Models\User;
use App\Support\CommunityMemberQuery;
use App\Support\MemberTagsOfMembers;
use App\Support\Search\CommunitySearch;
use App\Support\Search\SearchLists;
use App\Support\Search\SearchTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class SearchCommunity implements SearchesCommunity
{
    final public function search(User $reader, Community $community, string $question, ?KnowiiSearchTab $open, int $shown): CommunitySearch
    {
        Gate::forUser($reader)->authorize('view', $community);
        $asked = SearchTexts::asked($question);

        $limits = [];
        foreach (KnowiiSearchTab::cases() as $tab) {
            $limits[$tab->value] = match ($open) {
                null => Constants::SEARCH_FIRST_RESULTS,
                $tab => min($shown, SearchLists::MOST),
                default => 0,
            };
        }

        return SearchTime::keep(static function (SearchTime $time) use ($reader, $community, $question, $asked, $limits): CommunitySearch {
            // Before the texts: their extracts come last, and take what is left of the time. The time started with the limit for the
            // first statement.
            // The list, the order and the hidden people of the member list of the API, which "Load more" reads
            $query = CommunityMemberQuery::for($community, $reader, $question);
            $total = DB::query()->fromSub((clone $query)->reorder()->limit(SearchLists::MOST + 1), 'found')->count();
            $limit = $limits[KnowiiSearchTab::Members->value];
            $time->limitTheNext();
            $members = $limit === 0 || $total === 0 ? $query->getModel()->newCollection() : $query->limit($limit)->get();
            MemberTagsOfMembers::attach($community, $members, $reader);

            $texts = [];
            foreach (KnowiiSearchTab::cases() as $tab) {
                if ($tab->kind() !== null) {
                    $texts[$tab->kind()->value] = $limits[$tab->value];
                }
            }

            return new CommunitySearch(
                SearchTexts::inside($time, $reader, $community, $asked, $texts),
                array_values($members->all()),
                min($total, SearchLists::MOST),
                $total > SearchLists::MOST,
                $asked['isCut'],
            );
        });
    }
}
