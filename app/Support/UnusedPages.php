<?php

namespace App\Support;

use App\Models\CommunityResource;
use App\Models\Resource;
use App\Support\Files\LooseFiles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The web pages that no community shares any more (#1265, #1943). Communities share the row of a page, so it goes with its cover and its
 * icon when the last share goes: right after that delete, and `storage:settle` looks for the ones that a stop left.
 */
final class UnusedPages
{
    /**
     * How many pages one transaction takes
     */
    private const int CHUNK = 100;

    /**
     * @return list<int>
     */
    public static function find(int $limit): array
    {
        return self::ids(Resource::query()->limit($limit));
    }

    /**
     * Delete the pages of the list that no community shares now
     *
     * @param  list<int>  $ids
     * @param  int  $end  When to stop (LooseFiles::in)
     * @return int How many went
     */
    public static function delete(array $ids, int $end): int
    {
        $deleted = 0;
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            if (hrtime(true) > $end) {
                break;
            }
            $unused = self::ids(Resource::query()->whereKey($chunk));
            $deleted += $unused === [] ? 0 : DB::transaction(static function () use ($unused): int {
                // Asked again under the lock: a community that shares a page at this moment ends first, and keeps it, or waits
                $locked = Resource::query()->whereKey($unused)->orderBy('id')->lockForUpdate()->get(['id', 'cuid', 'cover_image_disk', 'favicon_disk'])->keyBy('id');
                $unused = self::ids(Resource::query()->whereKey($locked->modelKeys()));
                $folders = [];
                foreach ($unused as $id) {
                    $page = $locked->offsetGet($id);
                    $page->delete();
                    foreach (ResourceImages::folders($page) as $place => $paths) {
                        $folders[$place] = [...$folders[$place] ?? [], ...$paths];
                    }
                }
                // After their rows: a capture that still runs then sees that its page is gone (ResourceImages::store)
                LooseFiles::going($folders);

                return count($unused);
            }, 3);
        }
        if ($deleted > 0) {
            Log::info('Pages that no community shares deleted', ['pages' => $deleted]);
        }

        return $deleted;
    }

    /**
     * The ones of these pages that no community shares
     *
     * @param  Builder<Resource>  $pages
     * @return list<int>
     */
    private static function ids(Builder $pages): array
    {
        return array_values($pages->whereNotExists(CommunityResource::query()->whereColumn('community_resources.resource_id', 'resources.id'))
            ->orderBy('id')->get(['id'])->map(static fn (Resource $page): int => $page->id)->all());
    }
}
