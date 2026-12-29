<?php

namespace App\Support\Search;

use App\Enums\KnowiiSearchKind;
use App\Models\Comment;
use App\Models\Page;
use App\Models\Post;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * The one writer of `search_entries` (#123, ADR 0099): the words of the posts, the lessons, the pages and the comments. The words come
 * from SearchText.
 *
 * Every action that writes the title or the HTML of one of them calls `put()`, in the same transaction and after its own write, so a
 * search never gives the words of before. A marker calls `forget()`. A deleted row takes its entry with it, by the foreign key.
 * SearchIndexWritersTest reads the code and finds a writer that does not call this class.
 *
 * A write of a member never fails and never waits here. What this class cannot do at that moment is left to `search:build`.
 *
 * @phpstan-type SearchRow object{id: int, community_id: int, space_id: int, page_id: ?int, created_at: string, title: string, body_html: string, is_gone: bool}
 */
final class SearchIndex
{
    /**
     * The version of an entry whose text changed without its words: `search:build` makes them again
     */
    public const int OUTDATED = 0;

    /**
     * The size of a `tsvector` that PostgreSQL takes. The text of the words is never shorter than what is stored
     */
    private const int MAX_BYTES = 1_048_575;

    /**
     * The part of a too long text that stays, below the size that its own words need: so the second try fits nearly always
     */
    private const float CUT = 0.9;

    /**
     * The items that one step of the build reads
     */
    private const int STEP = 5000;

    /**
     * A part of the build runs again after a deadlock with another write, at most this many times in all
     */
    private const int ATTEMPTS = 3;

    /**
     * The errors of the database about a value that it does not take. Any other one is not about the words
     */
    private const array REFUSED_VALUES = ['22', '42', '54'];

    /**
     * Writes the words of an item as it is stored now: two changes at the same moment, one of the title and one of the text, both count.
     * A marker and a section have no entry.
     *
     * The locks: the caller holds the row of the item. The rows of its community, its space and its lesson come after it here, and a
     * delete of one of these takes them before the item. So this method never waits for them. When another person holds one:
     * - an entry that exists gets its new words, unless a delete holds the entry too: it then goes with that delete;
     * - an entry that is missing stays missing, and the next `search:build` makes it.
     */
    public static function put(Post|Page|Comment $item): void
    {
        self::assertInTransaction();
        $kind = KnowiiSearchKind::of($item);
        $row = self::itemsNow($kind, [$item->id], 'for no key update of t')[0] ?? null;
        if ($row === null) {
            // Another person deleted it: its entry went with it
            return;
        }
        if ($row->is_gone) {
            self::forget($kind, [$row->id]);

            return;
        }

        self::store($kind, [$row], self::holdsPlace($row));
    }

    /**
     * Takes the entries of these items away. The caller holds the rows of the items
     *
     * @param  list<int>  $ids
     */
    public static function forget(KnowiiSearchKind $kind, array $ids): int
    {
        self::assertInTransaction();

        // An entry that another person holds goes with their delete. If that delete does not end, `search:build` takes the entry away
        return DB::delete(
            "delete from search_entries where id in (select id from search_entries where kind = {$kind->value} and {$kind->column()} = any(?::bigint[]) order by id for update skip locked)",
            [self::list($ids)],
        );
    }

    /**
     * The text of these items changed in one statement for many rows: the next `search:build` makes their words again
     *
     * @param  list<int>  $ids
     */
    public static function outdate(KnowiiSearchKind $kind, array $ids): void
    {
        self::assertInTransaction();
        DB::update("update search_entries set version = ? where kind = {$kind->value} and {$kind->column()} = any(?::bigint[])", [self::OUTDATED, self::list($ids)]);
    }

    /**
     * The items below an `id` whose entry is missing, comes from other rules, or is there for a marker: one step of `search:build`, from
     * the newest item back. A step reads a fixed number of items, so its time does not grow with the table
     *
     * @return array{ids: list<int>, below: int}|null Null: there is no item below. `below`: where the next step starts
     */
    public static function toFill(KnowiiSearchKind $kind, int $below): ?array
    {
        $isGone = self::isGone($kind);
        /** @var object{below: ?int, ids: string} $step */
        $step = DB::selectOne(
            "select min(t.id) as below, coalesce(json_agg(t.id order by t.id desc) filter (where case when t.is_gone then s.id is not null else s.version is distinct from ? end), '[]') as ids"
            ." from (select t.id, {$isGone} as is_gone from {$kind->table()} t where t.id < ? order by t.id desc limit ".self::STEP.') t'
            ." left join search_entries s on s.{$kind->column()} = t.id and s.kind = {$kind->value}",
            [SearchText::VERSION, $below],
        );
        if ($step->below === null) {
            return null;
        }
        /** @var list<int> $ids */
        $ids = json_decode($step->ids, true, flags: JSON_THROW_ON_ERROR);

        return ['ids' => $ids, 'below' => $step->below];
    }

    /**
     * One part of `search:build`, in one transaction: writes the entries of these items, and takes away the ones of the markers.
     *
     * The locks come in the order of a delete, from the outside in: the communities, the spaces and the lessons, then the items. So a
     * part and a delete wait for each other, and both end. An item that a person is changing is left out.
     *
     * @param  list<int>  $ids
     * @return array{written: int, removed: int, left: int} `left`: the items that are in use
     */
    public static function fill(KnowiiSearchKind $kind, array $ids): array
    {
        return DB::transaction(static function () use ($kind, $ids): array {
            $places = self::itemsNow($kind, $ids, '', withText: false);
            self::holdRows('communities', array_column($places, 'community_id'));
            self::holdRows('spaces', array_column($places, 'space_id'));
            self::holdRows('pages', array_filter(array_column($places, 'page_id'), is_int(...)));

            $rows = self::itemsNow($kind, $ids, 'for share of t skip locked');
            $written = array_values(array_filter($rows, static fn (object $row): bool => ! $row->is_gone));
            $gone = array_values(array_filter($rows, static fn (object $row): bool => $row->is_gone));
            if ($written !== []) {
                self::store($kind, $written, true);
            }

            return [
                'written' => count($written),
                'removed' => $gone === [] ? 0 : self::forget($kind, array_column($gone, 'id')),
                'left' => count($places) - count($rows),
            ];
        }, self::ATTEMPTS);
    }

    /**
     * The items as they are stored now, in the order of the `id`. `is_gone`: a marker or a section, which has no entry
     *
     * @param  list<int>  $ids
     * @return list<SearchRow>
     */
    private static function itemsNow(KnowiiSearchKind $kind, array $ids, string $lock, bool $withText = true): array
    {
        [$space, $page, $title] = match ($kind) {
            KnowiiSearchKind::Post, KnowiiSearchKind::Page => ['t.space_id', 'null::bigint', 't.title'],
            KnowiiSearchKind::Comment => [
                'coalesce((select space_id from posts where id = t.post_id), (select space_id from pages where id = t.page_id), (select space_id from events where id = t.event_id), (select space_id from community_resources where id = t.community_resource_id))',
                't.page_id', "''",
            ],
        };
        $isGone = self::isGone($kind);
        $text = $withText ? "{$title} as title, t.body_html" : "'' as title, '' as body_html";

        /** @var list<SearchRow> */
        return DB::select(
            "select t.id, t.community_id, {$space} as space_id, {$page} as page_id, coalesce(t.created_at, now()::timestamp) as created_at, {$text}, {$isGone} as is_gone from {$kind->table()} t where t.id = any(?::bigint[]) order by t.id {$lock}",
            [self::list($ids)],
        );
    }

    /**
     * A marker of a deleted item, or a section: it has no entry
     */
    private static function isGone(KnowiiSearchKind $kind): string
    {
        return $kind === KnowiiSearchKind::Page ? "t.kind = 'section'" : 't.deleted_at is not null';
    }

    /**
     * Takes the locks that a new entry needs on the rows around the item, without a wait. False: another person holds one of them
     *
     * @param  SearchRow  $row
     */
    private static function holdsPlace(object $row): bool
    {
        $held = ['exists (select 1 from (select id from communities where id = ? for key share skip locked) c)', 'exists (select 1 from (select id from spaces where id = ? for key share skip locked) s)'];
        $ids = [$row->community_id, $row->space_id];
        if ($row->page_id !== null) {
            $held[] = 'exists (select 1 from (select id from pages where id = ? for key share skip locked) p)';
            $ids[] = $row->page_id;
        }

        return DB::scalar('select '.implode(' and ', $held), $ids) === true;
    }

    /**
     * @param  'communities'|'spaces'|'pages'  $table
     * @param  array<int>  $ids
     */
    private static function holdRows(string $table, array $ids): void
    {
        if ($ids !== []) {
            DB::select("select id from {$table} where id = any(?::bigint[]) order by id for key share", [self::list($ids)]);
        }
    }

    /**
     * Writes the entries. When the database refuses the words of a text, the text keeps an entry without words: the write of the member
     * goes on, the words of before are gone, and the log names the item (never its words)
     *
     * @param  non-empty-list<SearchRow>  $rows
     * @param  bool  $holdsPlace  Without it, only an entry that exists changes
     */
    private static function store(KnowiiSearchKind $kind, array $rows, bool $holdsPlace): void
    {
        try {
            // A savepoint: an error of the database here does not end the transaction of the member
            DB::transaction(static fn () => self::write($kind, $rows, array_map(static fn (object $row): string => self::wordsOf($kind, $row), $rows), $holdsPlace));
        } catch (QueryException $e) {
            if (! in_array(substr((string) $e->getCode(), 0, 2), self::REFUSED_VALUES, true)) {
                throw $e;
            }
            if (count($rows) > 1) {
                foreach ($rows as $row) {
                    self::store($kind, [$row], $holdsPlace);
                }

                return;
            }
            Log::error('The database refused the words of a text: the search does not find it', ['kind' => $kind->name, 'id' => $rows[0]->id, 'code' => $e->getCode()]);
            self::write($kind, $rows, [''], $holdsPlace);
        }
    }

    /**
     * @param  non-empty-list<SearchRow>  $rows
     * @param  non-empty-list<string>  $words  The words of each row
     */
    private static function write(KnowiiSearchKind $kind, array $rows, array $words, bool $holdsPlace): void
    {
        if ($holdsPlace) {
            self::upsert($kind, $rows, $words);
        } else {
            self::update($kind, $rows[0], $words[0]);
        }
    }

    /**
     * @param  non-empty-list<SearchRow>  $rows
     * @param  list<string>  $words
     */
    private static function upsert(KnowiiSearchKind $kind, array $rows, array $words): void
    {
        $values = $bindings = [];
        foreach ($rows as $number => $row) {
            $values[] = '(?::bigint, ?::bigint, ?::smallint, ?::bigint, ?::bigint, ?::bigint, ?::timestamp, ?::smallint, ?::tsvector)';
            array_push(
                $bindings, $row->community_id, $row->space_id, $kind->value,
                $kind === KnowiiSearchKind::Post ? $row->id : null,
                $kind === KnowiiSearchKind::Page ? $row->id : $row->page_id,
                $kind === KnowiiSearchKind::Comment ? $row->id : null,
                $row->created_at, SearchText::VERSION, $words[$number],
            );
        }
        $entry = $kind === KnowiiSearchKind::Page ? '(page_id) where kind = 2' : "({$kind->column()}) where {$kind->column()} is not null";

        DB::statement(
            'insert into search_entries (community_id, space_id, kind, post_id, page_id, comment_id, written_at, version, words) values '.implode(', ', $values)
            ." on conflict {$entry} do update set written_at = excluded.written_at, version = excluded.version, words = excluded.words",
            $bindings,
        );
    }

    /**
     * @param  SearchRow  $row
     */
    private static function update(KnowiiSearchKind $kind, object $row, string $words): void
    {
        DB::update(
            "update search_entries set version = ?, words = ?::tsvector where id = (select id from search_entries where kind = {$kind->value} and {$kind->column()} = ? for update skip locked)",
            [SearchText::VERSION, $words, $row->id],
        );
    }

    /**
     * The words of an item, and one word that names its community and its kind: it lets the index of the words read one community and one
     * kind only. The end of a text that is too long for the database is cut
     *
     * @param  SearchRow  $row
     */
    private static function wordsOf(KnowiiSearchKind $kind, object $row): string
    {
        $place = "'={$row->community_id}.{$kind->value}'";
        $words = $place.' '.SearchText::vector($row->title, $row->body_html);
        if (strlen($words) <= self::MAX_BYTES) {
            return $words;
        }

        $text = SearchText::ofHtml($row->body_html);
        while (strlen($words) > self::MAX_BYTES) {
            $text = mb_substr($text, 0, (int) (mb_strlen($text) * self::CUT * self::MAX_BYTES / strlen($words)));
            $words = $place.' '.SearchText::vector($row->title, e($text));
        }

        return $words;
    }

    /**
     * @param  array<int>  $ids
     */
    private static function list(array $ids): string
    {
        return '{'.implode(',', array_unique($ids)).'}';
    }

    /**
     * The words and the text come together, or not at all
     */
    private static function assertInTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('The words of a text are written in the transaction of the text');
        }
    }
}
