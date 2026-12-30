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
 * @phpstan-import-type Question from SearchLists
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
        $asked = self::asked($question);

        return SearchTime::keep(static fn (SearchTime $time): array => self::inside($time, $reader, $community, $asked, array_fill_keys(array_column($kinds, 'value'), $limit), $offset));
    }

    /**
     * A question with at least one word
     *
     * @return Question
     *
     * @throws BusinessException There is no word in it
     */
    public static function asked(string $question): array
    {
        return SearchText::question($question) ?? throw new BusinessException(self::NO_WORD, 0, null, ['query' => [self::NO_WORD]]);
    }

    /**
     * The search itself, inside the time of a search that its caller started: a page searches the members in the same time. The caller asked
     * whether the person reads the community. Every read comes before the first extract, so a long text takes no time from a list
     *
     * @param  Question  $asked
     * @param  array<int, int>  $limits  The most results of each kind that is asked, by the number of the kind. 0: only how many there are
     * @return array<int, SearchPage>
     *
     * @throws BusinessException The search took too long
     */
    public static function inside(SearchTime $time, User $reader, Community $community, array $asked, array $limits, int $offset = 0): array
    {
        $kinds = array_map(KnowiiSearchKind::from(...), array_keys($limits));
        $reach = SearchReach::of($reader, $community, $kinds);
        $found = [];
        foreach ($kinds as $kind) {
            ['entries' => $entries, 'isCapped' => $isCapped] = SearchLists::first($kind, $community->id, $reach, $asked, SearchSizes::of($community->id, $kind), $time);
            $time->limitTheNext();
            $page = array_slice($entries, $offset, $limits[$kind->value]);
            $found[$kind->value] = [count($entries), $isCapped, $page, self::items($kind, array_column($page, 'item')), self::previewSpaces($reader, $community, $page, $reach)];
        }

        $parts = SearchText::parts($asked['wide']);

        return array_map(static fn (array $one): SearchPage => new SearchPage(self::results($one[2], $one[3], $one[4], $reach, $parts, $time), $one[0], $one[1]), $found);
    }

    /**
     * The items of one page of results. One that was deleted a moment ago is left out
     *
     * @param  list<Entry>  $entries
     * @param  Collection<int, Post>|Collection<int, Page>|Collection<int, Comment>  $items
     * @param  array<int, PreviewSpace>  $previewSpaces
     * @param  Asked  $asked
     * @return list<SearchResult>
     */
    private static function results(array $entries, Collection $items, array $previewSpaces, SearchReach $reach, array $asked, SearchTime $time): array
    {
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
                $time->isShort() ? SearchExtract::ofStart($item->body_html, $asked) : SearchExtract::ofHtml($item->body_html, $asked),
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
        return $ids === [] ? new Collection : match ($kind) {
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
