<?php

namespace App\Support\Search;

use App\Enums\KnowiiSearchKind;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * How many texts of each kind a community has, counted once a day by `search:build` (#123). It only helps the search to choose the faster
 * way (SearchLists): a number that is old or not there changes no result. A kind with few texts has none, because it needs no choice.
 */
final class SearchSizes
{
    private const string COUNTED = 'search:sizes';

    private const int DAY = 86_400;

    public static function of(int $communityId, KnowiiSearchKind $kind): ?int
    {
        $texts = Cache::get(self::key($communityId, $kind->value));

        return is_int($texts) ? $texts : null;
    }

    /**
     * Counts all of them, when the numbers are a day old
     */
    public static function refresh(): void
    {
        // A few minutes less than a day: the build runs each hour
        if (! Cache::add(self::COUNTED, true, self::DAY - 600)) {
            return;
        }
        $sizes = [];
        /** @var object{community_id: int, kind: int, texts: int} $row */
        foreach (DB::select('select community_id, kind, count(*) as texts from search_entries group by community_id, kind having count(*) > ?', [SearchLists::SAMPLE]) as $row) {
            $sizes[self::key($row->community_id, $row->kind)] = $row->texts;
        }
        if ($sizes !== []) {
            Cache::putMany($sizes, 2 * self::DAY);
        }
    }

    private static function key(int $communityId, int $kind): string
    {
        return self::COUNTED.":{$communityId}.{$kind}";
    }
}
