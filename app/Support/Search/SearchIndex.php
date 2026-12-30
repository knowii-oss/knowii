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
 * The locks are the ones of the items. An entry has one foreign key, its item: only a transaction that holds the item writes its entry or
 * takes it away. So the index needs no other lock, and a write of a member waits here for one thing at most: the part of `search:build`
 * that holds the same text, which is over in less than a second.
 *
 * @phpstan-type SearchRow object{id: int, community_id: int, space_id: int, lesson_id: ?int, created_at: string, title: string, body_html: string, is_gone: bool}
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
     * The HTML of one part of `search:build`, in bytes. A part takes a text more only while it stays below, so the longest texts come one
     * by one: the time of a part is the time that an edit of its texts waits
     */
    private const int PART_BYTES = 50_000;

    /**
     * The errors of the database about a value that it does not take. Any other one is not about the words
     */
    private const array REFUSED_VALUES = ['22', '42', '54'];

    /**
     * Writes the words of an item as it is stored now: two changes at the same moment, one of the title and one of the text, both count.
     * A marker and a section have no entry. The caller holds the row of the item
     */
    public static function put(Post|Page|Comment $item): void
    {
        self::assertInTransaction();
        $kind = KnowiiSearchKind::of($item);
        // A save that changes nothing wrote no row, so it does not hold the item yet: without the lock it could put the words of before
        // over the ones of another change
        $row = self::itemsNow($kind, [$item->id], 'for no key update of t')[0] ?? null;
        if ($row === null) {
            // Another person deleted it: its entry went with it
            return;
        }
        if ($row->is_gone) {
            self::forget($kind, [$row->id]);

            return;
        }

        self::store($kind, [$row]);
    }

    /**
     * Takes the entries of these items away. The caller holds the rows of the items
     *
     * @param  list<int>  $ids
     */
    public static function forget(KnowiiSearchKind $kind, array $ids): int
    {
        self::assertInTransaction();

        return DB::delete("delete from search_entries where kind = {$kind->value} and {$kind->column()} = any(?::bigint[])", [self::list($ids)]);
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
     * the newest item back. A step reads a fixed number of items, so its time does not grow with the table. The parts are for `fill()`
     *
     * @param  int  $most  The items of one part at most
     * @return array{parts: list<non-empty-list<int>>, below: int}|null Null: there is no item below. `below`: where the next step starts
     */
    public static function toFill(KnowiiSearchKind $kind, int $below, int $most): ?array
    {
        $isGone = self::isGone($kind);
        /** @var object{below: ?int, sizes: string} $step */
        $step = DB::selectOne(
            "select min(t.id) as below, coalesce(json_agg(json_build_array(t.id, t.bytes) order by t.id desc) filter (where case when t.is_gone then s.id is not null else s.version is distinct from ? end), '[]') as sizes"
            ." from (select t.id, octet_length(t.body_html) as bytes, {$isGone} as is_gone from {$kind->table()} t where t.id < ? order by t.id desc limit ".self::STEP.') t'
            ." left join search_entries s on s.{$kind->column()} = t.id and s.kind = {$kind->value}",
            [SearchText::VERSION, $below],
        );
        if ($step->below === null) {
            return null;
        }
        /** @var list<array{int, int}> $sizes */
        $sizes = json_decode($step->sizes, true, flags: JSON_THROW_ON_ERROR);
        $parts = [];
        $part = [];
        $bytes = 0;
        foreach ($sizes as [$id, $size]) {
            if ($part !== [] && (count($part) === $most || $bytes + $size > self::PART_BYTES)) {
                $parts[] = $part;
                $part = [];
                $bytes = 0;
            }
            $part[] = $id;
            $bytes += $size;
        }

        return ['parts' => $part === [] ? $parts : [...$parts, $part], 'below' => $step->below];
    }

    /**
     * One part of `search:build`, in one transaction: writes the entries of these items, and takes away the ones of the markers.
     *
     * It holds the items from the read of their texts to the end, and it waits for nobody. An item that a person is changing is left out,
     * and so is one that got too long since `toFill()` made the part: a member wrote it a moment ago
     *
     * @param  non-empty-list<int>  $ids
     * @return array{written: int, removed: int, left: int} `left`: the items that are left out
     */
    public static function fill(KnowiiSearchKind $kind, array $ids): array
    {
        return DB::transaction(static function () use ($kind, $ids): array {
            $rows = self::itemsNow($kind, $ids, 'for share of t skip locked');
            $bytes = 0;
            $rows = array_filter($rows, static function (object $row) use (&$bytes): bool {
                $isFirst = $bytes === 0;
                $bytes += strlen($row->body_html);

                return $isFirst || $bytes <= self::PART_BYTES;
            });
            $written = array_values(array_filter($rows, static fn (object $row): bool => ! $row->is_gone));
            $gone = array_values(array_filter($rows, static fn (object $row): bool => $row->is_gone));
            if ($written !== []) {
                self::store($kind, $written);
            }

            return [
                'written' => count($written),
                'removed' => $gone === [] ? 0 : self::forget($kind, array_column($gone, 'id')),
                'left' => count($ids) - count($rows),
            ];
        });
    }

    /**
     * The items as they are stored now, in the order of the `id`, under this lock. `is_gone`: a marker or a section, which has no entry
     *
     * @param  list<int>  $ids
     * @return list<SearchRow>
     */
    private static function itemsNow(KnowiiSearchKind $kind, array $ids, string $lock): array
    {
        [$space, $lesson, $title] = match ($kind) {
            KnowiiSearchKind::Post, KnowiiSearchKind::Page => ['t.space_id', 'null::bigint', 't.title'],
            KnowiiSearchKind::Comment => [
                'coalesce((select space_id from posts where id = t.post_id), (select space_id from pages where id = t.page_id), (select space_id from events where id = t.event_id), (select space_id from community_resources where id = t.community_resource_id))',
                't.page_id', "''",
            ],
        };
        $isGone = self::isGone($kind);

        /** @var list<SearchRow> */
        return DB::select(
            "select t.id, t.community_id, {$space} as space_id, {$lesson} as lesson_id, coalesce(t.created_at, now()::timestamp) as created_at, {$title} as title, t.body_html, {$isGone} as is_gone"
            ." from {$kind->table()} t where t.id = any(?::bigint[]) order by t.id {$lock}",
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
     * Writes the entries. When the database refuses the words of a text, the text keeps an entry without words: the write of the member
     * goes on, the words of before are gone, and the log names the item (never its words)
     *
     * @param  non-empty-list<SearchRow>  $rows
     */
    private static function store(KnowiiSearchKind $kind, array $rows): void
    {
        try {
            // A savepoint: an error of the database here does not end the transaction of the member
            DB::transaction(static fn () => self::write($kind, $rows, array_map(static fn (object $row): string => self::wordsOf($kind, $row), $rows)));
        } catch (QueryException $e) {
            if (! in_array(substr((string) $e->getCode(), 0, 2), self::REFUSED_VALUES, true)) {
                throw $e;
            }
            if (count($rows) > 1) {
                foreach ($rows as $row) {
                    self::store($kind, [$row]);
                }

                return;
            }
            Log::error('The database refused the words of a text: the search does not find it', ['kind' => $kind->name, 'id' => $rows[0]->id, 'code' => $e->getCode()]);
            self::write($kind, $rows, ['']);
        }
    }

    /**
     * @param  non-empty-list<SearchRow>  $rows
     * @param  list<string>  $words
     */
    private static function write(KnowiiSearchKind $kind, array $rows, array $words): void
    {
        $values = $bindings = [];
        foreach ($rows as $number => $row) {
            $values[] = '(?::bigint, ?::bigint, ?::smallint, ?::bigint, ?::bigint, ?::bigint, ?::bigint, ?::timestamp, ?::smallint, ?::tsvector)';
            array_push(
                $bindings, $row->community_id, $row->space_id, $kind->value,
                $kind === KnowiiSearchKind::Post ? $row->id : null,
                $kind === KnowiiSearchKind::Page ? $row->id : null,
                $kind === KnowiiSearchKind::Comment ? $row->id : null,
                $row->lesson_id, $row->created_at, SearchText::VERSION, $words[$number],
            );
        }

        DB::statement(
            'insert into search_entries (community_id, space_id, kind, post_id, page_id, comment_id, lesson_id, written_at, version, words) values '.implode(', ', $values)
            ." on conflict ({$kind->column()}) where {$kind->column()} is not null do update set community_id = excluded.community_id, space_id = excluded.space_id, lesson_id = excluded.lesson_id, written_at = excluded.written_at, version = excluded.version, words = excluded.words",
            $bindings,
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
        $place = self::place($row->community_id, $kind);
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
     * The word of a community and a kind, as each entry has it and as a question asks for it
     */
    public static function place(int $communityId, KnowiiSearchKind $kind): string
    {
        return "'={$communityId}.{$kind->value}'";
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
