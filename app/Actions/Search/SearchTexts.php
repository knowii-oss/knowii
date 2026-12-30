<?php

namespace App\Actions\Search;

use App\Contracts\Search\SearchesTexts;
use App\Enums\KnowiiSearchKind;
use App\Exceptions\BusinessException;
use App\Models\Comment;
use App\Models\Community;
use App\Models\Page;
use App\Models\Post;
use App\Models\Space;
use App\Models\User;
use App\Support\PreviewAccess;
use App\Support\Search\SearchExtract;
use App\Support\Search\SearchLists;
use App\Support\Search\SearchPage;
use App\Support\Search\SearchReach;
use App\Support\Search\SearchResult;
use App\Support\Search\SearchSizes;
use App\Support\Search\SearchText;
use App\Support\Search\SearchTime;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * @phpstan-import-type Entry from SearchLists
 * @phpstan-import-type Asked from SearchExtract
 * @phpstan-import-type PreviewSpace from PreviewAccess
 */
final class SearchTexts implements SearchesTexts
{
    public const string NO_WORD = 'Write at least one word to search.';

    /**
     * What a result shows of its item, without the Markdown
     */
    private const array COLUMNS = ['id', 'cuid', 'community_id', 'author_id', 'body_html', 'created_at'];

    final public function search(User $reader, Community $community, string $question, array $kinds, int $limit, int $offset = 0): array
    {
        Gate::forUser($reader)->authorize('view', $community);

        $asked = SearchText::question($question);
        if ($asked === null) {
            throw new BusinessException(self::NO_WORD, 0, null, ['query' => [self::NO_WORD]]);
        }
        $parts = SearchText::parts($asked['wide']);

        return SearchTime::keep(static function (SearchTime $time) use ($reader, $community, $asked, $parts, $kinds, $limit, $offset): array {
            $reach = SearchReach::of($reader, $community, $kinds);
            $pages = [];
            foreach ($kinds as $kind) {
                ['entries' => $entries, 'isCapped' => $isCapped] = SearchLists::first($kind, $community->id, $reach, $asked, SearchSizes::of($community->id, $kind), $time);
                $time->limitTheNext();
                $pages[$kind->value] = new SearchPage(self::results($reader, $community, $kind, array_slice($entries, $offset, $limit), $reach, $parts, $time), count($entries), $isCapped);
            }

            return $pages;
        });
    }

    /**
     * The items of one page of results. One that was deleted a moment ago is left out
     *
     * @param  list<Entry>  $entries
     * @param  Asked  $asked
     * @return list<SearchResult>
     */
    private static function results(User $reader, Community $community, KnowiiSearchKind $kind, array $entries, SearchReach $reach, array $asked, SearchTime $time): array
    {
        $items = self::items($kind, array_column($entries, 'item'));
        $previewSpaces = self::previewSpaces($reader, $community, $entries, $reach);
        $results = [];
        foreach ($entries as $entry) {
            $item = $items->get($entry->item);
            $space = $reach->space($entry->space_id);
            if ($item === null || ($space === null && ! isset($previewSpaces[$entry->space_id]))) {
                continue;
            }
            $time->leftMs();
            $results[] = new SearchResult(
                $item,
                $item instanceof Comment ? null : SearchExtract::ofTitle($item->title, $asked),
                SearchExtract::ofHtml($item->body_html, $asked),
                $space === null ? $previewSpaces[$entry->space_id] : ['cuid' => $space->cuid, 'name' => $space->name, 'slug' => $space->slug, 'emoji' => $space->emoji ?? '', 'type' => $space->type, 'locked' => false],
                PreviewAccess::typeOf($space ?? (new Space)->forceFill(['type' => $previewSpaces[$entry->space_id]['type']])),
            );
        }

        return $results;
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Post>|Collection<int, Page>|Collection<int, Comment>
     */
    private static function items(KnowiiSearchKind $kind, array $ids): Collection
    {
        return match ($kind) {
            KnowiiSearchKind::Post => Post::query()->whereNull('deleted_at')->with('author')->findMany($ids, [...self::COLUMNS, 'title', 'slug'])->keyBy('id'),
            KnowiiSearchKind::Page => Page::query()->with('author')->findMany($ids, [...self::COLUMNS, 'title', 'slug'])->keyBy('id'),
            KnowiiSearchKind::Comment => Comment::query()->whereNull('deleted_at')
                ->with(['author', 'post:id,cuid,slug,title,deleted_at', 'page:id,cuid,slug,title', 'event:id,cuid,slug,title', 'communityResource:id,cuid,slug,name'])
                ->findMany($ids, [...self::COLUMNS, 'post_id', 'page_id', 'event_id', 'community_resource_id'])->keyBy('id'),
        };
    }

    /**
     * What the reader of a free preview learns of its space, for the spaces that they do not read
     *
     * @param  list<Entry>  $entries
     * @return array<int, PreviewSpace>
     */
    private static function previewSpaces(User $reader, Community $community, array $entries, SearchReach $reach): array
    {
        $closed = array_values(array_unique(array_filter(array_column($entries, 'space_id'), static fn (int $id): bool => $reach->space($id) === null)));

        return $closed === [] ? [] : PreviewAccess::spacesFor($reader, $community, Space::query()->with(['accessGroups', 'spaceGroup.accessGroups'])->findMany($closed));
    }
}
